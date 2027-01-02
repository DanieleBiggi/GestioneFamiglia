<?php
declare(strict_types=1);
require_once __DIR__.'/turni_google_pianificazione.php';
// Regole esplicite: non scrivono turni né assegnazioni.
function gf_b_intervals(array $ranges):array {
    usort($ranges,fn($a,$b)=>$a[0]<=>$b[0]);$out=[];
    foreach($ranges as [$s,$e]){if($s>=$e)continue;$i=count($out)-1;if($i>=0&&$s<=$out[$i][1])$out[$i][1]=max($e,$out[$i][1]);else $out[]=[$s,$e];}return $out;
}
function gf_b_subtract(array $ranges,array $blocks):array {
    $out=[];$blocks=gf_b_intervals($blocks);
    foreach(gf_b_intervals($ranges) as [$s,$e]){$cursor=$s;foreach($blocks as [$l,$r]){if($r<=$cursor||$l>=$e)continue;if($l>$cursor)$out[]=[$cursor,min($l,$e)];$cursor=max($cursor,$r);if($cursor>=$e)break;}if($cursor<$e)$out[]=[$cursor,$e];}return $out;
}
function gf_b_intersect(array $a,array $b):array {
    $out=[];foreach($a as [$s,$e])foreach($b as [$l,$r])if(max($s,$l)<min($e,$r))$out[]=[max($s,$l),min($e,$r)];return gf_b_intervals($out);
}
function gf_b_shift_time($v):?int {
    if($v==='24:00'||$v==='24:00:00')return 1440;
    if(!is_string($v)||!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])(?::[0-5][0-9])?$/D',$v))return null;
    return gf_b_min(substr($v,0,5));
}
function gf_b_csv_ids($v):array {return $v===''?[]:array_map('intval',explode(',',(string)$v));}
function gf_b_date_add(string $d,int $offset):string {return (new DateTimeImmutable($d,new DateTimeZone('Europe/Rome')))->modify(sprintf('%+d days',$offset))->format('Y-m-d');}
// A view can be a single day; use whole months to identify published rosters.
function gf_b_imported_months(mysqli $db,int $family,string $from,string $to,array $types):array {
    $monthFrom=substr($from,0,7).'-01';
    $monthTo=(new DateTimeImmutable($to))->modify('last day of this month')->format('Y-m-d');
    $ordinary=gf_tgp_ordinary_ids($types);
    if(!$ordinary)return [];
    $rows=gf_b_rows($db,"SELECT t.data,t.id_tipo,t.ora_inizio,t.ora_fine,tp.ora_inizio AS default_start,tp.ora_fine AS default_end FROM turni_calendario t JOIN turni_tipi tp ON tp.id=t.id_tipo WHERE t.id_famiglia=? AND t.data BETWEEN ? AND ?",'iss',$family,$monthFrom,$monthTo);
    return gf_tgp_planned_months($rows,$ordinary);
}
function gf_b_availability_state(mysqli $db,int $f,string $from,string $to):array {
    // Rollout tollerante: prima della migrazione il piano storico rimane visibile.
    $tables=$db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('bambini_regole','bambini_eccezioni')")->fetch_all(MYSQLI_ASSOC);
    if(count($tables)!==2)return ['disponibilita_configurabile'=>false,'regole'=>[],'eccezioni'=>[],'tipi_turno'=>[],'turni_disponibilita'=>[]];
    $rules=gf_b_rows($db,'SELECT id,id_responsabile,modalita,valida_dal,giorni_mask,minuto_inizio,minuto_fine,tipi_lavoro,tipi_riposo,margine_prima,margine_dopo FROM bambini_regole WHERE id_famiglia=? ORDER BY id','i',$f);
    $types=$db->query('SELECT id,descrizione FROM turni_tipi WHERE attivo=1 ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $shifts=gf_b_rows($db,"SELECT t.id,t.data,t.id_tipo,COALESCE(NULLIF(t.ora_inizio,'00:00:00'),tp.ora_inizio) ora_inizio,COALESCE(NULLIF(t.ora_fine,'00:00:00'),tp.ora_fine) ora_fine FROM turni_calendario t JOIN turni_tipi tp ON tp.id=t.id_tipo WHERE t.id_famiglia=? AND t.data BETWEEN ? AND ? ORDER BY t.data,t.id",'iss',$f,gf_b_date_add($from,-1),gf_b_date_add($to,1));
    require_once __DIR__.'/turni_google_config.php';
    $google=gf_turni_google_enabled($f)?gf_turni_google_status($db,$f):null;
    if($google)$google=array_intersect_key($google,array_flip(['stale','from','to']));
    $months=$google?gf_b_imported_months($db,$f,$from,$to,$types):[];
    return ['mesi_turni_importati'=>$months,'turni_google_status'=>$google,'disponibilita_configurabile'=>true,'regole'=>$rules,'eccezioni'=>gf_b_rows($db,'SELECT id,id_responsabile,dal,al,minuto_inizio,minuto_fine,disponibilita,note FROM bambini_eccezioni WHERE id_famiglia=? AND dal<=? AND al>=? ORDER BY id','iss',$f,$to,$from),'tipi_turno'=>$types,'turni_disponibilita'=>$shifts];
}
function gf_b_shift_day(array $r,array $shifts,string $day,bool $emptyIsRest=false):array {
    $work=gf_b_csv_ids($r['tipi_lavoro']);$rest=gf_b_csv_ids($r['tipi_riposo']);$known=$emptyIsRest;$unknown=false;$busy=[];
    $dates=[gf_b_date_add($day,-1)=>-1440,$day=>0,gf_b_date_add($day,1)=>1440];
    foreach($shifts as $t){
        $d=$t['data'];if(!isset($dates[$d]))continue;
        $type=(int)$t['id_tipo'];
        if(in_array($type,$rest,true)){if($d===$day)$known=true;continue;}
        if(!in_array($type,$work,true)){if($d===$day)$unknown=true;continue;}
        $s=gf_b_shift_time($t['ora_inizio']??null);$e=gf_b_shift_time($t['ora_fine']??null);
        if($s===null||$e===null||$s===1440||$s===$e){if($d===$day)$unknown=true;continue;}
        if($d===$day)$known=true;
        if($e<$s)$e+=1440;
        $l=max(0,$s+$dates[$d]-(int)$r['margine_prima']);$h=min(1440,$e+$dates[$d]+(int)$r['margine_dopo']);
        if($l<$h)$busy[]=[$l,$h];
    }
    return ['noto'=>$known&&!$unknown,'occupato'=>gf_b_intervals($busy)];
}
function gf_b_availability_day(array $state,string $day):array {
    $active=array_map('intval',array_column($state['responsabili'],'id'));$available=[];$blocked=[];$unknown=[];$shiftInfo=[];
    $weekday=(int)(new DateTimeImmutable($day))->format('N');
    foreach($state['regole']??[] as $r)if($r['modalita']==='fuori_turno'&&$r['valida_dal']<=$day&&in_array((int)$r['id_responsabile'],$active,true)){
        $id=(int)$r['id_responsabile'];$gs=$state['turni_google_status']??null;
        $fresh=$gs&&!$gs['stale']&&$day>=($gs['from']??'9999-12-31')&&$day<=($gs['to']??'0000-01-01');
        $emptyIsRest=$fresh&&in_array(substr($day,0,7),$state['mesi_turni_importati']??[],true);
        $info=gf_b_shift_day($r,$state['turni_disponibilita']??[],$day,$emptyIsRest);
        if($gs&&!$fresh)$info['noto']=false;
        $shiftInfo[$id]=$info;$blocked[$id]=$info['occupato'];
    }
    foreach($state['regole']??[] as $r){
        $id=(int)$r['id_responsabile'];if(!in_array($id,$active,true)||$day<$r['valida_dal']||!((int)$r['giorni_mask'] & (1<<($weekday-1))))continue;
        $range=[(int)$r['minuto_inizio'],(int)$r['minuto_fine']];
        if($r['modalita']==='fuori_turno'&&!($shiftInfo[$id]['noto']??false)){$unknown[$id][]=$range;continue;}
        $available[$id][]=$range;
    }
    foreach($state['eccezioni']??[] as $x){
        $id=(int)$x['id_responsabile'];if(!in_array($id,$active,true)||$day<$x['dal']||$day>$x['al'])continue;
        $range=[(int)$x['minuto_inizio'],(int)$x['minuto_fine']];
        if($x['disponibilita']==='disponibile')$available[$id][]=$range;else $blocked[$id][]=$range;
    }
    foreach($available as $id=>$a)$available[$id]=gf_b_subtract($a,$blocked[$id]??[]);
    foreach($unknown as $id=>$a)$unknown[$id]=gf_b_subtract($a,array_merge($blocked[$id]??[],$available[$id]??[]));
    ksort($available);return ['disponibili'=>$available,'indisponibili'=>$blocked,'non_verificati'=>$unknown];
}
function gf_b_resolved(array $state,string $from,string $to):array {
    $auto=[];$gaps=[];$warnings=[];$requiredOutput=[];$schoolOutput=[];$active=array_map('intval',array_column($state['responsabili'],'id'));$byDay=[];
    foreach($state['assegnazioni'] as $a)$byDay[$a['giorno']][(int)$a['id_bambino']][]=$a;
    foreach(gf_b_days($from,$to) as $day){
        $avail=gf_b_availability_day($state,$day);$required=[];
        foreach($state['periodi'] as $p)if($p['dal']<=$day&&$p['al']>=$day)$required[(int)$p['id_bambino']][]=[(int)$p['minuto_inizio'],(int)$p['minuto_fine']];
        $school=gf_bs_day($state,$day,$required);
        foreach($school['custodia'] as $child=>$ranges)foreach($ranges as $range)$required[$child][]=$range;
        foreach($school['scuola'] as $child=>$ranges)foreach($ranges as [$s,$e])
            $schoolOutput[]=['giorno'=>$day,'id_bambino'=>$child,'minuto_inizio'=>$s,'minuto_fine'=>$e];
        // Weekend coverage is opt-in via an active ordinary availability rule.
        // On school days without a configured period, an explicit absence only
        // produces potential gaps: school attendance/times are not known.
        $weekday=(int)(new DateTimeImmutable($day))->format('N');
        $weekend=$weekday>=6;
        $enabled=false;
        foreach($state['regole']??[] as $r)if($r['valida_dal']<=$day&&in_array((int)$r['id_responsabile'],$active,true)){$enabled=true;break;}
        $potential=[];
        foreach($state['eccezioni']??[] as $x)if($x['disponibilita']==='indisponibile'&&$x['dal']<=$day&&$x['al']>=$day&&in_array((int)$x['id_responsabile'],$active,true))
            $potential[]=[(int)$x['minuto_inizio'],(int)$x['minuto_fine']];
        foreach($state['bambini'] as $b){
            $child=(int)$b['id'];
            if($weekend&&($enabled||$potential))$required[$child][]=[0,1440];
        }
        $definite=$required;
        if(!$weekend&&$potential)foreach($state['bambini'] as $b){
            $child=(int)$b['id'];
            // Configured explicit periods define the supervision window for that child.
            if(empty($definite[$child])&&!isset($school['scuola'][$child]))$required[$child]=$potential;
        }
        foreach($definite as $child=>$ranges)foreach(gf_b_intervals($ranges) as [$s,$e])
            $requiredOutput[]=['giorno'=>$day,'id_bambino'=>$child,'minuto_inizio'=>$s,'minuto_fine'=>$e];
        // Check manual commitments even outside school closures. Never delete or overwrite them.
        foreach($byDay[$day]??[] as $child=>$rows)foreach($rows as $a){
            $person=(int)$a['id_responsabile'];$range=[[(int)$a['minuto_inizio'],(int)$a['minuto_fine']]];
            if(!in_array($person,$active,true)||gf_b_intersect($range,$avail['indisponibili'][$person]??[]))$warnings[]=['giorno'=>$day,'id_bambino'=>$child,'id_responsabile'=>$person,'id_assegnazione'=>$a['id']??null,'inizio'=>gf_b_time($range[0][0]),'fine'=>gf_b_time($range[0][1]),'motivo'=>'Responsabile indisponibile o in turno: verificare accordo'];
        }
        foreach($required as $child=>$ranges){
            $requiredRanges=gf_b_intervals($ranges);$manual=[];$confirmed=[];
            foreach($byDay[$day][$child]??[] as $a){
                $person=(int)$a['id_responsabile'];$range=[(int)$a['minuto_inizio'],(int)$a['minuto_fine']];$manual[]=$range;
                if($a['stato']==='confermato'&&in_array($person,$active,true))$confirmed=array_merge($confirmed,gf_b_subtract([$range],$avail['indisponibili'][$person]??[]));
            }
            // Automatic coverage never supersedes a manual assignment, even one pending/conflicting.
            $remaining=gf_b_subtract($requiredRanges,$manual);$covered=$confirmed;
            foreach($avail['disponibili'] as $person=>$ranges){
                $selected=gf_b_intersect($remaining,$ranges);
                foreach(gf_b_intersect($selected,$definite[$child]??[]) as [$s,$e])$auto[]=['giorno'=>$day,'id_bambino'=>$child,'id_responsabile'=>(int)$person,'minuto_inizio'=>$s,'minuto_fine'=>$e,'stato'=>'automatico'];
                $covered=array_merge($covered,$selected);$remaining=gf_b_subtract($remaining,$selected);
            }
            $unknown=[];foreach($avail['non_verificati'] as $v)$unknown=array_merge($unknown,$v);
            foreach(gf_b_subtract($requiredRanges,$covered) as [$s,$e]){
                if(empty($definite[$child])){
                    $gaps[]=['giorno'=>$day,'id_bambino'=>$child,'inizio'=>gf_b_time($s),'fine'=>gf_b_time($e),'motivo'=>'orari_scuola_non_configurati'];
                    continue;
                }
                $unverified=gf_b_intersect([[$s,$e]],$unknown);
                $segments=[];foreach($unverified as [$l,$r])$segments[]=[$l,$r,'disponibilita_non_verificata'];
                foreach(gf_b_subtract([[$s,$e]],$unverified) as [$l,$r])$segments[]=[$l,$r,'da_organizzare'];
                usort($segments,fn($a,$b)=>$a[0]<=>$b[0]);foreach($segments as [$l,$r,$reason])$gaps[]=['giorno'=>$day,'id_bambino'=>$child,'inizio'=>gf_b_time($l),'fine'=>gf_b_time($r),'motivo'=>$reason];
            }
        }
    }
    usort($gaps,fn($a,$b)=>[$a['giorno'],$a['inizio'],$a['id_bambino']]<=>[$b['giorno'],$b['inizio'],$b['id_bambino']]);
    return ['coperture_automatiche'=>$auto,'fasce_non_confermate'=>$gaps,'avvisi_assegnazioni'=>$warnings,'fasce_richieste'=>$requiredOutput,'fasce_scuola'=>$schoolOutput];
}
// Presentation only: keep the original coverage and assignment records intact.
function gf_b_group_alerts(array $rows,array $fields):array {
    $groups=[];
    foreach($rows as $row){
        $key=json_encode(array_map(fn($field)=>$row[$field]??null,$fields));
        if(!isset($groups[$key])){
            $groups[$key]=$row;
            $groups[$key]['id_bambini']=[];
        }
        $child=(int)$row['id_bambino'];
        if(!in_array($child,$groups[$key]['id_bambini'],true))$groups[$key]['id_bambini'][]=$child;
    }
    return array_values($groups);
}

// Advisory only: identify commitments on time freed by an unread shift change.
// Rebuild the previous shift baseline, retaining explicit absences and neighbouring
// overnight shifts. Do not write, replace, or mark an agreement as uncovered.
function gf_b_shift_reviews(array $state,array $resolved,array $changes):array {
    if(empty($state['turni_google_status'])||!empty($state['turni_google_status']['stale']))return [];
    $oldByDay=[];
    foreach($changes as $c)if(empty($c['letto_il'])){
        $d=$c['giorno'];
        if(!isset($oldByDay[$d])||(int)$c['id']<(int)$oldByDay[$d]['id'])$oldByDay[$d]=$c;
    }
    if(!$oldByDay)return [];
    $before=$state;
    $before['turni_disponibilita']=array_values(array_filter($state['turni_disponibilita']??[],fn($t)=>!isset($oldByDay[$t['data']])));
    foreach($oldByDay as $d=>$c)foreach($c['prima'] as $t)$before['turni_disponibilita'][]=array_merge($t,['data'=>$d]);
    $required=[];
    foreach($resolved['fasce_richieste'] as $r)$required[$r['giorno']][(int)$r['id_bambino']][]=[(int)$r['minuto_inizio'],(int)$r['minuto_fine']];
    $reviews=[];
    foreach($required as $day=>$children){
        if($day<($state['turni_google_status']['from']??'9999-12-31')||$day>($state['turni_google_status']['to']??'0000-01-01'))continue;
        if(!isset($oldByDay[$day])&&!isset($oldByDay[gf_b_date_add($day,-1)])&&!isset($oldByDay[gf_b_date_add($day,1)]))continue;
        $now=gf_b_availability_day($state,$day);
        $freed=[];$shiftAdults=[];
        foreach($state['regole']??[] as $r)if($r['modalita']==='fuori_turno'&&$r['valida_dal']<=$day){
            $id=(int)$r['id_responsabile'];$shiftAdults[$id]=true;
            $old=gf_b_shift_day($r,$before['turni_disponibilita'],$day);
            $freed=array_merge($freed,gf_b_intersect($old['occupato'],$now['disponibili'][$id]??[]));
        }
        if(!$freed)continue;
        foreach($children as $child=>$ranges){
            $candidates=[];
            foreach($state['assegnazioni'] as $a)if($a['giorno']===$day&&(int)$a['id_bambino']===$child&&!isset($shiftAdults[(int)$a['id_responsabile']]))
                $candidates[(int)$a['id_responsabile']][]=[(int)$a['minuto_inizio'],(int)$a['minuto_fine']];
            foreach($state['eccezioni']??[] as $x)if($x['disponibilita']==='disponibile'&&$x['dal']<=$day&&$x['al']>=$day&&!isset($shiftAdults[(int)$x['id_responsabile']])){
                $id=(int)$x['id_responsabile'];
                foreach(gf_b_intersect([[(int)$x['minuto_inizio'],(int)$x['minuto_fine']]],$now['disponibili'][$id]??[]) as $range)$candidates[$id][]=$range;
            }
            foreach($candidates as $person=>$slots)foreach(gf_b_intersect(gf_b_intersect($slots,$ranges),$freed) as [$s,$e])
                $reviews[]=['giorno'=>$day,'id_bambino'=>$child,'id_responsabile'=>$person,'inizio'=>gf_b_time($s),'fine'=>gf_b_time($e),'motivo'=>'copertura_da_rivedere'];
        }
    }
    return gf_b_group_alerts($reviews,['giorno','id_responsabile','inizio','fine','motivo']);
}

function gf_b_display_alerts(array $state,array $resolved,string $from,string $to):array {
    $gaps=$resolved['fasce_non_confermate'];$freshByDay=[];
    $stale=!empty($state['turni_google_status']['stale']);
    if($stale&&array_filter($gaps,fn($gap)=>$gap['motivo']==='disponibilita_non_verificata')){
        // Only classify the cause: never use this hypothetical result as actual
        // coverage. Missing shifts and dates outside the synced range still fail.
        $hypothetical=$state;
        $hypothetical['turni_google_status']['stale']=false;
        foreach(gf_b_resolved($hypothetical,$from,$to)['fasce_non_confermate'] as $gap)
            $freshByDay[$gap['giorno']][$gap['id_bambino']][]=$gap;
    }
    foreach($gaps as &$gap){
        $gap['solo_sync']=$stale&&$gap['motivo']==='disponibilita_non_verificata';
        if($gap['solo_sync'])foreach($freshByDay[$gap['giorno']][$gap['id_bambino']]??[] as $other){
            if($gap['inizio']<$other['fine']&&$other['inizio']<$gap['fine']){
                $gap['solo_sync']=false;break;
            }
        }
    }
    unset($gap);
    return [
        'fasce'=>gf_b_group_alerts($gaps,['giorno','inizio','fine','motivo','solo_sync']),
        'assegnazioni'=>gf_b_group_alerts($resolved['avvisi_assegnazioni'],['giorno','inizio','fine','motivo','id_responsabile']),
    ];
}

function gf_b_rule_ids($input,array $known):string {
    if(!is_array($input)||count($input)>100)throw new InvalidArgumentException('Tipi turno non validi');
    $ids=array_values(array_unique(array_map('gf_b_id',$input)));sort($ids);
    foreach($ids as $id)if(!in_array($id,$known,true))throw new InvalidArgumentException('Tipo turno sconosciuto o inattivo');
    return implode(',',$ids);
}
function gf_b_availability_normalize(array $p,array $state):?array {
    $action=$p['azione']??null;
    if(!in_array($action,['crea_regola','crea_eccezione','elimina_regola','elimina_eccezione'],true))return null;
    if(empty($state['disponibilita_configurabile']))throw new InvalidArgumentException('Applicare prima la migrazione disponibilità');
    if($action==='elimina_regola'||$action==='elimina_eccezione'){
        $kind=$action==='elimina_regola'?'regole':'eccezioni';$id=gf_b_id($p['id']??null);
        if(!in_array($id,array_map('intval',array_column($state[$kind],'id')),true))throw new InvalidArgumentException('ID non disponibile nella famiglia/periodo');
        return [['tipo'=>$kind,'id'=>$id]];
    }
    $id=gf_b_id($p['id_responsabile']??null);
    if(!in_array($id,array_map('intval',array_column($state['responsabili'],'id')),true))throw new InvalidArgumentException('Responsabile non disponibile nella famiglia');
    [$s,$e]=gf_b_range($p);
    if($action==='crea_eccezione'){
        $status=$p['disponibilita']??null;if(!in_array($status,['disponibile','indisponibile'],true))throw new InvalidArgumentException('Disponibilità non valida');
        $op=['tipo'=>'eccezione','id_responsabile'=>$id,'dal'=>gf_b_date($p['dal']??null),'al'=>gf_b_date($p['al']??null),'minuto_inizio'=>$s,'minuto_fine'=>$e,'disponibilita'=>$status,'note'=>gf_b_text($p['note']??'',500)];
        foreach($state['eccezioni'] as $old){$same=true;foreach($op as $k=>$v)if($k!=='tipo'&&(string)$old[$k]!== (string)$v)$same=false;if($same)return [];}
        return [$op];
    }
    $mode=$p['modalita']??null;if(!in_array($mode,['fissa','fuori_turno'],true))throw new InvalidArgumentException('Modalità non valida');
    $week=$p['giorni_settimana']??[1,2,3,4,5,6,7];if(!is_array($week)||!$week)throw new InvalidArgumentException('Giorni non validi');
    $mask=0;foreach($week as $w){if(!is_int($w)||$w<1||$w>7)throw new InvalidArgumentException('Giorno non valido');$mask|=1<<($w-1);}
    $work='';$rest='';$before=0;$after=0;$ops=[];
    if($mode==='fuori_turno'){
        $known=array_map('intval',array_column($state['tipi_turno'],'id'));
        $work=gf_b_rule_ids($p['tipi_lavoro']??[],$known);$rest=gf_b_rule_ids($p['tipi_riposo']??[],$known);
        if($work===''||array_intersect(gf_b_csv_ids($work),gf_b_csv_ids($rest)))throw new InvalidArgumentException('Selezionare tipi lavoro distinti dal riposo');
        $before=$p['margine_prima']??0;$after=$p['margine_dopo']??0;
        foreach([$before,$after] as $v)if(!is_int($v)||$v<0||$v>180)throw new InvalidArgumentException('Margine 0–180 minuti');
        foreach($state['regole'] as $r)if($r['modalita']==='fuori_turno'&&(int)$r['id']!==($p['sostituisci_id']??null))throw new InvalidArgumentException('Il calendario turni è di una sola persona: sostituire esplicitamente la regola precedente');
    }
    if(isset($p['sostituisci_id'])){
        $old=gf_b_id($p['sostituisci_id']);if(!in_array($old,array_map('intval',array_column($state['regole'],'id')),true))throw new InvalidArgumentException('Regola non disponibile');$ops[]=['tipo'=>'regole','id'=>$old];
    }
    $op=['tipo'=>'regola','id_responsabile'=>$id,'modalita'=>$mode,'valida_dal'=>gf_b_date($p['valida_dal']??null),'giorni_mask'=>$mask,'minuto_inizio'=>$s,'minuto_fine'=>$e,'tipi_lavoro'=>$work,'tipi_riposo'=>$rest,'margine_prima'=>$before,'margine_dopo'=>$after];
    if(!$ops)foreach($state['regole'] as $old){$same=true;foreach($op as $k=>$v)if($k!=='tipo'&&(string)$old[$k]!== (string)$v)$same=false;if($same)return [];}
    $ops[]=$op;return $ops;
}
