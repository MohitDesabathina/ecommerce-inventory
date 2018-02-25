<?php
declare(strict_types=1);

trait Supply
{
    public function orders(): array
    {
        return $this->query('SELECT order_id,warehouse,sku,ordered,received,ordered-received AS remaining
            FROM purchase_line WHERE received<ordered ORDER BY order_id,sku')->fetchAll();
    }

    private static function code(mixed $code): string
    {
        if (!is_string($code) || !preg_match('/\A[A-Z0-9-]{1,32}\z/',$code)) {
            throw new DomainException('Invalid SKU or warehouse.',422);
        }
        return $code;
    }

    private function transfer(string $id,array $body): array
    {
        if (array_keys($body)!==['from','quantity','sku','to']) throw new DomainException('Invalid fields.',422);
        $source=self::code($body['from']);
        $target=self::code($body['to']);
        $sku=self::code($body['sku']);
        $units=self::units($body['quantity']);
        if ($source===$target) throw new DomainException('Choose different warehouses.',422);
        if ($this->mysql) $this->query('SELECT warehouse FROM stock WHERE sku=? AND warehouse IN (?,?)
            ORDER BY warehouse FOR UPDATE',[$sku,$source,$target])->fetchAll();
        $left=$this->move($id,'transfer',$sku,$source,-$units,0);
        $right=$this->move($id,'transfer',$sku,$target,$units,0);
        return ['source'=>$left,'destination'=>$right];
    }

    private function purchase(string $id,string $kind,array $body): array
    {
        $opening=$kind==='order';
        $lines=$body['lines'] ?? null;
        if (array_keys($body)!==['lines',$opening?'warehouse':'order'] ||
            !is_array($lines) || !$lines || count($lines)>100) {
            throw new DomainException('Supply 1 to 100 distinct SKUs.',422);
        }
        $order=$opening?$id:self::identifier($body['order']);
        if ($this->mysql && !$opening) $this->query('SELECT request FROM request_lock WHERE request=? FOR UPDATE',[$order])->fetch();
        foreach ($lines as $sku=>$units) {
            self::code($sku);
            self::units($units);
            if ($opening) {
                $location=self::code($body['warehouse']);
                if (!$this->query('SELECT 1 FROM stock WHERE sku=? AND warehouse=?',[$sku,$location])->fetchColumn()) {
                    throw new DomainException('SKU unavailable at warehouse.',404);
                }
                $this->query('INSERT INTO purchase_line(order_id,warehouse,sku,ordered) VALUES(?,?,?,?)',
                    [$id,$location,$sku,$units]);
            } else {
                $stmt=$this->query('UPDATE purchase_line SET received=received+?
                    WHERE order_id=? AND sku=? AND received+?<=ordered',
                    [$units,$order,$sku,$units]);
                $location=$stmt->rowCount()===1 ? $this->query('SELECT warehouse FROM purchase_line WHERE order_id=? AND sku=?',
                    [$order,$sku])->fetchColumn() : false;
                $stmt->closeCursor();
                if ($location===false) throw new DomainException('Unknown line or quantity exceeds order.',409);
                $this->move($id,'receive',$sku,$location,$units,0);
            }
        }
        $remaining=(int)$this->query('SELECT SUM(ordered-received) FROM purchase_line WHERE order_id=?',
            [$order])->fetchColumn();
        return ['order'=>$order,'remaining'=>$remaining,'closed'=>$remaining===0];
    }
}
