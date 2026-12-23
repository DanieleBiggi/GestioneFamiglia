<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../../includes/spesa_relazionale.php';
api_method('GET','POST');
try {
    if($_SERVER['REQUEST_METHOD']==='GET'){
        $week=spesa_week($_GET['week_start']??null)->format('Y-m-d');
        $conn->begin_transaction();$result=spesa_verification($conn,$familyId,$week);$conn->commit();
        api_reply(200,['success'=>true]+$result);
    }
    $body=api_body();$dry=($body['dry_run']??false)===true;
    if(!$dry)$request=api_request_id();
    $conn->begin_transaction();menu_rel_lock_family($conn,$familyId);
    $plan=spesa_edit_plan($conn,$familyId,$body);$hash=mc_hash($familyId,$plan);
    if($dry){$conn->rollback();api_reply(200,['success'=>true,'dry_run'=>true,'anteprima'=>$plan,'expected_hash'=>$hash]);}
    if(!is_string($body['expected_hash']??null)||!hash_equals($hash,$body['expected_hash'])){
        $conn->rollback();api_error(409,'Lista o menù cambiati: ripetere anteprima');
    }
    api_claim_request($conn,$familyId,'spesa_verifica',$request);
    $ids=spesa_apply_plan($conn,$familyId,$plan);$conn->commit();
    api_reply(200,['success'=>true,'ids'=>$ids,'risultato'=>$plan]);
} catch(InvalidArgumentException $e){$conn->rollback();api_error(422,$e->getMessage());}
catch(Throwable $e){$conn->rollback();api_json_error($e);}
