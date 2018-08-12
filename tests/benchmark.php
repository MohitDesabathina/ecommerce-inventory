<?php
declare(strict_types=1);
require __DIR__.'/../src/Inventory.php';
chdir(dirname(__DIR__));
$start=hrtime(true);
$seed=201803;
mt_srand($seed);
$dir='.runtime/bench-'.bin2hex(random_bytes(6));
mkdir($dir,0700,true);
$path="$dir/stock.sqlite";
new Inventory($path);
$db=new PDO('sqlite:'.$path);
$db->exec('PRAGMA foreign_keys=ON');
$db->beginTransaction();
$product=$db->prepare('INSERT INTO product VALUES (?,?,?)');
$position=$db->prepare('INSERT INTO stock VALUES (?,?,?,?,?)');
$event=$db->prepare('INSERT INTO event(request,sku,warehouse,kind,physical_delta,reserved_delta,available)
    VALUES (?,?,?,?,?,?,?)');
$places=['EAST','WEST','NORTH','SOUTH'];
for ($i=0;$i<10000;$i++) {
    $sku=sprintf('ITEM-%05d',$i);
    $product->execute([$sku,sprintf('09%010d',$i),"Test item $i"]);
    foreach ($places as $j=>$place) {
        $qty=mt_rand(20,200);
        $held=$j<2 ? 2 : 1;
        $position->execute([$sku,$place,$qty,$held,45]);
        $event->execute(["initial-$i-$j",$sku,$place,'opening',$qty,0,$qty]);
        for ($k=1;$k<=$held;$k++) {
            $event->execute(["hold-$i-$j-$k",$sku,$place,'reserve',0,1,$qty-$k]);
        }
    }
}
$db->commit();
$store=new Inventory($path);
if ($store->reconcile()) throw new RuntimeException('seed mismatch');
$report=['utc'=>gmdate('c'),'seed'=>$seed,'machine'=>json_decode(getenv('BENCH_MACHINE') ?: 'null',true),
    'php'=>PHP_VERSION,'sqlite'=>$db->query('SELECT sqlite_version()')->fetchColumn(),
    'initial_events'=>$db->query('SELECT COUNT(*) FROM ledger')->fetchColumn(),
    'positions'=>$db->query('SELECT COUNT(*) FROM stock')->fetchColumn(),'bytes'=>filesize($path),
    'method'=>'Single PHP process, warm OS cache, milliseconds. Startup opens a new Inventory and reads page 1.'];
function measure(string $name,int $n,int $limit,callable $sample): void {
    global $report;
    $raw=[];
    $rejects=0;
    for ($i=0;$i<$n;$i++) {
        $t=hrtime(true);
        $ok=$sample($i);
        $raw[]=(hrtime(true)-$t)/1e6;
        if (!$ok) $rejects++;
    }
    $sorted=$raw;
    sort($sorted,SORT_NUMERIC);
    $summary=compact('n','rejects','limit');
    foreach ([50,95,99] as $p) $summary["p$p"]=$sorted[(int)ceil($n*$p/100)-1];
    $summary['pass']=$rejects===0 && $summary['p95']<$limit;
    echo $name.' '.json_encode($summary).PHP_EOL;
    $report['samples'][$name]=$summary+['ms'=>$raw];
}
measure('barcode',500,50,fn()=>count($store->stock(sprintf('09%010d',mt_rand(0,9999)),false,1))===4);
measure('reserve',500,150,fn($i)=>$store->reserve(['request'=>"durable-$i",'sku'=>sprintf('ITEM-%05d',mt_rand(0,9999)),
    'warehouse'=>$places[mt_rand(0,3)],'quantity'=>1])['created']);
measure('low',100,200,function() use ($store){
    $rows=$store->stock('',true,mt_rand(1,90));
    return count($rows)===51 && array_sum(array_column($rows,'low'))===51;
});
measure('startup',50,3000,fn()=>count((new Inventory($path))->stock('',false,1))===51);
if ($store->reconcile()) throw new RuntimeException('post-run mismatch');
$report['elapsed_ms']=(hrtime(true)-$start)/1e6;
file_put_contents("$dir/results.json",json_encode($report,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL);
echo "$dir/results.json ".$report['elapsed_ms']." ms\n";
exit(in_array(false,array_column($report['samples'],'pass'),true)?1:0);
