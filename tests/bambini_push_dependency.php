<?php
declare(strict_types=1);
// The generic PHP suite has no optional push vendor directory.
if(getenv('GF_B_PUSH_TEST')!=='1')exit(0);
// No external requests: verify package availability, VAPID key generation and subscription construction.
require __DIR__.'/../push/vendor/autoload.php';
$keys=\Minishlink\WebPush\VAPID::createVapidKeys();
$vapid=['subject'=>'mailto:test@example.invalid']+$keys;
$push=new \Minishlink\WebPush\WebPush(['VAPID'=>$vapid],[],10);
$sub=\Minishlink\WebPush\Subscription::create(['endpoint'=>'https://fcm.googleapis.com/fcm/send/test','keys'=>['p256dh'=>$keys['publicKey'],'auth'=>rtrim(strtr(base64_encode(random_bytes(16)),'+/','-_'),'=')]]);
if(!$sub||!$push||strlen($keys['publicKey'])!==87)throw new RuntimeException('Dipendenza Web Push non utilizzabile');
echo "Test dipendenza Web Push OK\n";
