<?php
header('Content-Type: application/json');
require_once __DIR__.'/../includes/session_check.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/permissions.php';
require_once __DIR__.'/../includes/turni_google_config.php';
require_once __DIR__.'/../includes/family_google_sync.php';
$idFamiglia=(int)($_SESSION['id_famiglia_gestione']??0);
$user=(int)($_SESSION['utente_id']??0);
$csrf=(string)($_SERVER['HTTP_X_CSRF_TOKEN']??'');
$configured=(int)(gf_turni_google_config()['family_id']??0);
if($_SERVER['REQUEST_METHOD']!=='POST'||!$idFamiglia||!$user||
    ($configured>0&&$configured!==$idFamiglia)||!has_permission($conn,'table:turni_calendario','update')||
    empty($_SESSION['turni_google_csrf'])||!hash_equals($_SESSION['turni_google_csrf'],$csrf)){
    http_response_code(403);echo json_encode(['success'=>false,'message'=>'Accesso negato']);exit;
}
$q=gf_fg_query($conn,'SELECT id_u2f FROM utenti2famiglie WHERE id_famiglia=? AND id_utente=?','ii',[$idFamiglia,$user]);
$member=(bool)$q->get_result()->fetch_assoc();$q->close();
if(!$member){http_response_code(403);echo json_encode(['success'=>false,'message'=>'Accesso negato']);exit;}
$data=json_decode(file_get_contents('php://input'),true);
$year=(int)($data['year']??0);$month=(int)($data['month']??-1);
if($year<1970||$year>2100||$month<0||$month>11){http_response_code(400);echo json_encode(['success'=>false,'message'=>'Parametri non validi']);exit;}
$first=sprintf('%04d-%02d-01',$year,$month+1);
$last=(new DateTimeImmutable($first,new DateTimeZone('Europe/Rome')))->modify('last day of this month')->format('Y-m-d');
session_write_close();
try{echo json_encode(gf_fg_sync($conn,$idFamiglia,$first,$last),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
catch(Throwable $e){gf_fg_log($conn,null,'general','error',$e->getMessage());http_response_code(409);echo json_encode(['success'=>false,'message'=>'Sincronizzazione eventi non riuscita: verificare il registro.']);}
