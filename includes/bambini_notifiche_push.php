<?php
declare(strict_types=1);
function gf_bn_send_push(array $vapid,array $subscription,array $batch) {
    $autoload=__DIR__.'/../push/vendor/autoload.php';
    if(!is_file($autoload))throw new RuntimeException('Installare la dipendenza Web Push');
    require_once $autoload;
    $webPush=new \Minishlink\WebPush\WebPush(['VAPID'=>$vapid],[],10);
    // Only a generic count on the lock screen; sensitive family details stay in the authenticated app.
    $payload=json_encode(['title'=>'Gestione Famiglia','body'=>count($batch).' nuovi avvisi di turni e copertura bambini'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $report=$webPush->sendOneNotification(\Minishlink\WebPush\Subscription::create($subscription),$payload,['TTL'=>3600]);
    return $report->isSuccess()?true:($report->isSubscriptionExpired()?'expired':false);
}
