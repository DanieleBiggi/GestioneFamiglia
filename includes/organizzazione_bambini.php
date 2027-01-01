<?php
declare(strict_types=1);
require_once __DIR__.'/bambini_disponibilita.php';
require_once __DIR__.'/bambini_scuola.php';
// Modello locale: nessuna scrittura su turni, eventi o Google Calendar.
function gf_b_date($v): string {
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v)) throw new InvalidArgumentException('Data non valida');
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$v,new DateTimeZone('Europe/Rome'));
    if (!$d || $d->format('Y-m-d')!==$v || $v<'2000-01-01' || $v>'2100-12-31') throw new InvalidArgumentException('Data non valida');
    return $v;
}
function gf_b_days($from,$to): array {
    $from=gf_b_date($from); $to=gf_b_date($to);
    $d=new DateTimeImmutable($from,new DateTimeZone('Europe/Rome')); $end=new DateTimeImmutable($to,new DateTimeZone('Europe/Rome'));
    if ($to<$from || $d->diff($end)->days>365) throw new InvalidArgumentException('Intervallo massimo 366 giorni');
    $out=[]; while($d<=$end){$out[]=$d->format('Y-m-d');$d=$d->modify('+1 day');} return $out;
}
function gf_b_min($v): int {
    if ($v==='24:00') return 1440;
    if (!is_string($v)||!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/D',$v,$m)) throw new InvalidArgumentException('Orario HH:MM non valido');
    return (int)$m[1]*60+(int)$m[2];
}
function gf_b_range(array $p): array {
    $s=gf_b_min($p['inizio']??'00:00'); $e=gf_b_min($p['fine']??'24:00');
    if($s>=$e) throw new InvalidArgumentException('La fine deve seguire l inizio nella stessa giornata');
    return [$s,$e];
}
function gf_b_time(int $n): string {return sprintf('%02d:%02d',intdiv($n,60),$n%60);}
function gf_b_text($v,int $max,bool $required=false): string {
    if(!is_string($v)||mb_strlen(trim($v),'UTF-8')>$max||($required&&trim($v)==='')) throw new InvalidArgumentException('Testo non valido');
    return trim($v);
}
function gf_b_id($v): int {
    if(!is_int($v)||$v<1) throw new InvalidArgumentException('ID non valido'); return $v;
}
function gf_b_rows(mysqli $db,string $sql,string $types,...$args): array {
    $q=$db->prepare($sql); $q->bind_param($types,...$args); $q->execute(); $r=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();return $r;
}
function gf_b_exec(mysqli $db,string $sql,string $types,...$args): int {
    $q=$db->prepare($sql);$q->bind_param($types,...$args);$q->execute();$n=$q->affected_rows;$q->close();return $n;
}
function gf_b_catalog(mysqli $db,int $f): array {
    return ['bambini'=>gf_b_rows($db,'SELECT id,nome FROM bambini_profili WHERE id_famiglia=? ORDER BY id','i',$f),
        'responsabili'=>gf_b_rows($db,"SELECT DISTINCT u.id,COALESCE(NULLIF(u.soprannome,''),CONCAT(u.nome,' ',u.cognome)) AS nome FROM utenti u JOIN utenti2famiglie uf ON uf.id_utente=u.id WHERE uf.id_famiglia=? AND u.disponibile_per_soso=1 AND COALESCE(u.attivo,1)=1 ORDER BY u.id",'i',$f)];
}
function gf_b_state(mysqli $db,int $f,string $from,string $to): array {
    gf_b_days($from,$to);
    return gf_b_catalog($db,$f)+[
      'periodi'=>gf_b_rows($db,'SELECT id,id_bambino,titolo,dal,al,minuto_inizio,minuto_fine FROM bambini_periodi WHERE id_famiglia=? AND dal<=? AND al>=? ORDER BY id','iss',$f,$to,$from),
      'assegnazioni'=>gf_b_rows($db,'SELECT id,id_bambino,id_responsabile,giorno,minuto_inizio,minuto_fine,stato,note FROM bambini_assegnazioni WHERE id_famiglia=? AND giorno BETWEEN ? AND ? ORDER BY giorno,minuto_inizio,id','iss',$f,$from,$to)]+gf_b_availability_state($db,$f,$from,$to)+gf_bs_state($db,$f);
}
function gf_b_calendar(mysqli $db,int $f,string $from,string $to): array {
    gf_b_days($from,$to);
    return [
      'turni'=>gf_b_rows($db,"SELECT t.id,t.data,tp.descrizione,tp.colore_bg,tp.colore_testo,COALESCE(NULLIF(t.ora_inizio,'00:00:00'),tp.ora_inizio) ora_inizio,COALESCE(NULLIF(t.ora_fine,'00:00:00'),tp.ora_fine) ora_fine FROM turni_calendario t JOIN turni_tipi tp ON tp.id=t.id_tipo WHERE t.id_famiglia=? AND t.data BETWEEN ? AND ? ORDER BY t.data,t.id",'iss',$f,$from,$to),
      'eventi'=>gf_b_rows($db,'SELECT e.id,e.titolo,e.data_evento,e.ora_evento,e.data_fine,e.ora_fine FROM eventi e WHERE e.data_evento<=? AND COALESCE(e.data_fine,e.data_evento)>=? AND EXISTS (SELECT 1 FROM eventi_eventi2famiglie ff WHERE ff.id_evento=e.id AND ff.id_famiglia=?) ORDER BY e.data_evento,e.id','ssi',$to,$from,$f)];
}
function gf_b_coverage(array $state,string $from,string $to): array {
    return gf_b_resolved($state,$from,$to)['fasce_non_confermate'];
}
function gf_b_children(array $state,array $p): array {
    $known=array_map('intval',array_column($state['bambini'],'id'));
    $ids=$p['bambini']??$known;
    if(!is_array($ids)||!$ids||count($ids)>20) throw new InvalidArgumentException('Configurare/selezionare almeno un bambino');
    $ids=array_values(array_unique(array_map('gf_b_id',$ids)));
    foreach($ids as $id)if(!in_array($id,$known,true))throw new InvalidArgumentException('Bambino non appartenente alla famiglia');
    sort($ids);return $ids;
}
function gf_b_normalize(array $p,array $state): array {
    $action=$p['azione']??null; $ops=[];
    $school=gf_bs_normalize($p,$state);if($school!==null)return $school;
    $rules=gf_b_availability_normalize($p,$state);if($rules!==null)return $rules;
    if($action==='crea_bambino'){
        $name=gf_b_text($p['nome']??null,80,true);
        foreach($state['bambini'] as $b)if(isset($b['nome'])&&mb_strtolower($b['nome'],'UTF-8')===mb_strtolower($name,'UTF-8'))throw new InvalidArgumentException('Bambino già configurato');
        return [['tipo'=>'bambino','nome'=>$name]];
    }
    if(in_array($action,['elimina_assegnazioni','elimina_periodi'],true)){
        $key=$action==='elimina_periodi'?'periodi':'assegnazioni';$known=array_map('intval',array_column($state[$key],'id'));
        $ids=$p['ids']??null;if(!is_array($ids)||!$ids||count($ids)>1000)throw new InvalidArgumentException('ID obbligatori');
        foreach(array_unique(array_map('gf_b_id',$ids)) as $id){if(!in_array($id,$known,true))throw new InvalidArgumentException('ID non disponibile nell intervallo');$ops[]=['tipo'=>$key,'id'=>$id];}
        return $ops;
    }
    $children=gf_b_children($state,$p);[$s,$e]=gf_b_range($p);
    $days=gf_b_days($p['dal']??null,$p['al']??null);
    if($action==='crea_periodo'){
        $title=gf_b_text($p['titolo']??null,100,true);$skipped=0;
        foreach($children as $id){
            $duplicate=false;
            foreach($state['periodi'] as $old)if((int)$old['id_bambino']===$id&&$old['titolo']===$title&&$old['dal']===$days[0]&&$old['al']===end($days)&&(int)$old['minuto_inizio']===$s&&(int)$old['minuto_fine']===$e){$duplicate=true;break;}
            if($duplicate){$skipped++;continue;}
            $ops[]=['tipo'=>'periodo','id_bambino'=>$id,'titolo'=>$title,'dal'=>$days[0],'al'=>end($days),'minuto_inizio'=>$s,'minuto_fine'=>$e];
        }
        return ['operazioni'=>$ops,'conflitti'=>[],'gia_presenti'=>$skipped];
    }
    if($action!=='assegna')throw new InvalidArgumentException('Azione non valida');
    $who=gf_b_id($p['id_responsabile']??null);
    if(!in_array($who,array_map('intval',array_column($state['responsabili'],'id')),true))throw new InvalidArgumentException('Responsabile non disponibile nella famiglia');
    $status=$p['stato']??'confermato';if(!in_array($status,['confermato','da_confermare'],true))throw new InvalidArgumentException('Stato non valido');
    $notes=gf_b_text($p['note']??'',500);
    $excluded=$p['escludi']??[];if(!is_array($excluded)||count($excluded)>366)throw new InvalidArgumentException('Esclusioni non valide');
    foreach($excluded as $day)gf_b_date($day);
    $weekdays=$p['giorni_settimana']??[1,2,3,4,5,6,7];
    if(!is_array($weekdays)||!$weekdays)throw new InvalidArgumentException('Giorni settimana non validi');
    foreach($weekdays as $w)if(!is_int($w)||$w<1||$w>7)throw new InvalidArgumentException('Giorno settimana non valido');
    $removals=$p['sostituisci_ids']??[];if(!is_array($removals)||count($removals)>1000)throw new InvalidArgumentException('Sostituzioni non valide');
    $removals=array_values(array_unique(array_map('gf_b_id',$removals)));
    $existing=[];foreach($state['assegnazioni'] as $a)$existing[(int)$a['id']]=$a;
    foreach($removals as $id){if(!isset($existing[$id])||!in_array((int)$existing[$id]['id_bambino'],$children,true)||!in_array($existing[$id]['giorno'],$days,true))throw new InvalidArgumentException('Sostituzione non valida');$ops[]=['tipo'=>'assegnazioni','id'=>$id];unset($existing[$id]);}
    $map=[];foreach($existing as $a)$map[$a['giorno']][(int)$a['id_bambino']][]=$a;
    $conflicts=[];$skipped=0;
    foreach($days as $day){
        if(in_array($day,$excluded,true)||!in_array((int)(new DateTimeImmutable($day))->format('N'),$weekdays,true))continue;
        foreach($children as $child){
            $duplicate=false;
            foreach($map[$day][$child]??[] as $a){
                if((int)$a['minuto_inizio']===$s&&(int)$a['minuto_fine']===$e&&(int)$a['id_responsabile']===$who&&$a['stato']===$status&&$a['note']===$notes){$duplicate=true;break;}
                if((int)$a['minuto_inizio']<$e&&(int)$a['minuto_fine']>$s)$conflicts[]=$a;
            }
            if($duplicate){$skipped++;continue;}
            $ops[]=['tipo'=>'assegnazione','id_bambino'=>$child,'id_responsabile'=>$who,'giorno'=>$day,'minuto_inizio'=>$s,'minuto_fine'=>$e,'stato'=>$status,'note'=>$notes];
        }
    }
    if(count($ops)>2000)throw new InvalidArgumentException('Troppe operazioni');
    return ['operazioni'=>$ops,'conflitti'=>$conflicts,'gia_presenti'=>$skipped];
}
function gf_b_preview(mysqli $db,int $f,array $p): array {
    $from=gf_b_date($p['dal']??null);$to=gf_b_date($p['al']??null);
    $state=gf_b_state($db,$f,$from,$to);
    $normalized=gf_b_normalize($p,$state);
    $result=isset($normalized['operazioni'])?$normalized:['operazioni'=>$normalized,'conflitti'=>[],'gia_presenti'=>0];
    $hash=hash('sha256',json_encode([$f,$from,$to,$state,$result],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    $removed=[];foreach($result['operazioni'] as $op)if(in_array($op['tipo'],['assegnazioni','periodi','regole','eccezioni','orari_scuola'],true))foreach($state[$op['tipo']] as $r)if((int)$r['id']===$op['id'])$removed[]=$r;
    // Simulate availability/assignment effects without persisting anything.
    $after=$state;
    $mapping=['regola'=>'regole','eccezione'=>'eccezioni','assegnazione'=>'assegnazioni','periodo'=>'periodi','orario_scuola'=>'orari_scuola'];
    foreach($result['operazioni'] as $op){
        if(isset($mapping[$op['tipo']]))$after[$mapping[$op['tipo']]][]=$op+['id'=>null];
        elseif(in_array($op['tipo'],['assegnazioni','periodi','regole','eccezioni','orari_scuola'],true))$after[$op['tipo']]=array_values(array_filter($after[$op['tipo']],fn($r)=>(int)$r['id']!==$op['id']));
    }
    $resolved=gf_b_resolved($after,$from,$to);
    return $result+['expected_hash'=>$hash,'rimozioni'=>$removed,'salvabile'=>!$result['conflitti'],'avvisi_assegnazioni'=>$resolved['avvisi_assegnazioni'],'fasce_non_confermate_dopo'=>count($resolved['fasce_non_confermate'])];
}
function gf_b_apply(mysqli $db,int $f,array $p,?callable $claim=null): array {
    // Unico lock per famiglia per serializzare tutte le scritture web e REST, anche su intervalli sovrapposti.
    $key='gf_bambini_'.$f;
    if((int)(gf_b_rows($db,'SELECT GET_LOCK(?,5) acquired','s',$key)[0]['acquired']??0)!==1)throw new RuntimeException('Piano occupato, riprovare',409);
    try {
      $db->begin_transaction();
      $preview=gf_b_preview($db,$f,$p);
      if(!is_string($p['expected_hash']??null)||!hash_equals($preview['expected_hash'],$p['expected_hash']))throw new RuntimeException('Piano cambiato: rifare anteprima',409);
      if(!$preview['salvabile'])throw new RuntimeException('Sovrapposizioni: correggere prima di salvare',409);
      if($claim)$claim();
      foreach($preview['operazioni'] as $op){
        switch($op['tipo']){
        case 'orario_scuola': gf_b_exec($db,'INSERT INTO bambini_orari_scuola (id_famiglia,id_bambino,dal,al,giorni_mask,minuto_inizio,minuto_fine,custodia_inizio,custodia_fine) VALUES (?,?,?,?,?,?,?,?,?)','iissiiiii',$f,$op['id_bambino'],$op['dal'],$op['al'],$op['giorni_mask'],$op['minuto_inizio'],$op['minuto_fine'],$op['custodia_inizio'],$op['custodia_fine']);break;
        case 'orari_scuola': gf_b_exec($db,'DELETE FROM bambini_orari_scuola WHERE id_famiglia=? AND id=?','ii',$f,$op['id']);break;
        case 'bambino': gf_b_exec($db,'INSERT INTO bambini_profili (id_famiglia,nome) VALUES (?,?)','is',$f,$op['nome']);break;
        case 'periodo': gf_b_exec($db,'INSERT INTO bambini_periodi (id_famiglia,id_bambino,titolo,dal,al,minuto_inizio,minuto_fine) VALUES (?,?,?,?,?,?,?)','iisssii',$f,$op['id_bambino'],$op['titolo'],$op['dal'],$op['al'],$op['minuto_inizio'],$op['minuto_fine']);break;
        case 'assegnazione': gf_b_exec($db,'INSERT INTO bambini_assegnazioni (id_famiglia,id_bambino,id_responsabile,giorno,minuto_inizio,minuto_fine,stato,note) VALUES (?,?,?,?,?,?,?,?)','iiisiiss',$f,$op['id_bambino'],$op['id_responsabile'],$op['giorno'],$op['minuto_inizio'],$op['minuto_fine'],$op['stato'],$op['note']);break;
        case 'assegnazioni': gf_b_exec($db,'DELETE FROM bambini_assegnazioni WHERE id_famiglia=? AND id=?','ii',$f,$op['id']);break;
        case 'regola': gf_b_exec($db,'INSERT INTO bambini_regole (id_famiglia,id_responsabile,modalita,valida_dal,giorni_mask,minuto_inizio,minuto_fine,tipi_lavoro,tipi_riposo,margine_prima,margine_dopo) VALUES (?,?,?,?,?,?,?,?,?,?,?)','iissiiissii',$f,$op['id_responsabile'],$op['modalita'],$op['valida_dal'],$op['giorni_mask'],$op['minuto_inizio'],$op['minuto_fine'],$op['tipi_lavoro'],$op['tipi_riposo'],$op['margine_prima'],$op['margine_dopo']);break;
        case 'eccezione': gf_b_exec($db,'INSERT INTO bambini_eccezioni (id_famiglia,id_responsabile,dal,al,minuto_inizio,minuto_fine,disponibilita,note) VALUES (?,?,?,?,?,?,?,?)','iissiiss',$f,$op['id_responsabile'],$op['dal'],$op['al'],$op['minuto_inizio'],$op['minuto_fine'],$op['disponibilita'],$op['note']);break;
        case 'regole': gf_b_exec($db,'DELETE FROM bambini_regole WHERE id_famiglia=? AND id=?','ii',$f,$op['id']);break;
        case 'eccezioni': gf_b_exec($db,'DELETE FROM bambini_eccezioni WHERE id_famiglia=? AND id=?','ii',$f,$op['id']);break;
        case 'periodi': gf_b_exec($db,'DELETE FROM bambini_periodi WHERE id_famiglia=? AND id=?','ii',$f,$op['id']);break;
        }
      }
      $db->commit();return $preview;
    } catch(Throwable $e){$db->rollback();throw $e;}
    finally {gf_b_rows($db,'SELECT RELEASE_LOCK(?) released','s',$key);}
}
