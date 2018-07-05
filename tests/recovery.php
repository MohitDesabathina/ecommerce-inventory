<?php
declare(strict_types=1);
require __DIR__.'/../src/Inventory.php';
chdir(dirname(__DIR__));

function expectRecovery(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function refused(string $path, string $reason): void {
    $before=hash_file('sha256',$path);
    try {
        new Inventory($path);
    } catch (RuntimeException $e) {
        expectRecovery(str_contains($e->getMessage(),$reason),'Unexpected rejection '.$e->getMessage());
        expectRecovery($before===hash_file('sha256',$path),'Rejected file changed');
        return;
    }
    throw new RuntimeException("Unexpectedly opened $path");
}
$body=['request'=>'recovery-test','quantity'=>3,'warehouse'=>'EAST','sku'=>'FL-01'];
if (isset($argv[1])) {
    $dir=$argv[2];
    $store=new Inventory($dir.'/stock.sqlite');
    $stop=function() use ($dir): int {
        touch($dir.'/ready');
        sleep(30);
        throw new RuntimeException('Parent did not terminate worker');
    };
    if ($argv[1]==='before') {
        // Install the barrier only on this test connection and only for this process.
        $db=(new ReflectionProperty(Inventory::class,'db'))->getValue($store);
        $db->sqliteCreateFunction('pause_write',$stop,0);
        $db->exec("CREATE TEMP TRIGGER barrier AFTER INSERT ON event
                   BEGIN SELECT pause_write(); END");
    }
    $store->reserve($body);
    if ($argv[1]==='after') $stop();
    exit(1);
}
$root='.runtime/recovery-'.bin2hex(random_bytes(8));
mkdir($root,0700,true);
file_put_contents("$root/corrupt.sqlite",str_repeat('broken',1024));
refused("$root/corrupt.sqlite",'not a database');
foreach (['foreign','future','unbalanced'] as $case) {
    $path="$root/$case.sqlite";
    $db=new PDO('sqlite:'.$path);
    if ($case==='foreign') $db->exec('CREATE TABLE other(value TEXT)');
    else {
        $db->exec(file_get_contents('src/schema.sql'));
        $db->exec($case==='future'?'PRAGMA user_version=400':"UPDATE stock SET on_hand=99 WHERE sku='FL-01'");
    }
    unset($db);
    refused($path,match($case){
        'foreign'=>'Unrecognized database','future'=>'needs inspection','unbalanced'=>'Unbalanced inventory'
    });
}
echo "PASS unchanged SHA-256 on corrupt, foreign, future and failed v1 migration fixtures\n";

foreach (['before','after'] as $stage) {
    $dir="$root/$stage";
    $path="$dir/stock.sqlite";
    $initial=(new Inventory($path))->stock();
    $cmd=[PHP_OS_FAMILY==='Windows'?'.tools/php/php.exe':PHP_BINARY];
    if (PHP_OS_FAMILY==='Windows') array_push($cmd,'-n','-d','extension_dir=.tools/php/ext','-d','extension=pdo_sqlite');
    array_push($cmd,'tests/recovery.php',$stage,$dir);
    $worker=proc_open($cmd,[0=>['pipe','r'],1=>['file',"$dir/worker.log",'a'],2=>['file',"$dir/worker.log",'a']],$pipes);
    expectRecovery(is_resource($worker),'worker launch');
    fclose($pipes[0]);
    try {
        $limit=microtime(true)+10;
        while (!is_file("$dir/ready")) {
            expectRecovery(proc_get_status($worker)['running'] && microtime(true)<$limit,
                "Worker failed $stage ".file_get_contents("$dir/worker.log"));
            usleep(10000);
        }
        if ($stage==='before') expectRecovery(filesize($path.'-journal')>0,'journal missing');
    } finally {
        if (proc_get_status($worker)['running']) proc_terminate($worker,9);
        proc_close($worker);
    }
    $store=new Inventory($path);
    expectRecovery(($store->stock()===$initial)===($stage==='before'),'wrong commit state');
    expectRecovery(!$store->reconcile(),'ledger mismatch on reopen');
    $result=$store->reserve($body);
    expectRecovery($result['created']===($stage==='before') && $result['available']===4,'retry outcome');
    expectRecovery($store->stock('FL-01')[0]['reserved']===3 && !$store->reconcile(),'duplicate or missing reservation');
    echo "PASS worker terminated $stage commit, reopen and exactly-once retry\n";
}
