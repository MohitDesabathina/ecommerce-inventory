<?php
declare(strict_types=1);
require __DIR__.'/../src/Inventory.php';

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function rejects(callable $fn, int $code): void {
    try { $fn(); } catch (DomainException $e) {
        check($e->getCode() === $code, 'unexpected rejection');
        return;
    }
    throw new RuntimeException('expected rejection');
}

$path = __DIR__.'/../.runtime/test-'.bin2hex(random_bytes(8)).'.sqlite';
$store = new Inventory($path);
$before = $store->stock('00003102');
check(count($before) === 2 && $store->stock('3102') === [], 'barcode or warehouse match');
$body = ['request'=>'test-order-0001','sku'=>'FL-01','warehouse'=>'EAST','quantity'=>5];
foreach ([0, -1, '2', 1.5, true, null, 10000000000] as $bad) {
    rejects(fn() => $store->reserve(['quantity'=>$bad]+$body), 422);
}
$first = $store->reserve($body);
check($first['created'] && $first['available'] === 2, 'accepted request');
rejects(fn() => $store->reserve(['quantity'=>1]+$body), 409);
rejects(fn() => $store->reserve(['request'=>'another-order']+$body), 409);
check($store->reserve(['request'=>'another-order','quantity'=>2]+$body)['available'] === 0, 'last unit');
unset($store);
$store = new Inventory($path);
$replay = $store->reserve(array_reverse($body,true));
check(!$replay['created'] && $replay['available'] === 2, 'replay original result after restart');
$rows = $store->stock('FL-01');
check($rows[0]['available'] === 0 && $rows[0]['low'] === 1 && $rows[1] === $before[1], 'location isolation');
$pdo = new PDO('sqlite:'.$path);
check((int)$pdo->query("SELECT COUNT(*) FROM event WHERE kind='reserve'")->fetchColumn() === 2, 'duplicate event');
$pdo->exec("CREATE TRIGGER inject BEFORE INSERT ON event BEGIN SELECT RAISE(ABORT,'induced'); END");
try {
    $store->reserve(['request'=>'west-rollback','warehouse'=>'WEST','quantity'=>1]+$body);
    throw new RuntimeException('failure injection did not fire');
} catch (PDOException $e) {
    check(str_contains($e->getMessage(),'induced'), 'wrong failure');
}
check($store->stock('FL-01') === $rows, 'partial reservation');
$pdo->exec('BEGIN IMMEDIATE');
try {
    $store->reserve(['request'=>'west-blocked','warehouse'=>'WEST','quantity'=>1]+$body);
    throw new RuntimeException('competing writer did not block');
} catch (PDOException $e) {
    check(($e->errorInfo[1] ?? null) === 5, 'wrong lock result');
} finally { $pdo->exec('ROLLBACK'); }
check($store->stock('FL-01') === $rows, 'lock changed stock');
echo "PASS barcode, validation, last unit, replay, restart, isolation, rollback, contention\n";
