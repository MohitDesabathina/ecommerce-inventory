<?php
declare(strict_types=1);

require_once __DIR__.'/Movements.php';

require_once __DIR__.'/Supply.php';

require_once __DIR__.'/InnoDB.php';

final class Inventory
{
    use Movements, Supply, InnoDB;
    private PDO $db;

    public function __construct(string|PDO $path)
    {
        if ($path instanceof PDO) {
            $this->mysql=true;
            $this->db=$path;
            $this->db->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->db->exec('SET SESSION innodb_lock_wait_timeout=3');
            if ($this->db->query('SELECT version FROM inventory_version')->fetchColumn()!==3) {
                throw new RuntimeException('Invalid MySQL schema');
            }
            return;
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Storage unavailable');
        }
        $this->db = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA busy_timeout=1500; PRAGMA foreign_keys=ON; PRAGMA synchronous=FULL');
        if ((int)$this->db->query('PRAGMA user_version')->fetchColumn() === 0) {
            $this->write(function (): void {
                if ((int)$this->db->query('PRAGMA user_version')->fetchColumn() !== 0) return;
                if ($this->db->query('SELECT COUNT(*) FROM sqlite_master')->fetchColumn()
                    || $this->db->query('PRAGMA application_id')->fetchColumn()) {
                    throw new RuntimeException('Unrecognized database');
                }
                $this->db->exec(file_get_contents(__DIR__.'/schema.sql'));
            });
        }
        if (!in_array((int)$this->db->query('PRAGMA user_version')->fetchColumn(),[1,2,3],true)
            || (int)$this->db->query('PRAGMA application_id')->fetchColumn() !== 1398034243
            || $this->db->query('PRAGMA quick_check')->fetchColumn() !== 'ok') {
            throw new RuntimeException('Inventory needs inspection');
        }
        if ((int)$this->db->query('PRAGMA user_version')->fetchColumn()<3) {
            $this->write(function (): void {
                $version=(int)$this->db->query('PRAGMA user_version')->fetchColumn();
                if ($version===3) return;
                if ($version===1) $this->db->exec(file_get_contents(__DIR__.'/v2.sql'));
                if (!in_array($version,[1,2],true)) throw new RuntimeException('Unexpected schema.');
                $this->db->exec(file_get_contents(__DIR__.'/v3.sql'));
                if ($this->reconcile() || $this->db->query('PRAGMA foreign_key_check')->fetch()) {
                    throw new RuntimeException('Unbalanced inventory, migration rolled back.');
                }
            });
        }
    }

