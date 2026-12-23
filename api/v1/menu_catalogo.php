<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../../includes/menu_catalogo.php';
api_method('GET','POST');
try {
    if($_SERVER['REQUEST_METHOD']==='GET') api_reply(200,['success'=>true]+mc_catalog($conn,$familyId));
    $body=api_body(); $dry=($body['dry_run']??false)===true;
    if(!$dry) $request=api_request_id();
    $conn->begin_transaction(); menu_rel_lock_family($conn,$familyId);
    $plan=mc_plan($conn,$familyId,$body); $hash=mc_hash($familyId,$plan);
    if($dry) { $conn->rollback(); api_reply(200,['success'=>true,'dry_run'=>true,'anteprima'=>$plan,'expected_hash'=>$hash]); }
    if(!is_string($body['expected_hash']??null)||!hash_equals($hash,$body['expected_hash'])) {
        $conn->rollback(); api_error(409,'Anteprima mancante o non aggiornata');
    }
    api_claim_request($conn,$familyId,'menu_catalogo',$request);
    $id=mc_apply($conn,$familyId,$plan); $conn->commit();
    api_reply(200,['success'=>true,'id'=>$id,'risultato'=>$plan]);
} catch(InvalidArgumentException $e) { $conn->rollback(); api_error(422,$e->getMessage()); }
catch(Throwable $e) { $conn->rollback(); api_json_error($e); }
