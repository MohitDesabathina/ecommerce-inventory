<?php
declare(strict_types=1);

trait Movements
{
    private function query(string $sql, array $values=[]): PDOStatement
    {
        $stmt=$this->db->prepare($sql);
        $stmt->execute($values);
        return $stmt;
    }

    public function reconcile(): array
    {
        return $this->query('SELECT s.sku,s.warehouse,s.on_hand,s.reserved,
            SUM(l.physical_delta) AS physical_sum, SUM(l.reserved_delta) AS reserved_sum
            FROM stock s LEFT JOIN ledger l USING(sku,warehouse)
            GROUP BY s.sku,s.warehouse,s.on_hand,s.reserved
            HAVING physical_sum IS NULL OR physical_sum<>s.on_hand OR reserved_sum<>s.reserved')->fetchAll();
    }

    public function holds(): array
    {
        return $this->query('SELECT * FROM reservation_balance WHERE remaining>0 ORDER BY sku,warehouse,request')->fetchAll();
    }

    private static function identifier(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[A-Za-z0-9_-]{8,80}\z/',$value)) {
            throw new DomainException('Invalid command reference.',422);
        }
        return $value;
    }

    private static function units(mixed $quantity): int
    {
        if (!is_int($quantity) || $quantity < 1 || $quantity > 1000000) {
            throw new DomainException('Use 1 to 1,000,000 whole units.',422);
        }
        return $quantity;
    }

    public function execute(string $kind, array $input): array
    {
        $id=self::identifier($input['request'] ?? null);
        unset($input['request']);
        ksort($input);
        if (is_array($input['lines'] ?? null)) ksort($input['lines']);
        $payload=json_encode($input,JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        return $this->write(function () use ($id,$kind,$input,$payload): array {
            $this->lockKey($id);
            $old=$this->query('SELECT * FROM command WHERE request=?',[$id])->fetch();
            if ($old && [$old['kind'],$old['payload']]===[$kind,$payload]) {
                return ['created'=>false]+json_decode($old['receipt'],true,16,JSON_THROW_ON_ERROR);
            }
            if ($old || $this->query('SELECT 1 FROM event WHERE request=?',[$id])->fetchColumn()) {
                throw new DomainException('Request ID already used.',409);
            }
            $receipt=['request'=>$id]+match ($kind) {
                'release','ship'=>$this->settle($id,$kind,$input),
                'transfer'=>$this->transfer($id,$input),
                'order','receive'=>$this->purchase($id,$kind,$input),
                default=>throw new DomainException('Unsupported operation.',422),
            };
            // SQLite defers the FK. InnoDB references the request key within the same transaction.
            $this->query('INSERT INTO command(request,kind,payload,receipt) VALUES(?,?,?,?)',
                [$id,$kind,$payload,json_encode($receipt,JSON_THROW_ON_ERROR)]);
            return ['created'=>true]+$receipt;
        });
    }

    private function settle(string $id,string $kind,array $input): array
    {
        if (array_keys($input)!==['quantity','reservation']) throw new DomainException('Invalid fields.',422);
        $ref=self::identifier($input['reservation']);
        $units=self::units($input['quantity']);
        if ($this->mysql) $this->query('SELECT id FROM event WHERE request=? FOR UPDATE',[$ref])->fetch();
        $hold=$this->query('SELECT * FROM reservation_balance WHERE request=?',[$ref])->fetch();
        if (!$hold) throw new DomainException('Unknown reservation.',404);
        if ($hold['remaining']<$units) throw new DomainException('Quantity exceeds remaining reservation.',409);
        $position=$this->move($id,$kind,$hold['sku'],$hold['warehouse'],$kind==='ship'?-$units:0,-$units,$ref);
        return ['remaining'=>$hold['remaining']-$units]+$position;
    }

    private function move(string $id,string $kind,string $sku,string $warehouse,int $physical,int $reserved,
                          ?string $ref=null): array
    {
        $stmt=$this->query('UPDATE stock SET on_hand=on_hand+?,reserved=reserved+?
            WHERE sku=? AND warehouse=? AND reserved+? BETWEEN 0 AND on_hand+?',
            [$physical,$reserved,$sku,$warehouse,$reserved,$physical]);
        $row=$stmt->rowCount()===1 ? $this->query('SELECT on_hand,reserved,on_hand-reserved AS available
            FROM stock WHERE sku=? AND warehouse=?',[$sku,$warehouse])->fetch() : false;
        $stmt->closeCursor();
        if (!$row) throw new DomainException('Invalid location or insufficient free stock.',409);
        $this->query('INSERT INTO movement(request,kind,sku,warehouse,reservation,physical_delta,reserved_delta,available)
            VALUES (?,?,?,?,?,?,?,?)',[$id,$kind,$sku,$warehouse,$ref,$physical,$reserved,$row['available']]);
        return $row;
    }
}
