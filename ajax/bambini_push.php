<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/session_check.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/permissions.php';
require_once __DIR__.'/../includes/bambini_notifiche.php';
require_once __DIR__.'/../includes/turni_google_config.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
function bn_reply(int $status,array $data):void {http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE);exit;}
try{
    $f=(int)($_SESSION['id_famiglia_gestione']??0);$uid=(int)($_SESSION['utente_id']??0);
    if(!$f||!$uid||!has_permission($conn,'page:turni.php','view')||!gf_b_rows($conn,'SELECT id_u2f FROM utenti2famiglie WHERE id_famiglia=? AND id_utente=?','ii',$f,$uid))bn_reply(403,['success'=>false,'error'=>'Accesso negato']);
    $cfg=gf_turni_google_config();$vapid=gf_bn_vapid($cfg);
    $enabled=(int)($cfg['family_id']??0)===$f&&($cfg['bambini_push_enabled']??false)===true&&$vapid&&gf_bn_ready($conn);
    if($_SERVER['REQUEST_METHOD']==='GET')bn_reply(200,['success'=>true,'abilitato'=>(bool)$enabled,'publicKey'=>$enabled?$vapid['publicKey']:null]);
    if($_SERVER['REQUEST_METHOD']!=='POST')bn_reply(405,['success'=>false,'error'=>'Metodo non valido']);
    if(empty($_SESSION['bambini_csrf'])||!hash_equals($_SESSION['bambini_csrf'],$_SERVER['HTTP_X_GF_CSRF']??''))bn_reply(403,['success'=>false,'error'=>'Accesso negato']);
    $raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new InvalidArgumentException('Richiesta troppo grande');
    $p=json_decode($raw,true);
    if(!is_array($p))throw new InvalidArgumentException('Richiesta non valida');
    $sub=gf_bn_subscription($p['iscrizione']??null);$hash=hash('sha256',$sub['endpoint']);
    if(($p['azione']??null)==='disattiva'){
        if(!gf_bn_ready($conn))throw new InvalidArgumentException('Notifiche non configurate');
        $deleted=gf_b_exec($conn,'DELETE FROM bambini_push_iscrizioni WHERE id_famiglia=? AND id_utente=? AND endpoint_hash=?','iis',$f,$uid,$hash);
        bn_reply(200,['success'=>true,'rimossa'=>$deleted>0]);
    }
    if(($p['azione']??null)!=='attiva'||!$enabled)throw new InvalidArgumentException('Notifiche push non abilitate sul server');
    // Explicit opt-in; a browser endpoint is bound to the account that registers it.
    gf_b_exec($conn,'INSERT INTO bambini_push_iscrizioni (id_famiglia,id_utente,endpoint_hash,iscrizione) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE id_famiglia=VALUES(id_famiglia),id_utente=VALUES(id_utente),iscrizione=VALUES(iscrizione)','iiss',$f,$uid,$hash,json_encode($sub,JSON_THROW_ON_ERROR));
    bn_reply(200,['success'=>true]);
}catch(InvalidArgumentException $e){bn_reply(422,['success'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){error_log('Iscrizione push bambini: '.get_class($e));bn_reply(500,['success'=>false,'error'=>'Servizio non disponibile']);}
