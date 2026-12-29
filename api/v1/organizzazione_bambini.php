<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../../includes/organizzazione_bambini.php';
require_once __DIR__.'/../../includes/turni_google_variazioni.php';
api_method('GET','POST');
try {
    $f=(int)$familyId;
    if ($_SERVER['REQUEST_METHOD']==='GET') {
        $from=gf_b_date($_GET['from']??null);$to=gf_b_date($_GET['to']??null);
        $state=gf_b_state($conn,$f,$from,$to);
        api_reply(200,['success'=>true]+$state+gf_b_calendar($conn,$f,$from,$to)+gf_b_resolved($state,$from,$to)+['variazioni_turni'=>gf_tgv_read($conn,$f,$from,$to),'variazioni_disponibili'=>gf_tgv_ready($conn)]+['nota'=>'Disponibilità calcolate solo dalle regole esplicite; turno mancante non equivale a riposo.']);
    }
    $p=api_body();
    if(($p['dry_run']??null)===true)api_reply(200,['success'=>true]+gf_b_preview($conn,$f,$p));
    if(($p['dry_run']??null)!==false)api_error(422,'Specificare dry_run');
    $rid=api_request_id();
    $result=gf_b_apply($conn,$f,$p,function()use($conn,$f,$rid){api_claim_request($conn,$f,'organizzazione_bambini',$rid);});
    api_reply(200,['success'=>true,'salvato'=>true]+$result);
} catch(InvalidArgumentException $e){api_error(422,$e->getMessage());}
catch(RuntimeException $e){if($e->getCode()===409)api_error(409,$e->getMessage());api_json_error($e);}
catch(Throwable $e){api_json_error($e);}
