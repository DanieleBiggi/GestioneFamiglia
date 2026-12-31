<?php
// The existing family calendar is bidirectional for new events; it is NOT the shift calendar.
const GF_FAMILY_GOOGLE_CALENDAR='29f6c24acdde6722ed7eb92a5eff3d15bdc1a46d210def3314c1b05c15ac024f@group.calendar.google.com';
function gf_fg_window(?DateTimeImmutable $now=null):array {
    $zone=new DateTimeZone('Europe/Rome');
    $first=($now??new DateTimeImmutable('now',$zone))->setTimezone($zone)->modify('first day of this month')->setTime(0,0);
    return [$first->format('Y-m-d'),$first->modify('+3 months')->modify('-1 day')->format('Y-m-d')];
}
function gf_fg_query(mysqli $db,string $sql,string $types='',array $args=[]):mysqli_stmt {
    $q=$db->prepare($sql);
    if($types!=='')$q->bind_param($types,...$args);
    $q->execute();return $q;
}
function gf_fg_log(mysqli $db,?int $id,string $action,string $outcome,string $message=''):void {
    try{gf_fg_query($db,'INSERT INTO turni_sync_google_log (id_evento,azione,esito,messaggio) VALUES (?,?,?,?)','isss',[$id,$action,$outcome,$message])->close();}
    catch(Throwable $e){error_log('Eventi Google: errore registro '.get_class($e));}
}
function gf_fg_time($value):?string {
    if(!$value||$value==='00:00'||$value==='00:00:00')return null;
    if(preg_match('/^\d{2}:\d{2}$/',$value))return $value.':00';
    return preg_match('/^\d{2}:\d{2}:\d{2}$/',$value)?$value:null;
}
function gf_fg_payload(array $row,int $family):array {
    $zone=new DateTimeZone('Europe/Rome');$date=$row['data_evento'];$endDate=$row['data_fine']?:$date;
    $start=gf_fg_time($row['ora_evento']);$end=gf_fg_time($row['ora_fine']);
    if($start&&($end||$endDate===$date)){
        $a=['dateTime'=>$date.'T'.$start,'timeZone'=>$zone->getName()];
        $b=['dateTime'=>$end?$endDate.'T'.$end:(new DateTimeImmutable($date.'T'.$start,$zone))->modify('+1 hour')->format('Y-m-d\TH:i:s'),'timeZone'=>$zone->getName()];
    }else{
        $a=['date'=>$date];$b=['date'=>(new DateTimeImmutable($endDate,$zone))->modify('+1 day')->format('Y-m-d')];
    }
    // Stable Google ID (base32hex-compatible) makes a retry after an interrupted export idempotent.
    return ['id'=>'gf'.hash('sha256','family-event:'.$family.':'.$row['id']),
        'summary'=>$row['titolo'],'start'=>$a,'end'=>$b,
        'extendedProperties'=>['private'=>['source'=>'gestione-famiglia','type'=>'evento','local_event_id'=>(string)$row['id'],'family_id'=>(string)$family]]];
}
function gf_fg_parse($event):array {
    $zone=new DateTimeZone('Europe/Rome');$a=$event->getStart();$b=$event->getEnd();
    if(!$a||!$b)throw new RuntimeException('Evento senza inizio/fine');
    if($a->getDateTime()){
        $start=(new DateTimeImmutable($a->getDateTime()))->setTimezone($zone);
        $date=$start->format('Y-m-d');$time=$start->format('H:i');
    }else{$date=$a->getDate();$time=null;}
    if($b->getDateTime()){
        $end=(new DateTimeImmutable($b->getDateTime()))->setTimezone($zone);
        $endDate=$end->format('Y-m-d');$endTime=$end->format('H:i:s');
    }else{$endDate=(new DateTimeImmutable($b->getDate(),$zone))->modify('-1 day')->format('Y-m-d');$endTime=null;}
    if(!$date||!$endDate)throw new RuntimeException('Date evento non valide');
    return ['id'=>(string)$event->getId(),'titolo'=>$event->getSummary(),'data_evento'=>$date,'ora_evento'=>$time,
        'data_fine'=>$endDate,'ora_fine'=>$endTime,'descrizione'=>$event->getDescription(),
        'creator_email'=>(string)($event->getCreator()?->getEmail()??'')];
}
function gf_fg_rules(mysqli $db):array {
    $rules=[];
    foreach($db->query('SELECT id,creator_email,description_keyword,id_tipo_evento FROM eventi_google_rules WHERE attiva=1 ORDER BY id')->fetch_all(MYSQLI_ASSOC) as $r){$r['invitati']=[];$rules[$r['id']]=$r;}
    if($rules)foreach($db->query('SELECT id_rule,id_invitato FROM eventi_google_rules_invitati')->fetch_all(MYSQLI_ASSOC) as $i)
        if(isset($rules[$i['id_rule']]))$rules[$i['id_rule']]['invitati'][]=(int)$i['id_invitato'];
    return $rules;
}
function gf_fg_match(array $row,array $rules):array {
    $type=null;$guests=[];
    foreach($rules as $r){
        if(!empty($r['creator_email'])&&strcasecmp($r['creator_email'],$row['creator_email'])!==0)continue;
        if(!empty($r['description_keyword'])&&stripos(trim(($row['titolo']??'').' '.($row['descrizione']??'')),$r['description_keyword'])===false)continue;
        if($type===null&&!empty($r['id_tipo_evento']))$type=(int)$r['id_tipo_evento'];
        $guests=array_merge($guests,$r['invitati']);
    }
    return [$type,array_unique($guests)];
}
function gf_fg_remote($service,string $from,string $to):array {
    $zone=new DateTimeZone('Europe/Rome');
    $params=['singleEvents'=>true,'showDeleted'=>false,'timeMin'=>(new DateTimeImmutable($from,$zone))->format(DATE_RFC3339),
        'timeMax'=>(new DateTimeImmutable($to,$zone))->modify('+1 day')->format(DATE_RFC3339),'timeZone'=>$zone->getName(),'maxResults'=>2500];
    $all=[];$tokens=[];
    do{
        $page=$service->events->listEvents(GF_FAMILY_GOOGLE_CALENDAR,$params);
        foreach($page->getItems() as $event){
            if($event->getStatus()==='cancelled')continue;
            $id=(string)$event->getId();
            if($id===''||isset($all[$id]))throw new RuntimeException('Identificativo evento Google assente o duplicato');
            $all[$id]=$event;
        }
        $token=$page->getNextPageToken();
        if($token){if(isset($tokens[$token]))throw new RuntimeException('Paginazione eventi Google non valida');$tokens[$token]=true;$params['pageToken']=$token;}
    }while($token);
    return $all;
}
// Shared by web and CLI. Global lock: the legacy calendar is a single shared source.
function gf_fg_sync(mysqli $db,int $family,string $from,string $to,$service=null,?callable $eventFactory=null):array {
    if($family<=0||$from>$to)throw new InvalidArgumentException('Famiglia o periodo non valido');
    $lock='gf_family_google_calendar';
    $q=gf_fg_query($db,'SELECT GET_LOCK(?,0) acquired','s',[$lock]);$acquired=(int)$q->get_result()->fetch_assoc()['acquired'];$q->close();
    if(!$acquired)throw new RuntimeException('Sincronizzazione eventi già in corso');
    try{
        if($service===null){
            require_once __DIR__.'/../vendor/autoload.php';
            $client=new Google_Client();$client->setApplicationName('Gestione Famiglia - eventi');
            $client->setScopes([Google_Service_Calendar::CALENDAR]);$client->setAuthConfig(__DIR__.'/../config/service-account.json');
            $service=new Google_Service_Calendar($client);
        }
        $factory=$eventFactory??fn($p)=>new Google_Service_Calendar_Event($p);
        $remote=gf_fg_remote($service,$from,$to); // complete read before any write
        $rules=gf_fg_rules($db);
        $q=gf_fg_query($db,'SELECT DISTINCT e.* FROM eventi e JOIN eventi_eventi2famiglie f ON f.id_evento=e.id WHERE f.id_famiglia=? AND e.data_evento BETWEEN ? AND ? AND (e.google_calendar_eventid IS NULL OR e.google_calendar_eventid=\'\')','iss',[$family,$from,$to]);
        $pending=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
        $summary=['export'=>0,'insert'=>0,'update'=>0,'errors'=>0];
        foreach($pending as $row){
            $id=null;
            try{
                $payload=gf_fg_payload($row,$family);$id=$payload['id'];
                // Recover a previously created event whose local link was not saved.
                if(isset($remote[$id]))$created=$remote[$id];
                else{
                    try{$created=$service->events->insert(GF_FAMILY_GOOGLE_CALENDAR,$factory($payload));}
                    catch(Throwable $e){if((int)$e->getCode()!==409)throw $e;$created=$service->events->get(GF_FAMILY_GOOGLE_CALENDAR,$id);}
                }
                $private=$created->getExtendedProperties()?->getPrivate()??[];
                if((string)$created->getId()!==$id||$created->getStatus()==='cancelled'||($private['local_event_id']??null)!==(string)$row['id']||($private['family_id']??null)!==(string)$family)
                    throw new RuntimeException('Identità evento esportato non verificabile');
                $q=gf_fg_query($db,"UPDATE eventi e JOIN eventi_eventi2famiglie f ON e.id=f.id_evento SET e.google_calendar_eventid=? WHERE e.id=? AND f.id_famiglia=? AND (e.google_calendar_eventid IS NULL OR e.google_calendar_eventid='')",'sii',[$id,(int)$row['id'],$family]);
                $updated=$q->affected_rows;$q->close();
                if($updated!==1)throw new RuntimeException('Collegamento evento locale cambiato durante esportazione');
                $remote[$id]=$created;$summary['export']++;gf_fg_log($db,(int)$row['id'],'evento_db_to_google','success');
            }catch(Throwable $e){if($id!==null)unset($remote[$id]);$summary['errors']++;gf_fg_log($db,(int)$row['id'],'evento_db_to_google','error',$e->getMessage());}
        }
        foreach($remote as $event){
            $eventId=null;$transaction=false;
            try{
                $row=gf_fg_parse($event);[$type,$guests]=gf_fg_match($row,$rules);
                $db->begin_transaction();$transaction=true;
                // Match across all dates, not only the requested month; never attach another family's event.
                $q=gf_fg_query($db,'SELECT e.*,EXISTS(SELECT 1 FROM eventi_eventi2famiglie f WHERE f.id_evento=e.id AND f.id_famiglia=?) owned FROM eventi e WHERE e.google_calendar_eventid=? FOR UPDATE','is',[$family,$row['id']]);
                $matches=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
                if(count($matches)>1||($matches&&!(int)$matches[0]['owned']))throw new RuntimeException('Evento Google già associato altrove o duplicato');
                $values=[$row['titolo'],$row['data_evento'],$row['ora_evento'],$row['data_fine'],$row['ora_fine'],$row['descrizione']];
                $changed=false;$inserted=false;
                if($matches){
                    $old=$matches[0];$eventId=(int)$old['id'];$type=$old['id_tipo_evento']!==null?(int)$old['id_tipo_evento']:$type;
                    foreach(['titolo','data_evento','ora_evento','data_fine','ora_fine','descrizione','creator_email'] as $k)if($old[$k]!==$row[$k])$changed=true;
                    if(($old['id_tipo_evento']===null?null:(int)$old['id_tipo_evento'])!==$type)$changed=true;
                    if($changed)gf_fg_query($db,'UPDATE eventi SET titolo=?,data_evento=?,ora_evento=?,data_fine=?,ora_fine=?,descrizione=?,id_tipo_evento=?,creator_email=? WHERE id=?','ssssssisi',[...$values,$type,$row['creator_email'],$eventId])->close();
                }else{
                    $private=$event->getExtendedProperties()?->getPrivate()??[];
                    if(($private['source']??null)==='gestione-famiglia'&&isset($private['local_event_id']))throw new RuntimeException('Evento esportato senza collegamento locale: riprovare il periodo originale');
                    $q=gf_fg_query($db,'INSERT INTO eventi (titolo,data_evento,ora_evento,data_fine,ora_fine,descrizione,id_tipo_evento,google_calendar_eventid,creator_email) VALUES (?,?,?,?,?,?,?,?,?)','ssssssiss',[...$values,$type,$row['id'],$row['creator_email']]);
                    $eventId=$q->insert_id;$q->close();
                    gf_fg_query($db,'INSERT INTO eventi_eventi2famiglie (id_evento,id_famiglia) VALUES (?,?)','ii',[$eventId,$family])->close();$inserted=true;
                }
                foreach($guests as $guest){
                    $q=gf_fg_query($db,'SELECT 1 FROM eventi_eventi2invitati WHERE id_evento=? AND id_invitato=?','ii',[$eventId,$guest]);$exists=$q->get_result()->num_rows>0;$q->close();
                    if(!$exists){gf_fg_query($db,'INSERT INTO eventi_eventi2invitati (id_evento,id_invitato) VALUES (?,?)','ii',[$eventId,$guest])->close();$changed=true;}
                }
                $db->commit();$transaction=false;
                if($inserted||$changed){$summary[$inserted?'insert':'update']++;gf_fg_log($db,$eventId,'evento_google_to_db','success');}
            }catch(Throwable $e){if($transaction)$db->rollback();$summary['errors']++;gf_fg_log($db,$eventId,'evento_google_to_db','error',$e->getMessage());}
        }
        return ['success'=>$summary['errors']===0,'summary'=>$summary,'message'=>$summary['errors']?'Sincronizzazione eventi completata con errori: verificare il registro.':'Sincronizzazione eventi completata'];
    }finally{gf_fg_query($db,'SELECT RELEASE_LOCK(?)','s',[$lock])->close();}
}
// A failure or pending preview in one job never prevents the other.
function gf_fg_run_jobs(callable $shifts,?callable $events):array {
    $results=[];
    foreach(['turni'=>$shifts,'eventi'=>$events] as $name=>$job){
        if(!$job)continue;
        try{$results[$name]=$job();}
        catch(Throwable $e){$results[$name]=['success'=>false,'message'=>$e->getMessage()];}
    }
    return $results;
}
