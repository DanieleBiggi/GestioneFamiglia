<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
session_start();
require_once '../includes/db.php';
require_once '../includes/permissions.php';
require_once '../includes/spesa_relazionale.php';
$conn->set_charset('utf8mb4');
function spesa_ajax_reply(int $status,array $body): never {
    http_response_code($status);echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit;
}
$family=(int)($_SESSION['id_famiglia_gestione']??0);
if(empty($_SESSION['utente_id'])||!$family||!has_permission($conn,'ajax:get_lista_spesa','view')||!has_permission($conn,'ajax:get_menu_cene','view'))
    spesa_ajax_reply(403,['success'=>false,'error'=>'Accesso negato']);
try {
    if($_SERVER['REQUEST_METHOD']==='GET'){
        $week=spesa_week($_GET['week_start']??null)->format('Y-m-d');
        $conn->begin_transaction();$r=spesa_verification($conn,$family,$week);$conn->commit();
        spesa_ajax_reply(200,['success'=>true]+$r);
    }
    if($_SERVER['REQUEST_METHOD']!=='POST')spesa_ajax_reply(405,['success'=>false,'error'=>'Metodo non valido']);
    $token=$_POST['csrf_token']??null;
    if(!is_string($token)||empty($_SESSION['spesa_csrf'])||!hash_equals($_SESSION['spesa_csrf'],$token))
        spesa_ajax_reply(403,['success'=>false,'error'=>'Sessione scaduta']);
    $raw=$_POST['json']??'';
    if(!is_string($raw)||strlen($raw)>131072)throw new InvalidArgumentException('Dati troppo grandi');
    $body=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    if(!is_array($body))throw new InvalidArgumentException('Dati non validi');
    $ops=$body['operazioni']??null;
    if(!is_array($ops))throw new InvalidArgumentException('Operazioni non valide');
    foreach($ops as $op){
        if(!is_array($op))throw new InvalidArgumentException('Operazione non valida');
        $create=($op['azione']??null)==='crea';
        if(!has_permission($conn,$create?'ajax:add_lista_spesa':'ajax:update_lista_spesa',$create?'insert':'update'))
            spesa_ajax_reply(403,['success'=>false,'error'=>'Accesso negato']);
    }
    $conn->begin_transaction();menu_rel_lock_family($conn,$family);
    $plan=spesa_edit_plan($conn,$family,$body);$hash=mc_hash($family,$plan);
    if(($body['dry_run']??false)===true){
        $conn->rollback();spesa_ajax_reply(200,['success'=>true,'anteprima'=>$plan,'expected_hash'=>$hash]);
    }
    if(!is_string($body['expected_hash']??null)||!hash_equals($hash,$body['expected_hash'])){
        $conn->rollback();spesa_ajax_reply(409,['success'=>false,'error'=>'Lista o menù cambiati: ripetere anteprima']);
    }
    $ids=spesa_apply_plan($conn,$family,$plan);$conn->commit();
    spesa_ajax_reply(200,['success'=>true,'ids'=>$ids]);
} catch(InvalidArgumentException|JsonException $e){$conn->rollback();spesa_ajax_reply(422,['success'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){$conn->rollback();error_log('spesa_verifica: '.$e->getMessage());spesa_ajax_reply(500,['success'=>false,'error'=>'Errore durante verifica o salvataggio']);}
