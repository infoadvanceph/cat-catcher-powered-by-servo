<?php
declare(strict_types=1);
// Public entry point stays backend/php.index.php; this file is an internal module.
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404); exit;
}

function fpHwFail(string $message, int $status = 422, string $code = ''): never {
    out(['error'=>$message, 'errorCode'=>$code], $status);
}
function fpHwBody(int $maximum = 3000000): array {
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $maximum) fpHwFail('Hardware request too large.', 413);
    $raw = file_get_contents('php://input', false, null, 0, $maximum + 1);
    if ($raw === false || strlen($raw) > $maximum) fpHwFail('Hardware request too large.', 413);
    $body = json_decode($raw, true);
    if (!is_array($body)) fpHwFail('A JSON object is required.');
    return $body;
}
function fpHwId(mixed $value): string {
    if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $value)) fpHwFail('Invalid device ID.');
    return $value;
}
function fpHwAdmin(PDO $pdo): array {
    if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/iD', finderPawsAuthorizationHeader(), $m)) fpHwFail('Please log in again.', 401);
    $query = $pdo->prepare('SELECT id,role,email_verified_at FROM users WHERE session_token = ? AND session_token <> ? LIMIT 1');
    $query->execute([$m[1], '']); $user = $query->fetch();
    if (!$user) fpHwFail('Your login session has expired.', 401);
    if ($user['role'] !== 'admin' || !$user['email_verified_at']) fpHwFail('A verified administrator account is required.', 403);
    return $user;
}
function fpHwDevice(PDO $pdo, string $id, bool $lock = false): array {
    $sql = 'SELECT device_id,token_hash,paired_by,run_id,last_seen,status_json,preview_at,last_pulse_request FROM hardware_devices WHERE device_id = ?';
    $q = $pdo->prepare($sql . ($lock ? ' FOR UPDATE' : '')); $q->execute([$id]);
    $device = $q->fetch();
    if (!$device) fpHwFail('Device not paired.', 404);
    return $device;
}
function fpHwDeviceAuth(array $device): void {
    if (!preg_match('/^Bearer\s+(fpdev_[a-f0-9]{64})$/D', finderPawsAuthorizationHeader(), $m)
        || !hash_equals($device['token_hash'], hash('sha256', $m[1]))) fpHwFail('Invalid device credential.', 401);
}
function fpHwReady(PDO $pdo): void {
    try { $pdo->query('SELECT device_id FROM hardware_devices LIMIT 0'); }
    catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) !== 1146) throw $e;
        fpHwFail('Select Set up integration to create the hardware tables.', 503, 'HW_SETUP_REQUIRED');
    }
}
function fpHwExpire(PDO $pdo, string $id, float $now): void {
    $pdo->prepare("UPDATE hardware_commands SET state = CASE WHEN state = 'queued' THEN 'expired' ELSE 'uncertain' END WHERE device_id = ? AND state IN ('queued','dispatched') AND expires_at < ?")->execute([$id, $now]);
}
function fpHwJpeg(mixed $encoded, int $maximum): array {
    if (!is_string($encoded)) fpHwFail('JPEG data required.');
    $bytes = base64_decode($encoded, true);
    if ($bytes === false || strlen($bytes) < 4 || strlen($bytes) > $maximum) fpHwFail('Invalid JPEG size.');
    $size = @getimagesizefromstring($bytes);
    if (!$size || ($size[2] ?? 0) !== IMAGETYPE_JPEG || $size[0] < 1 || $size[1] < 1
        || $size[0] > 2560 || $size[1] > 2560 || $size[0] * $size[1] > 4000000) fpHwFail('Invalid JPEG dimensions.');
    return [$bytes, $size];
}
function fpHwDetection(mixed $d, bool $capture = false): ?array {
    if ($d === null) return null;
    if (!is_array($d)) fpHwFail('Invalid detection metadata.');
    $confidence=$d['confidence']??null; $threshold=$d['threshold']??null;
    if (($d['model']??'')!=='ssd_mobilenet_v1_coco_2017_11_17'
        || !is_numeric($confidence) || !is_numeric($threshold)
        || !is_finite((float)$confidence) || !is_finite((float)$threshold)
        || (float)$threshold<0.5 || (float)$threshold>0.99
        || (float)$confidence<(float)$threshold || (float)$confidence>1
        || ($d['detectedClass']??'')!=='cat'
        || !preg_match('/^[a-f0-9]{32}$/D',(string)($d['detectionId']??''))) fpHwFail('Invalid cat detection.');
    $box=$d['bbox']??null;
    if (!is_array($box)||count($box)!==4) fpHwFail('Invalid detection box.');
    foreach ($box as $v) if (!is_numeric($v)||!is_finite((float)$v)||(float)$v<0||(float)$v>1) fpHwFail('Invalid detection box.');
    if ($box[0]>=$box[2]||$box[1]>=$box[3]) fpHwFail('Invalid detection box.');
    try {$stamp=(new DateTimeImmutable((string)($d['detectedAt']??'')))->format(DATE_ATOM);}
    catch(Throwable){fpHwFail('Invalid detection time.');}
    return ['detectedClass'=>'cat','confidence'=>(float)$confidence,'threshold'=>(float)$threshold,
        'model'=>$d['model'],'detectedAt'=>$stamp,'bbox'=>array_map('floatval',$box),'detectionId'=>$d['detectionId']];
}
function fpHwStatus(array $status): array {
    if (!is_bool($status['simulated']??null)||!is_bool($status['armed']??null)||!is_array($status['camera']??null)) fpHwFail('Invalid controller status.');
    $g=is_array($status['gate']??null)?$status['gate']:[];
    $d=is_array($status['detection']??null)?$status['detection']:[];
    $position=in_array($g['door_position']??null,['open','closed','unknown'],true)?$g['door_position']:'unknown';
    $confidence=$d['confidence']??null;
    if (!is_numeric($confidence)||!is_finite((float)$confidence)||(float)$confidence<0||(float)$confidence>1) $confidence=null;
    return ['simulated'=>$status['simulated'],'armed'=>$status['armed'],'sensors'=>[],
        'relay_available'=>false,'relay_state'=>'removed','door_position'=>$position,'lock_position'=>'unknown',
        'detection_mode'=>'camera','detection_state'=>substr((string)($status['detection_state']??''),0,100),
        'camera'=>['connected'=>($status['camera']['connected']??false)===true,
                   'requested'=>($status['camera']['requested']??false)===true,
                   'error'=>substr((string)($status['camera']['error']??''),0,300)],
        'detection'=>['catDetected'=>is_bool($d['catDetected']??null)?$d['catDetected']:null,
            'confidence'=>$confidence===null?null:(float)$confidence,
            'detectedAt'=>substr((string)($d['detectedAt']??''),0,64),'model'=>substr((string)($d['model']??''),0,64),
            'insideRoi'=>($d['insideRoi']??false)===true,'personDetected'=>($d['personDetected']??false)===true,
            'error'=>substr((string)($d['error']??''),0,300)],
        'gate'=>['enabled'=>($g['enabled']??false)===true,'available'=>($g['available']??false)===true,
            'auto_close'=>($g['auto_close']??false)===true,'door_position'=>$position,
            'moving'=>in_array($g['moving']??null,['open','close'],true)?$g['moving']:null,
            'fault'=>substr((string)($g['fault']??''),0,300),
            'driver'=>($g['mode']??'')==='continuous_timed'?'continuous_servo_timed':'continuous_servo',
            'mode'=>($g['mode']??'')==='continuous_timed'?'continuous_timed':'continuous',
            'commanded_position'=>in_array($g['commanded_position']??null,['open','closed'],true)?$g['commanded_position']:'unknown',
            'state_source'=>in_array($g['state_source']??null,['operator','timed_command'],true)?$g['state_source']:'unknown',
            'pending'=>in_array($g['pending']??null,['open','close'],true)?$g['pending']:null,
            'position_verified'=>($g['mode']??'')!=='continuous_timed' && in_array($position,['open','closed'],true)],
        'manual_control'=>['ready'=>($status['manual_control']['ready']??false)===true,
                           'transport'=>'ssh_direct','version'=>1,
                           'sampledAt'=>is_numeric($status['manual_control']['sampledAt']??null)?(float)$status['manual_control']['sampledAt']:0,
                           'runId'=>substr((string)($status['manual_control']['runId']??''),0,32)],
        'latest_capture'=>substr((string)($status['latest_capture']??''),0,200)];
}

