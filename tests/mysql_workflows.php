<?php
declare(strict_types=1);
ensure(str_starts_with($db->query('SELECT VERSION()')->fetchColumn(),'8.4.'),'MySQL release');
ensure(count($race->stock('00003102',false,1))===2,'barcode');
ensure(count($race->stock('',true,1))>=2,'low');
$before=$race->stock();
$transfer=['request'=>'mysql-move','from'=>'EAST','to'=>'MISSING','sku'=>'CB-04','quantity'=>3];
try {
    $race->execute('transfer',$transfer);
    throw new RuntimeException('missing destination accepted');
} catch (DomainException $error) {
    ensure($error->getCode()===409 && $before===$race->stock(),'second leg rollback');
}
$transfer['to']='WEST';
$race->execute('transfer',$transfer);
ensure(!$race->execute('transfer',$transfer)['created'],'transfer duplicate');
$order=['request'=>'mysql-order','warehouse'=>'WEST','lines'=>['FL-01'=>5,'CB-04'=>3]];
$race->execute('order',$order);
$receipt=['request'=>'mysql-receipt','order'=>'mysql-order','lines'=>['CB-04'=>1,'FL-01'=>6]];
try {
    $race->execute('receive',$receipt);
    throw new RuntimeException('overdelivery accepted');
} catch (DomainException $error) {
    ensure($error->getCode()===409 && (int)$race->orders()[0]['received']===0,'partial rollback');
}
$receipt['lines']['FL-01']=5;
ensure($race->execute('receive',$receipt)['remaining']===2,'partial receipt');
$reopened=new Inventory(Inventory::connection());
ensure(!$reopened->execute('receive',$receipt)['created'],'receipt replay');
$receipt['request']='mysql-close';
$receipt['lines']=['CB-04'=>2];
ensure($reopened->execute('receive',$receipt)['closed'] && !$reopened->orders(),'closed order');
ensure(!$reopened->reconcile(),'supply mismatch');
foreach (['event','command','movement'] as $table) {
    try {
        $db->exec("UPDATE $table SET request=request");
        throw new RuntimeException("Update accepted on $table");
    } catch (PDOException $error) {
        if (!str_contains($error->getMessage(),'immutable')) throw $error;
    }
}
echo "PASS event, command and movement reject updates\n";
echo "PASS MySQL barcode, low stock, two rollbacks, transfer, partial receipt, reconnect, replay, closure and reconciliation\n";
