<?php
declare(strict_types=1);
require __DIR__.'/../src/Inventory.php';

function verify(bool $ok,string $text): void {
    if (!$ok) throw new RuntimeException($text);
}
function refuse(Inventory $store,string $kind,array $body,int $status): void {
    $before=$store->stock();
    try { $store->execute($kind,$body); }
    catch (DomainException $e) {
        verify($e->getCode()===$status && $before===$store->stock(),'wrong refusal or partial state');
        return;
    }
    throw new RuntimeException('unexpected acceptance');
}
$file=__DIR__.'/../.runtime/supply-'.bin2hex(random_bytes(8)).'.sqlite';
$s=new Inventory($file);
$db=new PDO('sqlite:'.$file);
$s->reserve(['request'=>'hold-0001','sku'=>'FL-01','warehouse'=>'EAST','quantity'=>5]);
$move=['request'=>'move-0001','sku'=>'FL-01','from'=>'EAST','to'=>'WEST','quantity'=>2];
refuse($s,'transfer',['quantity'=>3]+$move,409);
refuse($s,'transfer',['to'=>'EAST']+$move,422);
refuse($s,'transfer',['to'=>'NORTH']+$move,409);
$opening=$s->stock('FL-01');
$db->exec("CREATE TRIGGER stop_second BEFORE INSERT ON movement WHEN NEW.request='move-fail'
    AND NEW.physical_delta>0 BEGIN SELECT RAISE(ABORT,'injected second leg'); END");
try {
    $s->execute('transfer',['request'=>'move-fail']+$move);
    throw new RuntimeException('expected rollback');
} catch (PDOException $e) {
    verify(str_contains($e->getMessage(),'injected second leg'),'unexpected fault');
}
verify($s->stock('FL-01')===$opening && !$db->query('SELECT 1 FROM movement')->fetchColumn(),'partial transfer');
verify($s->execute('transfer',$move)['created'],'transfer');
verify(!$s->execute('transfer',$move)['created'],'transfer replay');
$stock=$s->stock('FL-01');
verify(array_column($stock,'on_hand')===[5,16] && array_column($stock,'reserved')===[5,0],'stock conservation');
$order=['request'=>'order-0001','warehouse'=>'EAST','lines'=>['FL-01'=>8,'CB-04'=>5]];
verify($stock[0]['shortfall']===4 && $stock[0]['projected']===0,'held units excluded from supply');
refuse($s,'order',['lines'=>['FL-01'=>1,'UNKNOWN'=>1]]+$order,404);
refuse($s,'order',['lines'=>['FL-01'=>0]]+$order,422);
verify($s->execute('order',$order)['created'],'order accepted');
$future=$s->stock('FL-01',false,1);
verify(array_column($future,'inbound')===[8,0],'warehouse isolation');
verify($future[0]['shortfall']===0 && $future[0]['available']===0 && $future[0]['low']==1,'inbound is not free');
verify(!$s->execute('order',['lines'=>array_reverse($order['lines'],true)]+$order)['created'],'order replay');
$receipt=['request'=>'receipt-0001','order'=>'order-0001','lines'=>['CB-04'=>2,'FL-01'=>3]];
refuse($s,'receive',['lines'=>['CB-04'=>2,'FL-01'=>9]]+$receipt,409);
refuse($s,'receive',['lines'=>['PK-09'=>1]]+$receipt,409);
verify(array_column($s->orders(),'received')===[0,0],'partial failed receipt');
$partial=$s->execute('receive',$receipt);
verify($s->stock('FL-01',true,1)[0]['projected']===8,'partial delivery double counted');
verify($s->stock('FL-01')[0]['inbound']===5,'partial line');
verify(!$partial['closed'] && $partial['remaining']===8,'partial receipt');
$rest=['request'=>'receipt-0002','order'=>'order-0001','lines'=>['CB-04'=>3,'FL-01'=>5]];
verify($s->execute('receive',$rest)['closed'],'closed order');
$s=new Inventory($file);
verify($s->orders()===[],'no open lines');
verify($s->stock('FL-01')[0]['inbound']===0,'closed receipt still counted');
verify($s->execute('receive',$receipt)['remaining']===8,'stale replay changed');
refuse($s,'receive',['request'=>'receipt-0003']+$receipt,409);
verify($s->stock('FL-01')[0]['on_hand']===13 && $s->stock('CB-04')[0]['on_hand']===24,'received balances');
verify($s->reconcile()===[],'event totals');
echo "PASS conserved transfer, held units, second-leg rollback, multiline receipt, overdelivery, closure and replay\n";
