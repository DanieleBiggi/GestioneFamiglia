<?php
// Operational incident, separate from the last successful import and from shift-change alerts.
class GfTgUnknownType extends RuntimeException {
    public function __construct(string $title) {
        $title=mb_substr(trim(preg_replace('/[[:cntrl:]]/u',' ', $title)??''),0,160,'UTF-8');
        parent::__construct('Tipo turno Google non riconosciuto: '.($title!==''?$title:'(senza titolo)'));
    }
}
function gf_tga_reason(Throwable $e):string {
    if($e instanceof GfTgUnknownType)return $e->getMessage();
    if($e instanceof Google_Service_Exception || $e instanceof \Google\Service\Exception){
        if(in_array((int)$e->getCode(),[401,403,404],true))return 'Accesso al calendario Google non riuscito: verificare ID e autorizzazioni.';
        return 'Google Calendar non disponibile: verificare i log.';
    }
    return 'Sincronizzazione non riuscita: verificare i log.';
}
function gf_tga_read(mysqli $db,int $family):?array {
    try {
        $q=$db->prepare('SELECT motivo,primo_errore,ultimo_errore,ultimo_invio,ultimo_tentativo FROM turni_google_avvisi_sync WHERE id_famiglia=?');
        $q->bind_param('i',$family);$q->execute();$row=$q->get_result()->fetch_assoc();$q->close();
        return $row?:null;
    } catch(Throwable $e){return null;} // Compatible during staged deployment.
}
// Called only while the existing per-family synchronization lock is held, AFTER rollback.
function gf_tga_record(mysqli $db,int $family,string $reason,?callable $notify=null):void {
    try {
        $q=$db->prepare('INSERT INTO turni_google_avvisi_sync (id_famiglia,motivo,primo_errore,ultimo_errore) VALUES (?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE motivo=VALUES(motivo),ultimo_errore=VALUES(ultimo_errore)');
        $q->bind_param('is',$family,$reason);$q->execute();$q->close();
        if(!$notify)return;
        // One message per uninterrupted incident, then at most daily; retry a failed SMTP attempt after an hour.
        $q=$db->prepare('UPDATE turni_google_avvisi_sync SET ultimo_tentativo=UTC_TIMESTAMP() WHERE id_famiglia=? AND (ultimo_invio IS NULL OR ultimo_invio<=UTC_TIMESTAMP()-INTERVAL 24 HOUR) AND (ultimo_tentativo IS NULL OR ultimo_tentativo<=UTC_TIMESTAMP()-INTERVAL 1 HOUR)');
        $q->bind_param('i',$family);$q->execute();$claimed=$q->affected_rows===1;$q->close();
        if(!$claimed)return;
        if(!$notify($reason,gf_turni_google_status($db,$family)))return;
        $q=$db->prepare('UPDATE turni_google_avvisi_sync SET ultimo_invio=UTC_TIMESTAMP() WHERE id_famiglia=?');
        $q->bind_param('i',$family);$q->execute();$q->close();
    }catch(Throwable $e){error_log('Avviso sincronizzazione turni non registrato/inviato: '.get_class($e));}
}
function gf_tga_clear(mysqli $db,int $family):void {
    try {
        $q=$db->prepare('DELETE FROM turni_google_avvisi_sync WHERE id_famiglia=?');
        $q->bind_param('i',$family);$q->execute();$q->close();
    }catch(Throwable $e){error_log('Avviso sincronizzazione turni non cancellato: '.get_class($e));}
}
