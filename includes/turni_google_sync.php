<?php
require_once __DIR__.'/turni_google_config.php';
require_once __DIR__.'/turni_google_variazioni.php';

function gf_tg_window(?DateTimeImmutable $now=null): array {
    $zone=new DateTimeZone('Europe/Rome');
    $now=($now??new DateTimeImmutable('now',$zone))->setTimezone($zone);
    $from=$now->modify('first day of this month')->setTime(0,0);
    return [$from,$from->modify('+3 months')];
}
function gf_tg_key(array $row): string {
    return implode('|',[$row['data'],(int)$row['id_tipo'],($row['ora_inizio']==='00:00:00'?$row['default_start']??$row['ora_inizio']:$row['ora_inizio']),($row['ora_fine']==='00:00:00'?$row['default_end']??$row['ora_fine']:$row['ora_fine'])]);
}
// Compare immutable Google event IDs first; adopt an old local row only when unambiguous.
function gf_tg_plan(array $local,array $remote): array {
    $byId=[];$used=[];$remoteIds=[];$out=['insert'=>[],'update'=>[],'delete'=>[]];
    foreach($local as $l) {
        $id=(string)($l['google_calendar_eventid']??'');
        if($id!=='') {
            if(isset($byId[$id])) throw new RuntimeException('Identificativi Google duplicati nel database: verifica necessaria');
            $byId[$id]=$l;
        }
    }
    foreach($remote as $r) {
        $id=$r['google_calendar_eventid'];
        if(isset($remoteIds[$id])) throw new RuntimeException('Identificativi Google duplicati nella risposta');
        $remoteIds[$id]=true;
    }
    // Reserve all exact ID matches before fallback matching.
    foreach($remote as $r) {
        $id=$r['google_calendar_eventid'];
        if(isset($byId[$id])) $used[(int)$byId[$id]['id']]=true;
    }
    foreach($remote as $r) {
        $id=$r['google_calendar_eventid'];$match=$byId[$id]??null;
        if(!$match){
            $candidates=array_values(array_filter($local,function($l) use($used,$r){
                return !isset($used[(int)$l['id']]) && gf_tg_key($l)===gf_tg_key($r);
            }));
            if(count($candidates)>1) throw new RuntimeException('Associazione ambigua: più turni locali coincidono');
            $match=$candidates[0]??null;
            if($match)$used[(int)$match['id']]=true;
        }
        if(!$match){$out['insert'][]=$r;continue;}
        if(gf_tg_key($match)!==gf_tg_key($r)||($match['google_calendar_eventid']??'')!==$id)
            $out['update'][]=['before'=>$match,'after'=>$r];
    }
    foreach($local as $l)if(!isset($used[(int)$l['id']]))$out['delete'][]=$l;
    return $out;
}
function gf_tg_row($event,array $map,array $types,DateTimeImmutable $from,DateTimeImmutable $until): ?array {
    if($event->getStatus()==='cancelled')return null;
    $zone=$from->getTimezone();$start=$event->getStart();$end=$event->getEnd();
    if(!$start||!$end)throw new RuntimeException('Evento senza inizio/fine');
    $dt=$start->getDateTime();
    $day=$dt?(new DateTimeImmutable($dt))->setTimezone($zone)->format('Y-m-d'):$start->getDate();
    if(!$day)throw new RuntimeException('Data evento non valida');
    if($day<$from->format('Y-m-d')||$day>=$until->format('Y-m-d'))return null;
    $title=mb_strtolower(trim((string)$event->getSummary()),'UTF-8');
    $type=(int)($map[$title]??0);
    if(!$type||!isset($types[$type]))throw new GfTgUnknownType($title);
    if($dt){
        if(!$end->getDateTime())throw new RuntimeException('Evento con fine non valida');
        $s=(new DateTimeImmutable($dt))->setTimezone($zone);
        $e=(new DateTimeImmutable($end->getDateTime()))->setTimezone($zone);
        if($e<=$s||$e>=$s->modify('+1 day')||($s->format('H:i:s')===$e->format('H:i:s')))
            throw new RuntimeException('Durata turno non rappresentabile');
        $a=$s->format('H:i:s');$b=$e->format('H:i:s');
        // Legacy readers interpret midnight as a default-type time.
        if(($a==='00:00:00'&&$types[$type]['ora_inizio']!==$a)||($b==='00:00:00'&&$types[$type]['ora_fine']!==$b))
            throw new RuntimeException('Orario mezzanotte non rappresentabile dal tipo configurato');
    }else{
        if($end->getDate()!==(new DateTimeImmutable($day,$zone))->modify('+1 day')->format('Y-m-d'))
            throw new RuntimeException('Turno giornaliero multiplo non rappresentabile');
        // NULL in the type catalogue means no scheduled hours. The shift table uses zero as its sentinel.
        if(!in_array($types[$type]['ora_inizio'],[null,'00:00:00'],true)||!in_array($types[$type]['ora_fine'],[null,'00:00:00'],true))
            throw new RuntimeException('Evento senza orario: verificare tipo turno');
        $a='00:00:00';$b='00:00:00';
    }
    $id=(string)$event->getId();
    if($id===''||strlen($id)>255)throw new RuntimeException('ID Google non valido');
    return ['data'=>$day,'id_tipo'=>$type,'ora_inizio'=>$a,'ora_fine'=>$b,'google_calendar_eventid'=>$id];
}
function gf_tg_query(mysqli $db,string $sql,string $types='',array $args=[]): mysqli_stmt {
    $q=$db->prepare($sql);
    if($types!=='')$q->bind_param($types,...$args);
    $q->execute();return $q;
}
function gf_tg_require_schema(mysqli $db): void {
    $rows=$db->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('turni_calendario','turni_google_state','turni_google_archive')")->fetch_all(MYSQLI_ASSOC);
    if(count($rows)!==3)throw new RuntimeException('Migrazione SQL turni Google necessaria');
    foreach($rows as $r)if(strtolower($r['ENGINE'])!=='innodb')throw new RuntimeException('Tabelle turni non transazionali');
}
function gf_tg_read_google(array $config,array $types,DateTimeImmutable $from,DateTimeImmutable $until): array {
    require_once __DIR__.'/../vendor/autoload.php';
    $client=new Google_Client();
    $client->setApplicationName('Gestione Famiglia - turni lettura');
    $client->setScopes([Google_Service_Calendar::CALENDAR_READONLY]);
    $client->setAuthConfig($config['credentials']??__DIR__.'/../config/service-account.json');
    $service=new Google_Service_Calendar($client);
    $calendar=trim((string)($config['calendar_id']??''));
    if($calendar===''||$calendar==='primary')throw new RuntimeException('Configurare il calendario dedicato');
    $map=[];
    foreach(($config['types']??[]) as $name=>$type)$map[mb_strtolower(trim($name),'UTF-8')]=(int)$type;
    if(!$map)throw new RuntimeException('Configurare mappatura dei tipi turno');
    $params=['singleEvents'=>true,'showDeleted'=>false,'timeMin'=>$from->format(DATE_RFC3339),'timeMax'=>$until->format(DATE_RFC3339),'timeZone'=>'Europe/Rome','maxResults'=>2500];
    $out=[];$tokens=[];
    do {
        $page=$service->events->listEvents($calendar,$params);
        foreach($page->getItems() as $event){$r=gf_tg_row($event,$map,$types,$from,$until);if($r)$out[]=$r;}
        $token=$page->getNextPageToken();
        if($token){if(isset($tokens[$token]))throw new RuntimeException('Paginazione Google non valida');$tokens[$token]=true;$params['pageToken']=$token;}
    }while($token);
    usort($out,fn($a,$b)=>strcmp($a['google_calendar_eventid'],$b['google_calendar_eventid']));
    return $out;
}
function gf_tg_run(mysqli $db,int $family,string $mode='auto',?string $hash=null,?callable $reader=null,?callable $notify=null): array {
    if(!gf_turni_google_enabled($family))throw new RuntimeException('Modalità Google non attiva per la famiglia');
    $config=gf_turni_google_config();
    $lock='gf_turni_google_'.$family;
    $q=gf_tg_query($db,'SELECT GET_LOCK(?, 0) AS acquired','s',[$lock]);
    $acquired=(int)$q->get_result()->fetch_assoc()['acquired'];$q->close();
    if(!$acquired)throw new RuntimeException('Sincronizzazione già in corso');
    $transaction=false;
    try {
        gf_tg_require_schema($db);
        [$from,$until]=gf_tg_window();$first=$from->format('Y-m-d');$last=$until->format('Y-m-d');
        $types=[];foreach($db->query('SELECT id,descrizione,ora_inizio,ora_fine FROM turni_tipi WHERE attivo=1')->fetch_all(MYSQLI_ASSOC) as $t)$types[(int)$t['id']]=$t;
        $remote=($reader??'gf_tg_read_google')($config,$types,$from,$until); // Complete successful download BEFORE any local mutation.
        $db->begin_transaction();$transaction=true;
        $q=gf_tg_query($db,'SELECT * FROM turni_google_state WHERE id_famiglia=? FOR UPDATE','i',[$family]);
        $state=$q->get_result()->fetch_assoc();$q->close();
        $q=gf_tg_query($db,'SELECT t.*, tp.ora_inizio AS default_start,tp.ora_fine AS default_end FROM turni_calendario t JOIN turni_tipi tp ON tp.id=t.id_tipo WHERE t.id_famiglia=? AND t.data>=? AND t.data<? ORDER BY t.id FOR UPDATE','iss',[$family,$first,$last]);
        $local=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
        // Match a moved event with its existing row outside the window only if it is not historical.
        // Fail closed on cross-window ID conflicts instead of duplicating/reassigning historical data.
        $q=gf_tg_query($db,"SELECT id,google_calendar_eventid FROM turni_calendario WHERE id_famiglia=? AND (data<? OR data>=?) AND google_calendar_eventid IS NOT NULL AND google_calendar_eventid<>''",'iss',[$family,$first,$last]);
        $outside=array_fill_keys(array_column($q->get_result()->fetch_all(MYSQLI_ASSOC),'google_calendar_eventid'),true);$q->close();
        foreach($remote as $r)if(isset($outside[$r['google_calendar_eventid']]))throw new RuntimeException('Turno Google spostato fuori periodo storico: verifica necessaria');
        $plan=gf_tg_plan($local,$remote);
        $fingerprint=hash('sha256',json_encode([$family,$first,$last,$config['calendar_id']??'',$plan],JSON_THROW_ON_ERROR));
        $summary=['insert'=>count($plan['insert']),'update'=>count($plan['update']),'delete'=>count($plan['delete'])];
        $sourceHash=hash('sha256',json_encode([$config['calendar_id']??'', $config['types']??[]],JSON_THROW_ON_ERROR));
        $needsReview=!$state||$state['source_hash']!==$sourceHash;
        foreach($plan['delete'] as $l)if(empty($l['google_calendar_eventid']))$needsReview=true;
        // An unexpectedly empty source must never erase the local calendar unattended.
        if(!$remote&&$local)$needsReview=true;
        if(count($plan['delete'])>=5 && count($plan['delete'])*2>=count($local))$needsReview=true;
        if($mode==='preview'||($mode==='auto'&&$needsReview)){
            $db->rollback();$transaction=false;
            if($needsReview)gf_tga_record($db,$family,'Conferma anteprima necessaria nella pagina Turni.',$notify);
            return ['success'=>true,'status'=>gf_turni_google_status($db,$family),'preview'=>true,'requires_confirmation'=>$needsReview,'hash'=>$fingerprint,'summary'=>$summary,'plan'=>$mode==='preview'?$plan:null,'from'=>$first,'to'=>$until->modify('-1 day')->format('Y-m-d')];
        }
        if($mode==='confirm'&&(!is_string($hash)||!hash_equals($fingerprint,$hash)))throw new RuntimeException('Anteprima cambiata: ripetere la verifica');
        if(!in_array($mode,['confirm','auto'],true))throw new RuntimeException('Modalità non valida');
        foreach($plan['insert'] as $r){
            gf_tg_query($db,'INSERT INTO turni_calendario (id_famiglia,data,id_tipo,ora_inizio,ora_fine,google_calendar_eventid,data_ultima_sincronizzazione) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())','isisss',[$family,$r['data'],$r['id_tipo'],$r['ora_inizio'],$r['ora_fine'],$r['google_calendar_eventid']])->close();
        }
        foreach($plan['update'] as $u){$r=$u['after'];
            gf_tg_query($db,'UPDATE turni_calendario SET data=?,id_tipo=?,ora_inizio=?,ora_fine=?,google_calendar_eventid=?,data_ultima_sincronizzazione=UTC_TIMESTAMP() WHERE id=? AND id_famiglia=?','sisssii',[$r['data'],$r['id_tipo'],$r['ora_inizio'],$r['ora_fine'],$r['google_calendar_eventid'],$u['before']['id'],$family])->close();
        }
        foreach($plan['delete'] as $l){
            gf_tg_query($db,'INSERT INTO turni_google_archive (id_famiglia,id_turno,archived_at,payload) VALUES (?,?,UTC_TIMESTAMP(),?)','iis',[$family,$l['id'],json_encode($l,JSON_THROW_ON_ERROR)])->close();
            gf_tg_query($db,'DELETE FROM turni_calendario WHERE id=? AND id_famiglia=?','ii',[$l['id'],$family])->close();
        }
        $end=$until->modify('-1 day')->format('Y-m-d');
        // Compare only previously synced days of already published monthly rosters.
        // Courses alone do not establish a monthly baseline.
        if($state&&$state['source_hash']===$sourceHash){
            $changes=gf_tgv_diff($local,$remote,max($first,$state['period_from']),min($end,$state['period_to']),gf_tgp_ordinary_ids($types));
            gf_tgv_record($db,$family,$changes);
        }
        gf_tg_query($db,'INSERT INTO turni_google_state (id_famiglia,last_success_at,period_from,period_to,source_hash) VALUES (?,UTC_TIMESTAMP(),?,?,?) ON DUPLICATE KEY UPDATE last_success_at=VALUES(last_success_at),period_from=VALUES(period_from),period_to=VALUES(period_to),source_hash=VALUES(source_hash)','isss',[$family,$first,$end,$sourceHash])->close();
        $db->commit();$transaction=false;
        gf_tga_clear($db,$family);
        return ['success'=>true,'summary'=>$summary,'status'=>gf_turni_google_status($db,$family)];
    }catch(Throwable $e){
        if($transaction){$db->rollback();$transaction=false;}
        if($e->getMessage()!=='Anteprima cambiata: ripetere la verifica'&&$e->getMessage()!=='Modalità non valida')
            gf_tga_record($db,$family,gf_tga_reason($e),$notify);
        throw $e;
    }finally{
        if($transaction)$db->rollback();
        gf_tg_query($db,'SELECT RELEASE_LOCK(?)','s',[$lock])->close();
    }
}