function finderPawsHandleHardwareRequest(string $action, string $method): never {
    $pdo = finderPawsConnection(require __DIR__ . '/config.php');
    if (in_array($action, ['pi_sync','pi_upload'], true)) {
        if ($method !== 'POST') fpHwFail('POST required.',405);
        fpHwReady($pdo);
        $b = fpHwBody($action === 'pi_upload' ? 6000000 : 3000000);
        $id = fpHwId($b['deviceId'] ?? '');
        $device = fpHwDevice($pdo,$id); fpHwDeviceAuth($device);
        if ($action === 'pi_upload') fpHwUpload($pdo,$device,$b);
        fpHwSync($pdo,$device,$b);
    }
    $admin = fpHwAdmin($pdo);
    if ($action === 'pi_setup') {
        if ($method !== 'POST') fpHwFail('POST required.',405);
        $schema = file_get_contents(__DIR__ . '/hardware_schema.sql');
        if ($schema === false) throw new RuntimeException('Hardware schema missing.');
        foreach (explode(';',$schema) as $statement) if (trim($statement) !== '') $pdo->exec($statement);
        out(['ok'=>true]);
    }
    fpHwReady($pdo);
    if ($action === 'pi_pair') {
        if ($method !== 'POST') fpHwFail('POST required.',405);
        $b = fpHwBody(); $id = fpHwId($b['deviceId'] ?? '');
        $token = 'fpdev_' . bin2hex(random_bytes(32));
        $pdo->beginTransaction();
        // Pairing never silently replaces an existing credential.
        $q=$pdo->prepare('SELECT device_id FROM hardware_devices WHERE device_id = ? FOR UPDATE');
        $q->execute([$id]);
        if ($q->fetch()) { $pdo->rollBack(); fpHwFail('Device already paired. Use Rotate pairing key to replace its credential.',409); }
        $pdo->prepare('INSERT INTO hardware_devices (device_id,token_hash,paired_by) VALUES (?,?,?)')->execute([$id,hash('sha256',$token),$admin['id']]);
        $pdo->commit(); out(['deviceId'=>$id,'deviceToken'=>$token]);
    }
    if ($action === 'pi_rotate') {
        if ($method !== 'POST') fpHwFail('POST required.',405);
        $b=fpHwBody(); $id=fpHwId($b['deviceId'] ?? '');
        $pdo->beginTransaction(); fpHwDevice($pdo,$id,true);
        $token='fpdev_' . bin2hex(random_bytes(32));
        $pdo->prepare('UPDATE hardware_devices SET token_hash=?,paired_by=?,run_id=NULL,last_seen=NULL,status_json=NULL,preview_jpeg=NULL,preview_at=NULL WHERE device_id=?')->execute([hash('sha256',$token),$admin['id'],$id]);
        $pdo->prepare("UPDATE hardware_commands SET state='cancelled' WHERE device_id=? AND state IN ('queued','dispatched')")->execute([$id]);
        $pdo->commit(); out(['deviceId'=>$id,'deviceToken'=>$token]);
    }
    if ($action === 'pi_status') {
        if ($method !== 'GET') fpHwFail('GET required.',405);
        $id=fpHwId($_GET['deviceId'] ?? 'TRAP-001');
        $q=$pdo->prepare('SELECT device_id,run_id,last_seen,status_json,preview_at FROM hardware_devices WHERE device_id=?');
        $q->execute([$id]);$device=$q->fetch();
        if (!$device) out(['paired'=>false,'online'=>false,'deviceId'=>$id,'events'=>[],'commands'=>[]]);
        $now=microtime(true); fpHwExpire($pdo,$id,$now);
        $online=$device['last_seen'] !== null && $now-(float)$device['last_seen'] <= 8;
        $status=json_decode($device['status_json'] ?? '{}',true) ?: [];
        if (!$online) { $status['armed']=false; $status['camera']['connected']=false; $status['detection']['catDetected']=null; $status['gate']['available']=false; $status['gate']['door_position']='unknown'; $status['door_position']='unknown'; }
        $q=$pdo->prepare('SELECT event_json FROM hardware_events WHERE device_id=? ORDER BY received_at DESC LIMIT 100');$q->execute([$id]);
        $events=array_map(fn($r)=>json_decode($r['event_json'],true),$q->fetchAll());
        $q=$pdo->prepare('SELECT id,action,state,created_at,result_json FROM hardware_commands WHERE device_id=? ORDER BY created_at DESC LIMIT 12');$q->execute([$id]);
        $commands=$q->fetchAll();
        $q=$pdo->prepare("SELECT id,captured_at,model_name FROM camera_captures WHERE trap_id=? AND capture_source='hardware' ORDER BY saved_at DESC LIMIT 1");$q->execute([$id]);$capture=$q->fetch()?:null;
        out(['paired'=>true,'deviceId'=>$id,'online'=>$online,'lastSeen'=>$device['last_seen']===null?null:gmdate('c',(int)$device['last_seen']),
            'status'=>$status,'events'=>$events,'commands'=>$commands,'capture'=>$capture,
            'previewFresh'=>$online && $device['preview_at']!==null && $now-(float)$device['preview_at']<=5]);
    }
    if ($action === 'pi_preview') {
        if ($method !== 'GET') fpHwFail('GET required.',405);
        $id=fpHwId($_GET['deviceId'] ?? 'TRAP-001');
        $q=$pdo->prepare('SELECT preview_jpeg,preview_at,last_seen,status_json FROM hardware_devices WHERE device_id=?');$q->execute([$id]);$r=$q->fetch();
        $state=json_decode($r['status_json']??'{}',true)?:[];
        if (!$r || !$r['preview_jpeg'] || microtime(true)-(float)$r['preview_at']>5
            || microtime(true)-(float)$r['last_seen']>8 || !($state['camera']['connected']??false)) fpHwFail('No fresh Pi camera preview.',404);
        header('Content-Type: image/jpeg');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
        header('Content-Length: '.strlen($r['preview_jpeg']));echo $r['preview_jpeg'];exit;
    }
    if ($action === 'pi_command') {
        if ($method !== 'POST') fpHwFail('POST required.',405);
        $b=fpHwBody();$id=fpHwId($b['deviceId']??'');$request=(string)($b['requestId']??'');
        if (!preg_match('/^[a-f0-9-]{16,64}$/D',$request)) fpHwFail('Invalid request ID.');
        $command=$b['command']??[];$name=$command['action']??'';
        if (!in_array($name,['camera_on','camera_off','capture','arm','disarm','gate_open','gate_close','gate_stop','gate_reset','gate_confirm_open','gate_confirm_closed'],true)) fpHwFail('Unsupported camera/servo command.');
        if (in_array($name,['gate_open','gate_close','gate_stop','disarm','gate_reset','gate_confirm_open','gate_confirm_closed'],true))
            fpHwFail('Refresh with Ctrl+F5 and run START_FAST_CONTROL.ps1. Manual commands use the direct link.',409);
        $pdo->beginTransaction();$device=fpHwDevice($pdo,$id,true);
        $q=$pdo->prepare('SELECT id,state FROM hardware_commands WHERE device_id=? AND admin_id=? AND request_id=?');$q->execute([$id,$admin['id'],$request]);
        if ($old=$q->fetch()) {$pdo->commit();out(['command'=>$old,'duplicate'=>true]);}
        $now=microtime(true);$state=json_decode($device['status_json']??'{}',true)?:[];
        if ($device['last_seen']===null || $now-(float)$device['last_seen']>8 || !$device['run_id']) {$pdo->rollBack();fpHwFail('Pi is offline. Commands are not queued while offline.',409);}
        if (in_array($name,['gate_open','gate_close'],true) && !($state['gate']['available']??false)) {$pdo->rollBack();fpHwFail('Servo unavailable. Verify configuration and gate feedback first.',409);}
        if (in_array($name,['disarm','camera_off','gate_stop','gate_open','gate_close','gate_confirm_open','gate_confirm_closed'],true)) {
            $pdo->prepare("UPDATE hardware_commands SET state='cancelled' WHERE device_id=? AND action IN ('gate_open','gate_close','arm','camera_on') AND state='queued'")->execute([$id]);
        }
        fpHwExpire($pdo,$id,$now);
        $q=$pdo->prepare("SELECT COUNT(*) FROM hardware_commands WHERE device_id=? AND state IN ('queued','dispatched')");$q->execute([$id]);
        if ((int)$q->fetchColumn()>=12 && !in_array($name,['gate_stop','disarm','camera_off'],true)) {$pdo->rollBack();fpHwFail('Hardware command queue is full.',429);}
        $commandId=bin2hex(random_bytes(16));
        $payload=['action'=>$name];
        $pdo->prepare('INSERT INTO hardware_commands (id,device_id,request_id,admin_id,run_id,action,payload_json,state,created_at,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$commandId,$id,$request,$admin['id'],$device['run_id'],$name,json_encode($payload),'queued',$now,$now+8]);
        $pdo->commit();out(['command'=>['id'=>$commandId,'state'=>'queued']]);
    }
    fpHwFail('Unknown hardware action.',404);
}


function fpHwRecordManualReceipt(PDO $pdo,string $device,string $run,array $event,float $now): void {
    $command=(string)($event['commandId']??'');$request=(string)($event['requestId']??'');
    $admin=(string)($event['adminId']??'');$action=(string)($event['action']??'');$state=(string)($event['state']??'');
    if (($event['runId']??'')!==$run || !preg_match('/^[a-f0-9]{32}$/D',$command)
        || !preg_match('/^[a-f0-9-]{16,64}$/D',$request) || strlen($admin)>100
        || !hash_equals(substr(hash('sha256',$device."\0".$admin."\0".$request),0,32),$command)
        || !in_array($action,['gate_open','gate_close','gate_stop','disarm','gate_reset','gate_confirm_open','gate_confirm_closed'],true)
        || !in_array($state,['dispatched','succeeded','failed','cancelled','uncertain'],true))return;
    $q=$pdo->prepare('SELECT id FROM users WHERE id=?');$q->execute([$admin]);if (!$q->fetch())return;
    $pdo->prepare("INSERT INTO hardware_commands (id,device_id,request_id,admin_id,run_id,action,payload_json,state,created_at,expires_at,result_json)
        VALUES (?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE
        result_json=IF(state IN ('succeeded','failed','cancelled'),result_json,VALUES(result_json)),
        state=IF(state IN ('succeeded','failed','cancelled'),state,VALUES(state))")
        ->execute([$command,$device,$request,$admin,$run,$action,json_encode(['action'=>$action]),$state,$now,$now+8,
                   json_encode(['detail'=>substr((string)($event['detail']??''),0,500),'transport'=>'ssh_direct'])]);
}

function fpHwSync(PDO $pdo,array $device,array $b): never {
    $id=$device['device_id'];$run=(string)($b['runId']??'');
    if (!preg_match('/^[a-f0-9]{32}$/D',$run)) fpHwFail('Invalid controller run ID.');
    $status=fpHwStatus($b['status']??[]);$events=$b['events']??[];$acks=$b['acks']??[];
    if (!is_array($events)||count($events)>30||!is_array($acks)||count($acks)>30) fpHwFail('Too many sync records.');
    $preview=null;
    if (isset($b['preview'])) [$preview]=fpHwJpeg($b['preview'],1000000);
    $now=microtime(true);$pdo->beginTransaction();$device=fpHwDevice($pdo,$id,true);fpHwDeviceAuth($device);
    if ($device['run_id']!==$run) {
        $pdo->prepare("UPDATE hardware_commands SET state='cancelled' WHERE device_id=? AND state IN ('queued','dispatched')")->execute([$id]);
    }
    $pdo->prepare('UPDATE hardware_devices SET run_id=?,last_seen=?,status_json=?,preview_jpeg=CASE WHEN ? IS NOT NULL THEN ? ELSE preview_jpeg END,preview_at=CASE WHEN ? IS NOT NULL THEN ? ELSE preview_at END WHERE device_id=?')->execute([$run,$now,json_encode($status),$preview,$preview,$preview,$now,$id]);
    $eventIds=[];
    foreach ($events as $event) {
        if (!is_array($event)||!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',(string)($event['id']??''))||strlen(json_encode($event))>6000) {$pdo->rollBack();fpHwFail('Invalid hardware event.');}
        $pdo->prepare('INSERT IGNORE INTO hardware_events (device_id,event_id,event_json,received_at) VALUES (?,?,?,?)')->execute([$id,$event['id'],json_encode($event),$now]);
        if (($event['event']??'')==='MANUAL_COMMAND_RECEIPT')fpHwRecordManualReceipt($pdo,$id,$run,$event,$now);
        $eventIds[]=$event['id'];
    }
    $ackIds=[];
    foreach ($acks as $ack) {
        if (!is_array($ack)||!preg_match('/^[a-f0-9]{32}$/D',(string)($ack['id']??''))||!in_array($ack['state']??'',['succeeded','failed','cancelled','uncertain'],true)) {$pdo->rollBack();fpHwFail('Invalid command result.');}
        $detail=substr((string)($ack['detail']??''),0,500);
        $pdo->prepare("UPDATE hardware_commands SET state=?,result_json=? WHERE id=? AND device_id=? AND run_id=? AND state IN ('dispatched','uncertain')")->execute([$ack['state'],json_encode(['detail'=>$detail]),$ack['id'],$id,$run]);
        $ackIds[]=$ack['id'];
    }
    fpHwExpire($pdo,$id,$now);
    $q=$pdo->prepare("SELECT id,payload_json,expires_at,run_id FROM hardware_commands WHERE device_id=? AND state='queued' AND run_id=? ORDER BY CASE WHEN action IN ('gate_stop','disarm','camera_off') THEN 0 ELSE 1 END, created_at LIMIT 1 FOR UPDATE");
    $q->execute([$id,$run]);$command=$q->fetch();$commands=[];
    if ($command) {
        $pdo->prepare("UPDATE hardware_commands SET state='dispatched' WHERE id=?")->execute([$command['id']]);
        $commands[]=['id'=>$command['id'],'command'=>json_decode($command['payload_json'],true),'runId'=>$run,'expiresIn'=>max(0,$command['expires_at']-$now)];
    }
    // A dispatched command is never re-delivered: lost replies become uncertain.
    $pdo->commit();out(['ok'=>true,'eventAcks'=>$eventIds,'commandAcks'=>$ackIds,'commands'=>$commands]);
}

function fpHwUpload(PDO $pdo,array $device,array $b): never {
    require_once __DIR__.'/captures.php';
    $id=$device['device_id'];$local=(string)($b['localId']??'');
    if (!preg_match('/^[a-f0-9]{32}$/D',$local) || !is_bool($b['simulated']??null)) fpHwFail('Invalid capture metadata.');
    [$bytes,$size]=fpHwJpeg($b['image']??null,4000000);
    $d=fpHwDetection($b['detection']??null,true);
    if ($b['simulated'] && $d!==null) fpHwFail('Simulation cannot submit verified hardware cat metadata.');
    try {$taken=(new DateTimeImmutable((string)($b['capturedAt']??'')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');}
    catch(Throwable){fpHwFail('Invalid capture time.');}
    $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $written=null;$temporary=null;
    try {
        $pdo->beginTransaction();$device=fpHwDevice($pdo,$id,true);fpHwDeviceAuth($device);
        $q=$pdo->prepare('SELECT capture_id FROM hardware_uploads WHERE device_id=? AND local_id=?');$q->execute([$id,$local]);
        if ($existing=$q->fetch()) {$pdo->commit();out(['ok'=>true,'captureId'=>$existing['capture_id'],'duplicate'=>true]);}
        $capture=bin2hex(random_bytes(16));$relative=$now->format('Y/m/d').'/'.$capture.'.jpg';
        $directory=captureStorageRoot().'/'.$now->format('Y/m/d');
        if (!is_dir($directory)&&!mkdir($directory,0750,true)&&!is_dir($directory)) throw new RuntimeException('Cannot create image storage.');
        $temporary=tempnam($directory,'pi_upload_');
        if ($temporary===false||file_put_contents($temporary,$bytes,LOCK_EX)!==strlen($bytes)) throw new RuntimeException('Cannot save Pi image.');
        @chmod($temporary,0640);$written=$directory.'/'.$capture.'.jpg';
        if (!rename($temporary,$written)) throw new RuntimeException('Cannot finalize Pi image.');
        $temporary=null;
        $pdo->prepare('INSERT INTO camera_captures (id,trap_id,admin_id,capture_source,relative_path,confidence,confidence_threshold,model_name,captured_at,saved_at,width,height,size_bytes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$capture,$id,$device['paired_by'],'hardware',$relative,$d['confidence']??null,$d['threshold']??null,$d['model']??($b['simulated']?'FinderPaws Pi simulation':'FinderPaws Pi manual webcam'),$taken,$now->format('Y-m-d H:i:s.u'),$size[0],$size[1],strlen($bytes)]);
        $pdo->prepare('INSERT INTO hardware_uploads (device_id,local_id,capture_id,received_at) VALUES (?,?,?,?)')->execute([$id,$local,$capture,microtime(true)]);
        $event=['id'=>'photo-'.$local,'time'=>$taken,'event'=>'PHOTO_SAVED','captureId'=>$capture,
            'detectionId'=>$d['detectionId']??null,'confidence'=>$d['confidence']??null,'detectedClass'=>$d?'cat':null];
        $pdo->prepare('INSERT IGNORE INTO hardware_events (device_id,event_id,event_json,received_at) VALUES (?,?,?,?)')->execute([$id,$event['id'],json_encode($event),microtime(true)]);
        $pdo->commit();$written=null;out(['ok'=>true,'captureId'=>$capture]);
    } catch(Throwable $e) {
        if ($pdo->inTransaction())$pdo->rollBack();
        if (is_string($temporary)&&is_file($temporary))@unlink($temporary);
        if (is_string($written)&&is_file($written))@unlink($written);
        throw $e;
    }
}
