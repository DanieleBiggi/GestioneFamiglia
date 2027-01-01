<?php
declare(strict_types=1);
require_once __DIR__.'/organizzazione_bambini.php';
require_once __DIR__.'/turni_google_variazioni.php';

function gf_bn_ready(mysqli $db):bool {
    $q=$db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('bambini_push_iscrizioni','bambini_notifiche_inviate')");
    return $q->num_rows===2;
}
function gf_bn_vapid(array $config):array {
    $v=$config['bambini_push_vapid']??[];
    return is_array($v)&&!empty($v['publicKey'])&&!empty($v['privateKey'])&&!empty($v['subject'])?$v:[];
}
function gf_bn_subscription($s):array {
    if(!is_array($s)||!is_string($s['endpoint']??null)||strlen($s['endpoint'])>2048)throw new InvalidArgumentException('Iscrizione push non valida');
    $url=parse_url($s['endpoint']);$host=strtolower($url['host']??'');
    // Only browser-vendor push services; reject arbitrary outbound URLs.
    $allowed=in_array($host,['fcm.googleapis.com','updates.push.services.mozilla.com','web.push.apple.com'],true)||preg_match('/^[a-z0-9-]+\.notify\.windows\.com$/D',$host);
    if(!$url||($url['scheme']??'')!=='https'||!$allowed||isset($url['user'])||isset($url['pass'])||isset($url['fragment'])||isset($url['port'])||empty($url['path']))throw new InvalidArgumentException('Servizio push non supportato');
    $keys=$s['keys']??null;
    if(!is_array($keys)||!is_string($keys['p256dh']??null)||!is_string($keys['auth']??null)||!preg_match('/^[A-Za-z0-9_-]{87}$/D',$keys['p256dh'])||!preg_match('/^[A-Za-z0-9_-]{22}$/D',$keys['auth']))throw new InvalidArgumentException('Chiavi push non valide');
    return ['endpoint'=>$s['endpoint'],'keys'=>['p256dh'=>$keys['p256dh'],'auth'=>$keys['auth']]];
}
function gf_bn_collect(array $state,array $resolved,array $changes,string $from,string $to):array {
    $out=[];$names=array_column($state['bambini'],'nome','id');$people=array_column($state['responsabili'],'nome','id');
    $add=function(string $type,string $day,array $identity,string $line)use(&$out){
        $key=hash('sha256',json_encode([$type,$day,$identity],JSON_THROW_ON_ERROR));$out[$key]=['tipo'=>$type,'giorno'=>$day,'testo'=>$line];
    };
    // Never push a presumed coverage gap while the source calendar is stale.
    if(empty($state['turni_google_status']['stale'])){
        $display=gf_b_display_alerts($state,$resolved,$from,$to);
        foreach($display['fasce'] as $g){
            if($g['motivo']!=='da_organizzare')continue;
            $ids=$g['id_bambini'];sort($ids);$children=implode(' e ',array_map(fn($id)=>$names[$id]??'Bambino',$ids));
            $add('copertura',$g['giorno'],['fascia',$ids,$g['inizio'],$g['fine']],$g['giorno'].' · Da organizzare: '.$children.' '.$g['inizio'].'–'.$g['fine']);
        }
        foreach($display['assegnazioni'] as $g){
            $ids=$g['id_bambini'];sort($ids);$children=implode(' e ',array_map(fn($id)=>$names[$id]??'Bambino',$ids));
            $add('copertura',$g['giorno'],['accordo',$ids,$g['id_responsabile'],$g['inizio'],$g['fine']],$g['giorno'].' · Verificare accordo: '.$children.' · '.($people[$g['id_responsabile']]??'Responsabile').' '.$g['inizio'].'–'.$g['fine']);
        }
    }
    $fmt=fn($xs)=>$xs?implode(' / ',array_map(fn($x)=>($x['descrizione']??'Turno').' '.substr((string)($x['ora_inizio']??''),0,5).'–'.substr((string)($x['ora_fine']??''),0,5),$xs)):'Nessun turno';
    foreach($changes as $c){
        if(!empty($c['letto_il']))continue;
        $add('turno',$c['giorno'],[(int)$c['id']],$c['giorno'].' · Cambio turno: '.$fmt($c['prima']).' → '.$fmt($c['dopo']));
    }
    return $out;
}
function gf_bn_deliver(mysqli $db,int $family,string $target,array $alerts,callable $send):int {
    $known=array_column(gf_b_rows($db,'SELECT chiave FROM bambini_notifiche_inviate WHERE id_famiglia=? AND destinatario=?','is',$family,$target),'chiave');
    $pending=array_diff_key($alerts,array_fill_keys($known,true));if(!$pending)return 0;
    if(!$send(array_values($pending)))throw new RuntimeException('Invio notifica non riuscito');
    foreach($pending as $key=>$a)gf_b_exec($db,'INSERT IGNORE INTO bambini_notifiche_inviate (id_famiglia,destinatario,chiave,tipo,giorno,inviato_il) VALUES (?,?,?,?,?,UTC_TIMESTAMP())','issss',$family,$target,$key,$a['tipo'],$a['giorno']);
    return count($pending);
}
function gf_bn_run(mysqli $db,int $family,array $cfg,?callable $email,?callable $push):array {
    if(!$email&&!$push)return ['success'=>true,'disabled'=>true];
    if(!gf_bn_ready($db))throw new RuntimeException('Applicare migrazione notifiche bambini');
    $lock='gf_bambini_notifiche_'.$family;
    if((int)(gf_b_rows($db,'SELECT GET_LOCK(?,5) acquired','s',$lock)[0]['acquired']??0)!==1)throw new RuntimeException('Notifiche occupate');
    try{
        $day=new DateTimeImmutable('today',new DateTimeZone('Europe/Rome'));
        $from=$day->format('Y-m-d');$to=$day->modify('+'.max(1,min(60,(int)($cfg['bambini_alert_giorni']??14))).' days')->format('Y-m-d');
        $state=gf_b_state($db,$family,$from,$to);
        $alerts=gf_bn_collect($state,gf_b_resolved($state,$from,$to),gf_tgv_read($db,$family,$from,$to,true),$from,$to);
        gf_b_exec($db,'DELETE FROM bambini_notifiche_inviate WHERE id_famiglia=? AND giorno<?','is',$family,$from);
        // Re-arm resolved gaps, but not during stale sync or outside the current horizon.
        if(empty($state['turni_google_status']['stale'])){
            $rows=gf_b_rows($db,"SELECT DISTINCT chiave FROM bambini_notifiche_inviate WHERE id_famiglia=? AND tipo='copertura' AND giorno BETWEEN ? AND ?",'iss',$family,$from,$to);
            foreach($rows as $r)if(!isset($alerts[$r['chiave']]))gf_b_exec($db,"DELETE FROM bambini_notifiche_inviate WHERE id_famiglia=? AND chiave=? AND tipo='copertura'",'is',$family,$r['chiave']);
        }
        $count=0;$failures=0;
        if($email)try{$count+=gf_bn_deliver($db,$family,hash('sha256','email:'.strtolower(trim((string)$cfg['bambini_alert_email']))),$alerts,$email);}catch(Throwable $e){$failures++;error_log('Invio email bambini non riuscito: '.get_class($e));}
        if($push){
            $subs=gf_b_rows($db,'SELECT p.id,p.endpoint_hash,p.iscrizione FROM bambini_push_iscrizioni p JOIN utenti u ON u.id=p.id_utente WHERE p.id_famiglia=? AND COALESCE(u.attivo,1)=1 AND EXISTS(SELECT 1 FROM utenti2famiglie uf WHERE uf.id_famiglia=p.id_famiglia AND uf.id_utente=p.id_utente)','i',$family);
            foreach($subs as $sub)try{
                $count+=gf_bn_deliver($db,$family,hash('sha256','push:'.$sub['endpoint_hash']),$alerts,function($batch)use($push,$sub,$db,$family){
                    $result=$push(gf_bn_subscription(json_decode($sub['iscrizione'],true,512,JSON_THROW_ON_ERROR)),$batch);
                    if($result==='expired'){gf_b_exec($db,'DELETE FROM bambini_push_iscrizioni WHERE id_famiglia=? AND id=?','ii',$family,(int)$sub['id']);return false;}
                    return $result===true;
                });
            }catch(Throwable $e){$failures++;error_log('Invio push bambini non riuscito: '.get_class($e));}
        }
        return ['success'=>$failures===0,'notifiche'=>$count,'errori'=>$failures];
    }finally{gf_b_rows($db,'SELECT RELEASE_LOCK(?) released','s',$lock);}
}