    private function write(callable $action): mixed
    {
        if ($this->mysql) return $this->mysqlWrite($action);
        // Stagger competing writers within the original 1.5 s budget.
        // Only retry acquisition. Never replay the action or an uncertain commit.
        $deadline = hrtime(true) + 1_500_000_000;
        $this->db->exec('PRAGMA busy_timeout=10');
        try {
            while (true) {
                try {
                    $this->db->exec('BEGIN IMMEDIATE');
                    break;
                } catch (PDOException $error) {
                    if (($error->errorInfo[1] ?? null) !== 5 || hrtime(true) >= $deadline) {
                        throw $error;
                    }
                    usleep(random_int(1000, 14000));
                }
            }
        } finally {
            $this->db->exec('PRAGMA busy_timeout=1500');
        }
        try {
            $result = $action();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function stock(string $query = '', bool $low = false, ?int $page = null): array
    {
        $filter = $query === '' ? 'WHERE 1' : 'WHERE (p.sku=? OR p.barcode=?)';
        if ($low) $filter .= ' AND s.on_hand-s.reserved<=s.reorder_at';
        if ($page !== null && ($page<1 || $page>100000)) throw new DomainException('Invalid page.',422);
        $limit = $page===null ? '' : ' LIMIT 51 OFFSET '.(($page-1)*50);
        $extra = $page===null ? '' : ', (SELECT json_group_array(t.warehouse) FROM stock t
            WHERE t.sku=s.sku AND t.warehouse<>s.warehouse) AS destinations';
        if ($this->mysql) $extra=str_replace('json_group_array','JSON_ARRAYAGG',$extra);
        $stmt = $this->db->prepare("SELECT p.sku,p.title,p.barcode,s.warehouse,s.on_hand,s.reserved,
            s.on_hand-s.reserved AS available, s.on_hand-s.reserved<=s.reorder_at AS low,
            s.reorder_at, COALESCE(po.inbound,0) AS inbound $extra
            FROM product p JOIN stock s ON s.sku=p.sku
            LEFT JOIN (
                SELECT sku, warehouse, SUM(ordered-received) AS inbound
                FROM purchase_line WHERE received<ordered GROUP BY sku,warehouse
            ) po ON po.sku=s.sku AND po.warehouse=s.warehouse
            $filter ORDER BY p.sku,s.warehouse $limit");
        $stmt->execute($query === '' ? [] : [$query,$query]);
        $rows=$stmt->fetchAll();
        foreach ($rows as &$row) {
            // MySQL SUM returns decimal text. Keep both engines' JSON numeric.
            $row['inbound'] = (int)$row['inbound'];
            $row['projected'] = $row['available'] + $row['inbound'];
            $row['shortfall'] = max(0, $row['reorder_at'] + 1 - $row['projected']);
            if ($page!==null) $row['destinations']=json_decode($row['destinations'] ?? '[]',true,4,JSON_THROW_ON_ERROR);
        }
        unset($row);
        return $rows;
    }

    public function reserve(array $input): array
    {
        $id = $input['request'] ?? null;
        $sku = $input['sku'] ?? null;
        $location = $input['warehouse'] ?? null;
        $units = $input['quantity'] ?? null;
        if (count($input) !== 4 || !is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{8,80}\z/', $id)
            || !is_string($sku) || !preg_match('/\A[A-Z0-9-]{1,32}\z/', $sku)
            || !is_string($location) || !preg_match('/\A[A-Z0-9-]{1,32}\z/', $location)
            || !is_int($units) || $units < 1 || $units > 1000000) {
            throw new DomainException('Enter a valid stock key and whole quantity.', 422);
        }
        return $this->write(function () use ($id,$sku,$location,$units): array {
            $this->lockKey($id);
            if ($this->query('SELECT 1 FROM command WHERE request=?',[$id])->fetchColumn()) {
                throw new DomainException('Request ID already used.',409);
            }
            $prior = $this->db->prepare('SELECT * FROM event WHERE request=?');
            $prior->execute([$id]);
            if ($event = $prior->fetch()) {
                if ([$event['kind'],$event['sku'],$event['warehouse'],$event['reserved_delta']]
                    !== ['reserve',$sku,$location,$units]) {
                    throw new DomainException('Request ID already used for a different command.', 409);
                }
                return ['created'=>false,'request'=>$id,'available'=>$event['available']];
            }
            // The predicate and increment run in one statement under the writer lock.
            $update = $this->db->prepare('UPDATE stock SET reserved=reserved+:qty
                WHERE sku=:sku AND warehouse=:wh AND on_hand-reserved>=:minimum');
            $update->bindValue(':minimum', $units, PDO::PARAM_INT);
            $update->bindValue(':qty', $units, PDO::PARAM_INT);
            $update->bindValue(':sku', $sku);
            $update->bindValue(':wh', $location);
            $update->execute();
            $remaining = $update->rowCount()===1 ? $this->query(
                'SELECT on_hand-reserved FROM stock WHERE sku=? AND warehouse=?',[$sku,$location]
            )->fetchColumn() : false;
            $update->closeCursor();
            if ($remaining === false) {
                throw new DomainException('Stock unavailable for this location.', 409);
            }
            $record = $this->db->prepare("INSERT INTO event
                (request,sku,warehouse,kind,physical_delta,reserved_delta,available)
                VALUES (?,?,?,'reserve',0,?,?)");
            $record->execute([$id,$sku,$location,$units,$remaining]);
            return ['created'=>true,'request'=>$id,'available'=>$remaining];
        });
    }
}
