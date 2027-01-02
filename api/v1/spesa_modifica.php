<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../../includes/menu_catalogo.php';
api_method('POST');
try {
    $body=api_body(); $dry=($body['dry_run']??false)===true;
    $action=$body['azione']??null; $id=$body['id']??null;
    if(!is_int($id)||$id<1||!in_array($action,['modifica','elimina'],true)) api_error(422,'ID o azione non valida');
    $fields=$body['campi']??[];
    if(!is_array($fields)||array_diff(array_keys($fields),['nome','quantita','checked'])||($action==='elimina'&&$fields))
        api_error(422,'Campi non validi: usare spesa_verifica.php per note e associazioni relazionali');
    foreach($fields as $key=>$v) {
        if($key==='checked') { if(!is_bool($v)) api_error(422,'checked deve essere booleano'); $fields[$key]=(int)$v; }
        else $fields[$key]=api_str($v,$key==='nome'?255:100,$key==='nome');
    }
    if(!$dry) $request=api_request_id();
    $conn->begin_transaction(); menu_rel_lock_family($conn,$familyId);
    $rows=mc_query($conn,'SELECT id,nome,quantita,note,checked FROM lista_spesa WHERE id_famiglia=? AND id=? FOR UPDATE','ii',$familyId,$id);
    if(!$rows) { $conn->rollback(); api_error(404,'Prodotto non trovato nella famiglia'); }
    $before=$rows[0]; $after=$action==='elimina'?null:array_replace($before,$fields);
    $associations=mc_query($conn,'SELECT id,id_menu_piatto,id_ingrediente,week_start,giorno,pasto,tipo,ordine,nome_piatto,id_piatto_snapshot,era_collegato FROM lista_spesa_associazioni WHERE id_lista_spesa=? ORDER BY id FOR UPDATE','i',$id);
    $plan=['azione'=>$action,'prima'=>$before,'dopo'=>$after,'associazioni'=>$associations];
    $hash=mc_hash($familyId,$plan);
    if($dry) { $conn->rollback(); api_reply(200,['success'=>true,'dry_run'=>true,'anteprima'=>$plan,'expected_hash'=>$hash]); }
    if(!is_string($body['expected_hash']??null)||!hash_equals($hash,$body['expected_hash'])) {
        $conn->rollback(); api_error(409,'Anteprima mancante o non aggiornata');
    }
    api_claim_request($conn,$familyId,'spesa_modifica',$request);
    if($action==='elimina') mc_query($conn,'DELETE FROM lista_spesa WHERE id_famiglia=? AND id=?','ii',$familyId,$id);
    else mc_query($conn,'UPDATE lista_spesa SET nome=?,quantita=?,checked=? WHERE id_famiglia=? AND id=?','ssiii',$after['nome'],$after['quantita'],$after['checked'],$familyId,$id);
    $conn->commit(); api_reply(200,['success'=>true,'risultato'=>$plan]);
} catch(Throwable $e) { $conn->rollback(); api_json_error($e); }
