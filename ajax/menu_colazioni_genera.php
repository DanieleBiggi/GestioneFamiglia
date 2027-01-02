<?php
header('Content-Type: application/json; charset=utf-8');
require '../includes/session_check.php';
require '../includes/db.php';
require_once '../includes/permissions.php';
require_once '../includes/menu_colazioni_master.php';
$conn->set_charset('utf8mb4');
$family=(int)($_SESSION['id_famiglia_gestione']??0);
function breakfast_web_reply(int $status,array $payload): void {
    http_response_code($status);echo json_encode($payload,JSON_UNESCAPED_UNICODE);exit;
}
if($_SERVER['REQUEST_METHOD']!=='POST')breakfast_web_reply(405,['success'=>false,'error'=>'Metodo non supportato']);
$token=$_POST['csrf_token']??null;
if(!$family||!has_permission($conn,'page:menu_cene.php','view')||!has_permission($conn,'ajax:update_menu_cena','update')
    ||!is_string($token)||empty($_SESSION['menu_config_csrf'])||!hash_equals($_SESSION['menu_config_csrf'],$token))
    breakfast_web_reply(403,['success'=>false,'error'=>'Accesso negato o sessione scaduta']);
try{
    $raw=$_POST['week_start']??null;
    $start=is_string($raw)?DateTimeImmutable::createFromFormat('!Y-m-d',$raw,new DateTimeZone('Europe/Rome')):false;
    if(!$start||$start->format('Y-m-d')!==$raw||$start->format('N')!=='1')throw new InvalidArgumentException('Specificare un lunedì valido');
    $mode=$_POST['mode']??null;
    if(!in_array($mode,['preview','confirm'],true))throw new InvalidArgumentException('Modalità non valida');
    $conn->begin_transaction();
    menu_rel_lock_family($conn,$family);
    $report=menu_breakfast_generation($conn,$family,$start);
    if($mode==='preview'){$conn->rollback();breakfast_web_reply(200,['success'=>true,'anteprima'=>$report]);}
    $expected=$_POST['expected_hash']??null;
    if(!is_string($expected)||!hash_equals($report['expected_hash'],$expected)){
        $conn->rollback();breakfast_web_reply(409,['success'=>false,'error'=>'Menù modificato: ripetere l’anteprima']);
    }
    $generated=menu_breakfast_generate($conn,$family,$report);
    $conn->commit();
    breakfast_web_reply(200,['success'=>true,'giorni_generati'=>$generated]);
}catch(InvalidArgumentException $e){$conn->rollback();breakfast_web_reply(422,['success'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){$conn->rollback();error_log('Generazione colazioni: '.$e->getMessage());breakfast_web_reply(500,['success'=>false,'error'=>'Impossibile generare le colazioni']);}
