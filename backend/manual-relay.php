<?php
declare(strict_types=1);
// Run only as the dedicated loopback PHP router, never on the normal website.
if (PHP_SAPI !== 'cli-server' || !in_array((int)($_SERVER['SERVER_PORT']??0),[8768,8769],true)
    || !in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'], true)) {
    http_response_code(404); exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$origin=$_SERVER['HTTP_ORIGIN']??'';
if ($origin!=='' && !in_array($origin,['http://localhost:8001','http://127.0.0.1:8001'],true)) {
    http_response_code(403);echo '{"error":"Unsupported dashboard origin"}';exit;
}
if ($origin!=='') {
    header('Access-Control-Allow-Origin: '.$origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Max-Age: 600');
}
if (($_SERVER['REQUEST_METHOD']??'')==='OPTIONS') {http_response_code(204);exit;}
function out(array $payload,int $status=200): never {
    http_response_code($status);
    echo json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    exit;
}
if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/health') {
    out(['ok'=>true,'service'=>'FinderPaws manual relay','version'=>1,'role'=>(int)$_SERVER['SERVER_PORT']===8769?'stop':'control']);
}
if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)!=='/')out(['error'=>'Not found'],404);
require_once __DIR__.'/database.php';
require_once __DIR__.'/hardware.php';

function fpManualExchange(array $device,string $path,array $payload): array {
    $raw=json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $signature=hash_hmac('sha256',$raw,$device['token_hash']);
    $context=stream_context_create(['http'=>[
        'method'=>'POST','timeout'=>.6,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,
        'header'=>"Content-Type: application/json\r\nConnection: close\r\nX-FinderPaws-Signature: ".$signature."\r\n",
        'content'=>$raw
    ]]);
    $body=@file_get_contents('http://127.0.0.1:8767/'.$path,false,$context,0,100000);
    if ($body===false)throw new RuntimeException('Manual link unavailable. Keep START_FAST_CONTROL.ps1 and the Pi agent running.');
    $replySignature='';
    foreach ($http_response_header??[] as $line) {
        if (stripos($line,'X-FinderPaws-Reply:')===0)$replySignature=trim(substr($line,strlen('X-FinderPaws-Reply:')));
    }
    if (!hash_equals(hash_hmac('sha256',$body,$device['token_hash']),$replySignature))
        throw new RuntimeException('Manual link authentication failed. Check the forwarded Pi and pairing.');
    $reply=json_decode($body,true,64,JSON_THROW_ON_ERROR);
    if (!is_array($reply)||!($reply['ok']??false))
        throw new RuntimeException((string)($reply['error']??'Manual request rejected'));
    return $reply;
}

try {
    $pdo=finderPawsConnection(require __DIR__.'/config.php');
    $admin=fpHwAdmin($pdo);
    $action=(string)($_GET['action']??'');
    if ($action==='manual_status' && $_SERVER['REQUEST_METHOD']==='GET') {
        $id=fpHwId($_GET['deviceId']??'');
        $device=fpHwDevice($pdo,$id); // Consistent read: no photo-upload row lock.
        $reply=fpManualExchange($device,'status',['deviceId'=>$id,'runId'=>$device['run_id']]);
        out(['ok'=>true,'status'=>fpHwStatus($reply['status']??[])]);
    }
    if ($action!=='manual_command' || $_SERVER['REQUEST_METHOD']!=='POST')out(['error'=>'Unsupported manual request'],405);
    $b=fpHwBody(4096);$id=fpHwId($b['deviceId']??'');
    $request=(string)($b['requestId']??'');$name=(string)($b['command']['action']??'');
    if (!preg_match('/^[a-f0-9-]{16,64}$/D',$request))fpHwFail('Invalid request ID.');
    if (!in_array($name,['gate_open','gate_close','gate_stop','disarm','gate_reset','gate_confirm_open','gate_confirm_closed'],true))
        fpHwFail('Unsupported manual command.');
    if ((int)$_SERVER['SERVER_PORT']===8769 && !in_array($name,['gate_stop','disarm'],true))fpHwFail('Stop channel only.',405);
    $device=fpHwDevice($pdo,$id); // Never hold a database write lock before GPIO.
    if (!is_string($device['run_id'])||!preg_match('/^[a-f0-9]{32}$/D',$device['run_id']))
        fpHwFail('Start the updated Pi agent and wait for its first status.',409);
    $idempotency=substr(hash('sha256',$id."\0".(string)$admin['id']."\0".$request),0,32);
    $payload=['deviceId'=>$id,'runId'=>$device['run_id'],'commandId'=>$idempotency,
              'requestId'=>$request,'adminId'=>(string)$admin['id'],'action'=>$name];
    $started=hrtime(true);
    $challenge=fpManualExchange($device,'challenge',$payload);
    $payload['challenge']=$challenge['challenge'];
    $reply=fpManualExchange($device,'command',$payload);
    // History is uploaded by the Pi later; no database commit blocks this reply.
    out(['command'=>['id'=>$idempotency,'state'=>$reply['state']??'succeeded'],
         'detail'=>$reply['detail']??'','piStartMs'=>$reply['piStartMs']??null,
         'relayMs'=>round((hrtime(true)-$started)/1000000,1),
         'status'=>fpHwStatus($reply['status']??[]),'duplicate'=>$reply['duplicate']??false]);
} catch (Throwable $error) {
    out(['error'=>$error->getMessage()],503);
}

