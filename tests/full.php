<?php
declare(strict_types=1);
require __DIR__.'/../src/Inventory.php';
chdir(dirname(__DIR__));
function ensure(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function engine(string $dir): Inventory {
    return new Inventory(getenv('STOCKROOM_RACE')==='mysql' ? Inventory::connection() : $dir.'/race.sqlite');
}
function command(): array {
    return PHP_OS_FAMILY === 'Windows'
        ? ['.tools/php/php.exe','-n','-d','extension_dir=.tools/php/ext','-d','extension=pdo_sqlite',... (getenv('STOCKROOM_RACE')==='mysql'?['-d','extension=pdo_mysql']:[])]
        : [PHP_BINARY];
}
function launch(array $arguments, string $log) {
    $handle = proc_open(array_merge(command(), $arguments),
        [0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']], $pipes);
    ensure(is_resource($handle),'child launch');
    fclose($pipes[0]);
    return $handle;
}
function waitFor(callable $predicate, int $seconds): void {
    $deadline = microtime(true)+$seconds;
    while (!$predicate()) {
        if (microtime(true)>$deadline) throw new RuntimeException('Timed out waiting for child');
        usleep(10000);
    }
}
if (($argv[1] ?? '') === 'settle') {
    $dir=$argv[2];
    $kind=$argv[3];
    $store=engine($dir);
    touch($dir.'/settler-'.$kind);
    waitFor(fn()=>is_file($dir.'/settle-go'),20);
    try {
        $store->execute($kind,['request'=>'settler-'.$kind,'reservation'=>$argv[4],'quantity'=>1]);
        exit(0);
    } catch (DomainException $e) {
        exit($e->getCode()===409?10:11);
    }
}
if (($argv[1] ?? '') === 'buyer') {
    $dir = $argv[2];
    $store = engine($dir);
    touch($dir.'/ready-'.$argv[3]);
    waitFor(fn()=>is_file($dir.'/go'), 60);
    try {
        $store->reserve(['request'=>'buyer-id-'.$argv[3],'sku'=>'FL-01','warehouse'=>'EAST','quantity'=>1]);
        exit(0);
    } catch (DomainException $error) {
        exit($error->getCode() === 409 ? 10 : 11);
    }
}
$dir = '.runtime/check-'.bin2hex(random_bytes(6));
mkdir($dir,0700,true);
engine($dir);
$children = [];
try {
    for ($i=0; $i<32; $i++) $children[]=launch(['tests/full.php','buyer',$dir,(string)$i],$dir.'/buyers.log');
    waitFor(fn()=>count(glob($dir.'/ready-*'))===32, 50);
    touch($dir.'/go');
    $counts = [];
    foreach ($children as $i=>$child) {
        $code = proc_close($child);
        unset($children[$i]);
        $counts[$code] = ($counts[$code] ?? 0)+1;
    }
    ensure(($counts[0]??0)===7 && ($counts[10]??0)===25, 'race outcomes '.json_encode($counts));
    $mysql=getenv('STOCKROOM_RACE')==='mysql';
    $db = $mysql ? Inventory::connection() : new PDO('sqlite:'.$dir.'/race.sqlite');
    ensure($db->query("SELECT COUNT(*) FROM event WHERE kind='reserve'")->fetchColumn()===7, 'event count');
    ensure($db->query('SELECT COUNT(*) FROM stock s WHERE reserved !=
        (SELECT SUM(reserved_delta) FROM event e WHERE e.sku=s.sku AND e.warehouse=s.warehouse)')->fetchColumn()===0,
        'ledger mismatch');
    echo "PASS ".($mysql?'MySQL':'SQLite')." barrier: 32 ready, 7 accepted, 25 shortages, ledger reconciles\n";
} finally {
    foreach ($children as $child) {
        if (proc_get_status($child)['running']) proc_terminate($child);
        proc_close($child);
    }
}
try {
    $race=engine($dir);
    $ref=$race->holds()[0]['request'];
    foreach (['ship','release'] as $kind) {
        $children[]=launch(['tests/full.php','settle',$dir,$kind,$ref],$dir.'/settle.log');
    }
    waitFor(fn()=>count(glob($dir.'/settler-*'))===2,15);
    touch($dir.'/settle-go');
    $codes=[];
    foreach ($children as $i=>$child) {
        $codes[]=proc_close($child);
        unset($children[$i]);
    }
    sort($codes);
    ensure($codes===[0,10],'ship versus release');
    ensure(count($race->holds())===6 && $race->reconcile()===[],'settlement race imbalance');
    echo "PASS competing ship and release on one unit, exactly one winner\n";
} finally {
    foreach ($children as $child) {
        if (proc_get_status($child)['running']) proc_terminate($child);
        proc_close($child);
    }
}
if ($mysql) {
    require __DIR__.'/mysql_workflows.php';
    putenv('STOCKROOM_ENGINE=mysql');
} else {
    putenv('STOCKROOM_ENGINE=sqlite');
}
function request(string $address, string $route, int $expected, ?string $data=null, string $extra='',string $type='application/json',bool $intent=true): array {
    $intentHeader=$intent?"X-Inventory: reserve\r\n":"";
    $options = ['method'=>$data===null?'GET':'POST','ignore_errors'=>true,'timeout'=>5,
        'header'=>"Connection: close\r\nContent-Type: $type\r\n".$intentHeader.$extra];
    if ($data!==null) $options['content']=$data;
    $raw=file_get_contents("http://$address$route",false,stream_context_create(['http'=>$options]));
    $status=http_get_last_response_headers()[0] ?? '';
    ensure(str_contains($status," $expected "),"unexpected HTTP $status");
    return json_decode($raw,true,8,JSON_THROW_ON_ERROR);
}
putenv('INVENTORY_DB='.$dir.'/http.sqlite');
for ($boot=0;$boot<2;$boot++) {
    $socket=stream_socket_server('tcp://127.0.0.1:0');
    $address=stream_socket_get_name($socket,false);
    fclose($socket);
    $server=launch(['-d','display_errors=0','-S',$address,'-t','public','public/router.php'],$dir.'/server.log');
    try {
        waitFor(function () use ($address,$server) {
            ensure(proc_get_status($server)['running'],'server exited');
            $s=@stream_socket_client('tcp://'.$address,$n,$message,0.2);
            if (!$s) return false;
            fclose($s);
            return true;
        },10);
        ensure(str_contains(file_get_contents("http://$address/"),'Warehouse stock'),'landing page');
        foreach (['app.js','style.css'] as $asset) ensure(strlen(file_get_contents("http://$address/$asset"))>100,'asset');
        $endpoint='/api/v1/reservations';
        if ($mysql) {
            $body='{"request":"mysql-http","warehouse":"EAST","sku":"BT-03","quantity":4}';
            $response=request($address,$endpoint,$boot===0?201:200,$body);
            ensure($response['created']===($boot===0) && $response['available']===19,'InnoDB HTTP retry');
            $page=request($address,'/api/v1/stock?q=00003105&page=1',200);
            ensure($page['stock'][0]['available']===19 && $page['stock'][0]['destinations']===['WEST'],'MySQL HTTP stock');
            continue;
        }
        $body='{"request":"order-12345","warehouse":"EAST","sku":"FL-01","quantity":4}';
        request($address,$endpoint,403,$body,"Origin: https://example.invalid\r\n");
        request($address,$endpoint,403,$body,'','application/json',false);
        request($address,$endpoint,415,$body,'','text/plain');
        request($address,$endpoint,400,'{');
        request($address,$endpoint,422,'{}');
        request($address,$endpoint,413,str_repeat(' ',4097));
        $response=request($address,$endpoint,$boot===0?201:200,$body);
        ensure($response['created']===($boot===0),'retry status');
        request($address,'/api/v1/stock?page=0',422);
        request($address,'/api/v1/stock?low[]=1',422);
        $limited=request($address,'/api/v1/stock?low=1&page=1',200);
        ensure(!$limited['more'] && count($limited['stock'])>=2,'low page size');
        foreach ($limited['stock'] as $row) ensure($row['low']===1 && count($row['destinations'])===1,'low stock destinations');
        ensure(!request($address,'/api/v1/stock?page=2',200)['stock'],'beyond last page');
        $rows=request($address,'/api/v1/stock?q=00003102',200)['stock'];
        ensure($rows[0]['available']===3 && $rows[0]['reserved']===4,'HTTP persistence');
        if ($boot===1) {
            $holds=request($address,$endpoint,200)['reservations'];
            ensure($holds[0]['remaining']===4,'reservation listing');
            foreach (['release','ship'] as $kind) {
                $data=json_encode(['request'=>'http-'.$kind,'quantity'=>2,'reservation'=>'order-12345']);
                request($address,'/api/v1/'.$kind,201,$data);
                request($address,'/api/v1/'.$kind,200,$data);
            }
            ensure(request($address,$endpoint,200)['reservations']===[],'closed hold');
            request($address,'/api/v1/transfer',201,'{"request":"http-move","sku":"FL-01","from":"EAST","to":"WEST","quantity":1}');
            request($address,'/api/v1/order',201,'{"request":"http-order","warehouse":"EAST","lines":{"FL-01":3}}');
            ensure(count(request($address,'/api/v1/orders',200)['orders'])===1,'order listing');
            request($address,'/api/v1/receive',201,'{"request":"http-receive","order":"http-order","lines":{"FL-01":3}}');
            $rows=request($address,'/api/v1/stock?q=FL-01',200)['stock'];
            ensure([$rows[0]['available'],$rows[1]['available']] === [7,15],'movement HTTP balances');
        }
    } finally {
        if (proc_get_status($server)['running']) proc_terminate($server);
        proc_close($server);
    }
}
if ($mysql) { echo "PASS InnoDB HTTP reserve, web restart, replay and barcode\n"; exit(0); }
echo "PASS HTTP assets, origin, malformed JSON, payload bound, validation, restart and replay\n";
