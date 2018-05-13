<?php
declare(strict_types=1);
require __DIR__.'/../src/Inventory.php';
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
function respond(int $code, array $body): never {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
}
$host = '127.0.0.1:'.$_SERVER['SERVER_PORT'];
if (($_SERVER['HTTP_HOST'] ?? '') !== $host
    || ($_SERVER['HTTP_ORIGIN'] ?? 'http://'.$host) !== 'http://'.$host) {
    respond(403, ['error'=>'Use the local inventory address.']);
}
$route = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
$method = $_SERVER['REQUEST_METHOD'];
$assets = ['/' => ['index.html','text/html'], '/style.css'=>['style.css','text/css'], '/app.js'=>['app.js','text/javascript']];
if ($method === 'GET' && isset($assets[$route])) {
    [$file,$type] = $assets[$route];
    header('Content-Type: '.$type.'; charset=utf-8');
    readfile(__DIR__.'/'.$file);
    exit;
}
try {
    $path = getenv('STOCKROOM_ENGINE')==='mysql' ? Inventory::connection()
        : (getenv('INVENTORY_DB') ?: __DIR__.'/../.runtime/stock.sqlite');
    if ($method === 'GET' && $route === '/api/v1/stock') {
        $q = $_GET['q'] ?? '';
        if (!is_string($q) || strlen($q)>64) respond(422, ['error'=>'Invalid search.']);
        $page=$_GET['page'] ?? null;
        $low=$_GET['low'] ?? '0';
        if (($page!==null && (!is_string($page) || !preg_match('/^[1-9][0-9]{0,4}$|^100000$/D',$page)))
            || !in_array($low,['0','1'],true)) respond(422,['error'=>'Invalid filter.']);
        $rows=(new Inventory($path))->stock($q,$low==='1',$page===null?null:(int)$page);
        $more=$page!==null && count($rows)>50;
        if ($more) array_pop($rows);
        respond(200,['stock'=>$rows,'more'=>$more]);
    }
    if ($method==='GET' && $route==='/api/v1/reservations') {
        respond(200,['reservations'=>(new Inventory($path))->holds()]);
    }
    if ($method==='GET' && $route==='/api/v1/orders') {
        respond(200,['orders'=>(new Inventory($path))->orders()]);
    }
    if ($method==='POST' && preg_match('~^/api/v1/(reservations|release|ship|transfer|order|receive)$~D',$route,$match)) {
        if (($_SERVER['HTTP_X_INVENTORY'] ?? '') !== 'reserve') respond(403, ['error'=>'Missing intent.']);
        if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
            respond(415, ['error'=>'Expected JSON.']);
        }
        $bytes = file_get_contents('php://input', false, null, 0, 4097);
        if (strlen($bytes)>4096) respond(413, ['error'=>'Request too large.']);
        $body = json_decode($bytes,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($body)) respond(422, ['error'=>'Expected an object.']);
        $inventory=new Inventory($path);
        $result=$match[1]==='reservations' ? $inventory->reserve($body) : $inventory->execute($match[1],$body);
        respond($result['created'] ? 201 : 200, $result);
    }
    respond(404, ['error'=>'Unknown route.']);
} catch (DomainException $e) {
    respond($e->getCode(), ['error'=>$e->getMessage()]);
} catch (JsonException) {
    respond(400, ['error'=>'Malformed JSON.']);
} catch (Throwable) {
    respond(503, ['error'=>'Storage unavailable. Retry with the same request ID.']);
}
