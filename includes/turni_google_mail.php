<?php
// Uses existing private SMTP configuration, only from the CLI cron.
function gf_tga_send_mail(array $smtp,string $recipient,string $reason,array $status):bool {
    return gf_tga_mail_message($smtp,$recipient,'Gestione Famiglia - sincronizzazione turni bloccata',"La sincronizzazione automatica dei turni non è riuscita.\n\n".$reason."\nUltima sincronizzazione riuscita: ".($status['label']??'Mai')."\n\nVerifica Gestione Famiglia > Turni. Se il tipo è nuovo, aggiorna la mappatura nel file config/turni_google.php e conferma l'eventuale anteprima. I turni precedenti sono conservati.");
}
function gf_tga_mail_message(array $smtp,string $recipient,string $subject,string $body):bool {
    if(!filter_var($recipient,FILTER_VALIDATE_EMAIL)||empty($smtp['mail_user'])||empty($smtp['mail_pwd'])){
        error_log('Avviso turni: configurare alert_email e credenziali SMTP');return false;
    }
    require_once __DIR__.'/../libs/PHPMailer/Exception.php';
    require_once __DIR__.'/../libs/PHPMailer/PHPMailer.php';
    require_once __DIR__.'/../libs/PHPMailer/SMTP.php';
    $mail=new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();$mail->Host='smtps.aruba.it';$mail->SMTPAuth=true;
    $mail->Username=$smtp['mail_user'];$mail->Password=$smtp['mail_pwd'];
    $mail->SMTPSecure='ssl';$mail->Port=465;$mail->Timeout=10;$mail->CharSet='UTF-8';
    $mail->setFrom('assistenza@gestionefamiglia.it','Gestione Famiglia');
    $mail->addAddress($recipient);
    $mail->Subject=$subject;
    $mail->Body=$body;
    return $mail->send();
}
