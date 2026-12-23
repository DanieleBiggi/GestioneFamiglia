<?php
header('Content-Type: application/json; charset=utf-8');
require_once '../includes/session_check.php';
require_once '../includes/db.php';
require_once '../includes/permissions.php';
require_once '../includes/menu_catalogo.php';
$conn->set_charset('utf8mb4');
$family=(int)($_SESSION['id_famiglia_gestione']??0);
$post=$_SERVER['REQUEST_METHOD']==='POST';
if(!$family||!has_permission($conn,'page:menu_cene_config.php',$post?'update':'view')) {
    http_response_code(403); echo json_encode(['success'=>false,'error'=>'Accesso negato']); exit;
}
try {
    if(!$post) { echo json_encode(['success'=>true]+mc_catalog($conn,$family),JSON_THROW_ON_ERROR); exit; }
    $token=$_POST['csrf_token']??'';
    if(!is_string($token)||empty($_SESSION['menu_config_csrf'])||!hash_equals($_SESSION['menu_config_csrf'],$token)) {
        http_response_code(403); echo json_encode(['success'=>false,'error'=>'Sessione scaduta']); exit;
    }
    $body=json_decode($_POST['json']??'',true,64,JSON_THROW_ON_ERROR);
    $conn->begin_transaction(); menu_rel_lock_family($conn,$family);
    $plan=mc_plan($conn,$family,$body); $hash=mc_hash($family,$plan);
    if(($body['dry_run']??false)===true) {
        $conn->rollback(); echo json_encode(['success'=>true,'anteprima'=>$plan,'expected_hash'=>$hash]); exit;
    }
    if(!is_string($body['expected_hash']??null)||!hash_equals($hash,$body['expected_hash'])) {
        $conn->rollback(); http_response_code(409); echo json_encode(['success'=>false,'error'=>'Dati cambiati: ripetere anteprima']); exit;
    }
    $id=mc_apply($conn,$family,$plan); $conn->commit();
    echo json_encode(['success'=>true,'id'=>$id]);
} catch(InvalidArgumentException|JsonException $e) { $conn->rollback(); http_response_code(422); echo json_encode(['success'=>false,'error'=>$e->getMessage()]); }
catch(Throwable $e) { $conn->rollback(); error_log($e->getMessage()); http_response_code(500); echo json_encode(['success'=>false,'error'=>'Errore catalogo']); }
