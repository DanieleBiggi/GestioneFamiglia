<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
ini_set('display_errors','0');
require_once __DIR__.'/../includes/session_check.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/permissions.php';
require_once __DIR__.'/../includes/turni_google_sync.php';
try {
    $family=(int)($_SESSION['id_famiglia_gestione']??0);
    $user=(int)($_SESSION['utente_id']??0);
    $csrf=(string)($_SERVER['HTTP_X_CSRF_TOKEN']??'');
    if($_SERVER['REQUEST_METHOD']!=='POST'||!$family||!$user||!has_permission($conn,'table:turni_calendario','update')||
       empty($_SESSION['turni_google_csrf'])||!hash_equals($_SESSION['turni_google_csrf'],$csrf)){
        http_response_code(403);echo json_encode(['success'=>false,'message'=>'Accesso negato']);exit;
    }
    $q=gf_tg_query($conn,'SELECT id_u2f FROM utenti2famiglie WHERE id_famiglia=? AND id_utente=?','ii',[$family,$user]);
    $valid=(bool)$q->get_result()->fetch_assoc();$q->close();
    if(!$valid){http_response_code(403);echo json_encode(['success'=>false,'message'=>'Accesso negato']);exit;}
    $data=json_decode(file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR);
    $mode=$data['mode']??'auto';
    if(!in_array($mode,['auto','preview','confirm'],true))throw new RuntimeException('Modalità non valida');
    session_write_close();
    echo json_encode(gf_tg_run($conn,$family,$mode,$data['hash']??null),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
} catch(Throwable $e){
    http_response_code(409);
    error_log('Turni Google: '.$e->getMessage());
    echo json_encode(['success'=>false,'message'=>$e instanceof RuntimeException?$e->getMessage():'Sincronizzazione non riuscita; ultimi dati validi conservati']);
}
