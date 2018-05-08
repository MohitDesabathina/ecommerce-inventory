<?php
declare(strict_types=1);
require __DIR__.'/../src/Inventory.php';

function expect(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function fails(callable $test, int $status): void {
    try { $test(); } catch (DomainException $e) {
        expect($e->getCode()===$status,'wrong status: '.$e->getMessage());
        return;
    }
    throw new RuntimeException('expected rejection '.$status);
}

$path=__DIR__.'/../.runtime/legacy-'.bin2hex(random_bytes(8)).'.sqlite';
if (!is_dir(dirname($path))) mkdir(dirname($path),0700,true);
$db=new PDO('sqlite:'.$path);
$db->exec(file_get_contents(__DIR__.'/../src/schema.sql'));
$db->exec("UPDATE stock SET reserved=5 WHERE sku='FL-01' AND warehouse='EAST';
    INSERT INTO event(request,sku,warehouse,kind,physical_delta,reserved_delta,available)
    VALUES('legacy-001','FL-01','EAST','reserve',0,5,2)");
$history=$db->query('SELECT * FROM event ORDER BY id')->fetchAll();
$store=new Inventory($path);
expect((int)$db->query('PRAGMA user_version')->fetchColumn()===3,'v1 migration missing');
expect($history===$db->query('SELECT * FROM event ORDER BY id')->fetchAll(),'v1 history changed');
$hold=['request'=>'legacy-001','sku'=>'FL-01','warehouse'=>'EAST','quantity'=>5];
expect($store->reserve($hold)['created']===false,'v1 replay failed');
expect($store->holds()[0]['remaining']===5,'missing open hold');
$release=['request'=>'release-001','reservation'=>'legacy-001','quantity'=>2];
$ship=['request'=>'shipment-001','reservation'=>'legacy-001','quantity'=>3];
foreach ([0,4.5,'2',false,null,-1] as $bad) fails(fn()=>$store->execute('release',['quantity'=>$bad]+$release),422);
fails(fn()=>$store->execute('ship',['reservation'=>'unknown-01']+$ship),404);
fails(fn()=>$store->execute('release',['request'=>'legacy-001']+$release),409);
$result=$store->execute('release',$release);
expect($result['remaining']===3 && $result['available']===4,'partial release');
fails(fn()=>$store->execute('ship',$release),409);
fails(fn()=>$store->reserve(['request'=>'release-001']+$hold),409);
fails(fn()=>$store->execute('release',['quantity'=>4,'request'=>'bad-hold']+$release),409);
$db->exec("CREATE TRIGGER fail_leg BEFORE INSERT ON movement WHEN NEW.kind='ship' AND NEW.request='shipment-001'
    BEGIN SELECT RAISE(ABORT,'injected failure'); END");
$before=$store->stock();
try {
    $store->execute('ship',$ship);
    throw new RuntimeException('missing fault');
} catch (PDOException $e) {
    expect(str_contains($e->getMessage(),'injected failure'),'wrong fault');
}
expect($store->stock()===$before && $store->holds()[0]['remaining']===3,'partial change');
expect(!$db->query("SELECT 1 FROM command WHERE request='shipment-001'")->fetchColumn(),'phantom command');
$store->execute('ship',['request'=>'ship-part','quantity'=>1]+$ship);
$store->execute('ship',['request'=>'ship-rest','quantity'=>2]+$ship);
$store=new Inventory($path);
$row=$store->stock('FL-01')[0];
expect([$row['on_hand'],$row['reserved'],$row['available']] === [4,0,4],'wrong shipment balance');
expect($store->holds()===[],'closed hold still open');
$retry=$store->execute('release',array_reverse($release,true));
expect(!$retry['created'] && $retry['remaining']===3,'retry lost original receipt');
fails(fn()=>$store->execute('release',['request'=>'release-002']+$release),409);
expect($store->reconcile()===[],'ledger out of balance');
foreach (['event','command','movement'] as $table) {
    try {
        $db->exec("UPDATE $table SET request=request");
        throw new RuntimeException("Update accepted on $table");
    } catch (PDOException $error) {
        if (!str_contains($error->getMessage(),'immutable')) throw $error;
    }
}
echo "PASS event, command and movement reject updates\n";
echo "PASS migration, precision, release, shipment, replay, conflict, rollback, restart, reconciliation\n";
