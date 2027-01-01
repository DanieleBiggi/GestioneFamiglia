<?php
// Aruba scheduled PHP script. No public HTTP entry point, session or user input.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../includes/turni_google_sync.php';
require_once __DIR__.'/../includes/family_google_sync.php';
try{
    $turniConfig=gf_turni_google_config();
    $family=(int)($turniConfig['family_id']??0);
    $shiftsEnabled=gf_turni_google_enabled($family);
    $eventsEnabled=$family>0&&($turniConfig['family_events_auto']??false)===true;
    if(!$shiftsEnabled&&!$eventsEnabled&&!($family>0&&(!empty($turniConfig['bambini_alert_email'])||($turniConfig['bambini_push_enabled']??false)===true))){echo "Sincronizzazioni disattivate\n";exit(0);}
    $recipient=(string)($turniConfig['alert_email']??'');
    require_once __DIR__.'/../includes/db.php';
    require_once __DIR__.'/../includes/turni_google_mail.php';
    $notify=$recipient!==''?fn($reason,$status)=>gf_tga_send_mail($config,$recipient,$reason,$status):null;
    $shifts=$shiftsEnabled?fn()=>gf_tg_run($conn,$family,'auto',null,null,$notify):fn()=>['success'=>true,'disabled'=>true];
    $events=$eventsEnabled?function()use($conn,$family){
        [$first,$last]=gf_fg_window();
        try{return gf_fg_sync($conn,$family,$first,$last);}
        catch(Throwable $e){gf_fg_log($conn,null,'general','error',$e->getMessage());throw $e;}
    }:null;
    $results=gf_fg_run_jobs($shifts,$events);
    $exitCode=0;
    foreach($results as $name=>$result){
        echo $name.': '.json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n";
        if(empty($result['success'])){fwrite(STDERR,"Sincronizzazione $name non riuscita\n");$exitCode=1;}
        elseif(!empty($result['preview'])&&$exitCode===0){fwrite(STDERR,"Anteprima turni da confermare dalla pagina Turni\n");$exitCode=2;}
    }
    // Optional notifications are independent of the import outcome and retry on subsequent cron runs.
    $childRecipient=trim((string)($turniConfig['bambini_alert_email']??''));
    $pushEnabled=($turniConfig['bambini_push_enabled']??false)===true;
    if($family>0&&($childRecipient!==''||$pushEnabled)){
        try{
            require_once __DIR__.'/../includes/bambini_notifiche.php';
            require_once __DIR__.'/../includes/bambini_notifiche_push.php';
            $vapid=gf_bn_vapid($turniConfig);
            if($pushEnabled&&!$vapid){fwrite(STDERR,"Configurare chiavi VAPID\n");$exitCode=1;}
            $email=$childRecipient!==''?fn($batch)=>gf_tga_mail_message($config,$childRecipient,'Gestione Famiglia - avvisi bambini',implode("\n",array_column($batch,'testo'))."\n\nAprire Gestione Famiglia > Bambini per verificare."):null;
            $push=$pushEnabled&&$vapid?fn($subscription,$batch)=>gf_bn_send_push($vapid,$subscription,$batch):null;
            $notice=gf_bn_run($conn,$family,$turniConfig,$email,$push);
            echo 'Bambini: '.json_encode($notice,JSON_THROW_ON_ERROR)."\n";
            if(!$notice['success'])$exitCode=1;
        }catch(Throwable $e){fwrite(STDERR,"Notifiche bambini non riuscite\n");$exitCode=1;}
    }
    exit($exitCode);
}catch(Throwable $e){fwrite(STDERR,"Sincronizzazione non riuscita: ".$e->getMessage()."\n");exit(1);}
