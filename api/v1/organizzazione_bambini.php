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
        $resolved=gf_b_resolved($state,$from,$to);
        $changes=gf_tgv_read($conn,$f,gf_b_date_add($from,-1),gf_b_date_add($to,1));
        $visible=array_values(array_filter($changes,fn($c)=>$c['giorno']>=$from&&$c['giorno']<=$to));
        api_reply(200,['success'=>true]+$state+gf_b_calendar($conn,$f,$from,$to)+$resolved+['avvisi_coperture_da_rivedere'=>gf_b_shift_reviews($state,$resolved,$changes),'variazioni_turni'=>$visible,'variazioni_disponibili'=>gf_tgv_ready($conn)]+['nota'=>'Disponibilità dalle regole esplicite; in modalità Google aggiornata, giorni senza turni nei mesi con turni ordinari importati (Matt, Pome, Notte) e orari validi equivalgono a riposo. Mesi senza turni ordinari, anche con soli corsi, restano da verificare.']);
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
