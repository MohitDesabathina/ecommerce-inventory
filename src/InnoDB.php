<?php
declare(strict_types=1);
trait InnoDB
{
    private bool $mysql=false;

    public static function connection(): PDO
    {
        $port=filter_var(getenv('STOCKROOM_PORT'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
        $password=getenv('STOCKROOM_PASSWORD');
        if (!$port || !$password) throw new RuntimeException('Local MySQL configuration missing');
        return new PDO("mysql:host=127.0.0.1;port=$port;dbname=stockroom;charset=utf8mb4",
            'stockroom',$password,[PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
             PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>3]);
    }

    private function mysqlWrite(callable $action): mixed
    {
        $this->db->beginTransaction();
        try {
            $result=$action();
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function lockKey(string $id): void
    {
        // Serialize duplicate commands across both event and command tables.
        if ($this->mysql) $this->query('INSERT INTO request_lock(request) VALUES(?)
            ON DUPLICATE KEY UPDATE request=request',[$id]);
    }
}
