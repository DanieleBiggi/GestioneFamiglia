<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/session_check.php';
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/permissions.php';
require_once __DIR__.'/../includes/organizzazione_bambini.php';
require_once __DIR__.'/../includes/turni_google_variazioni.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function b_reply(int $status,array $data):void {http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE);exit;}
try {
    $f=(int)($_SESSION['id_famiglia_gestione']??0);$uid=(int)($_SESSION['utente_id']??0);
    if(!$f||!$uid||!has_permission($conn,'page:turni.php','view')||!gf_b_rows($conn,'SELECT id_u2f FROM utenti2famiglie WHERE id_famiglia=? AND id_utente=?','ii',$f,$uid))b_reply(403,['success'=>false,'error'=>'Accesso negato']);
    if($_SERVER['REQUEST_METHOD']==='GET'){
        $from=gf_b_date($_GET['from']??null);$to=gf_b_date($_GET['to']??null);
        $state=gf_b_state($conn,$f,$from,$to);
        $resolved=gf_b_resolved($state,$from,$to);
        $changes=gf_tgv_read($conn,$f,gf_b_date_add($from,-1),gf_b_date_add($to,1));
        $visible=array_values(array_filter($changes,fn($c)=>$c['giorno']>=$from&&$c['giorno']<=$to));
        b_reply(200,['success'=>true]+$state+gf_b_calendar($conn,$f,$from,$to)+$resolved+['avvisi_visualizzazione'=>gf_b_display_alerts($state,$resolved,$from,$to),'avvisi_coperture_da_rivedere'=>gf_b_shift_reviews($state,$resolved,$changes),'variazioni_turni'=>$visible,'variazioni_disponibili'=>gf_tgv_ready($conn)]);
    }
    if($_SERVER['REQUEST_METHOD']!=='POST')b_reply(405,['success'=>false,'error'=>'Metodo non valido']);
    if(!has_permission($conn,'table:turni_calendario','update')||empty($_SESSION['bambini_csrf'])||!hash_equals($_SESSION['bambini_csrf'],$_SERVER['HTTP_X_GF_CSRF']??''))b_reply(403,['success'=>false,'error'=>'Accesso negato']);
    $raw=file_get_contents('php://input',false,null,0,131073);if(strlen($raw)>131072)throw new InvalidArgumentException('Richiesta troppo grande');
    $p=json_decode($raw,true);
    if(!is_array($p))throw new InvalidArgumentException('JSON non valido');
    // Explicit, idempotent family-level acknowledgement; never alters an assignment.
    if(($p['azione']??null)==='leggi_variazione'){
        if(!gf_tgv_ack($conn,$f,gf_b_id($p['id']??null)))b_reply(404,['success'=>false,'error'=>'Variazione non disponibile']);
        b_reply(200,['success'=>true]);
    }
    if(($p['dry_run']??null)===true)b_reply(200,['success'=>true]+gf_b_preview($conn,$f,$p));
    if(($p['dry_run']??null)!==false)throw new InvalidArgumentException('Specificare dry_run');
    b_reply(200,['success'=>true,'salvato'=>true]+gf_b_apply($conn,$f,$p));
} catch(InvalidArgumentException $e){b_reply(422,['success'=>false,'error'=>$e->getMessage()]);}
catch(RuntimeException $e){if($e->getCode()===409)b_reply(409,['success'=>false,'error'=>$e->getMessage()]);error_log('Organizzazione bambini error '.get_class($e));b_reply(500,['success'=>false,'error'=>'Servizio non disponibile']);}
catch(Throwable $e){error_log('Organizzazione bambini error '.get_class($e));b_reply(500,['success'=>false,'error'=>'Servizio non disponibile']);}
