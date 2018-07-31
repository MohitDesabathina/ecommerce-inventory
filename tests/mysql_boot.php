<?php
declare(strict_types=1);
require __DIR__.'/../src/Inventory.php';
$db=Inventory::connection();
// Match server identity to the fresh directory without round-tripping a Unicode Windows path through MySQL.
$identity=parse_ini_file($argv[1].'/auto.cnf',true,INI_SCANNER_RAW)['auto']['server-uuid'] ?? null;
if (!$identity || $db->query('SELECT @@server_uuid')->fetchColumn()!==$identity) {
    throw new RuntimeException('Unexpected data directory');
}
if (($argv[2] ?? '')==='restart') {
    $store=new Inventory($db);
    $result=$store->reserve(['request'=>'mysql-http','warehouse'=>'EAST','sku'=>'BT-03','quantity'=>4]);
    if ($result['created'] || $result['available']!==19 || $store->reconcile()) throw new RuntimeException('Restart failed');
    echo "PASS MySQL server restart, ledger and original response\n";
    exit(0);
}
if ($db->query('SHOW TABLES')->fetch()) throw new RuntimeException('Expected empty schema');
foreach (explode(';',file_get_contents(__DIR__.'/../src/mysql.sql')) as $sql) {
    if (trim($sql)!=='') $db->exec($sql);
}
echo "PASS fresh InnoDB schema\n";
