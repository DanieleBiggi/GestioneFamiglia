<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../../includes/menu_cene_settimanale.php';
require_once __DIR__.'/menu_cene_edit_helper.php';
require_once __DIR__.'/../../includes/menu_colazioni_master.php';
require_once __DIR__.'/../../includes/spesa_relazionale.php';
api_method('POST');

function gf_menu_week(string $date): DateTimeImmutable {
    $week=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('Europe/Rome'));
    if (!$week||$week->format('Y-m-d')!==$date||$week->format('N')!=='1')
        throw new InvalidArgumentException('week_start deve essere un lunedi YYYY-MM-DD');
    return $week;
}
function gf_menu_master_config(mysqli $db, int $family): array {
    return menu_cene_effective_config($db,$family)??[
        'version'=>1,'anno_scolastico'=>'2026-2027',
        'ciclo'=>['settimane'=>4,'data_riferimento'=>'2026-09-14','settimana_riferimento'=>2],
        'stagioni'=>menu_cene_default_master()
    ];
}
function gf_menu_week_plan(array $config,DateTimeImmutable $start):array {
    $season=menu_cene_season($start);
    $cycle = menu_cene_cycle_week($start, $config);
    return ['stagione'=>$season,'settimana_ciclo'=>$cycle];
}
function gf_menu_week_state(mysqli $db,int $family,DateTimeImmutable $start,array $config,string $meal,array $allowedDays):array {
    $week=$start->format('Y-m-d');$plan=gf_menu_week_plan($config,$start);
    $master=$config['stagioni'][$plan['stagione']][$plan['settimana_ciclo']]??[];
    $q=$db->prepare('SELECT id,giorno,piatto FROM menu_cene_settimanale WHERE id_famiglia=? AND week_start=? AND pasto=? ORDER BY id FOR UPDATE');
    $q->bind_param('iss',$family,$week,$meal);$q->execute();$rows=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
    $saved=[];foreach($rows as $row) { $day=gf_menu_normalize_day((string)$row['giorno']); if(in_array($day,$allowedDays,true))$saved[$day]=$row; }
    $days=[];$origin=[];
    $links=$meal==='cena'?menu_week_master_links($db,$family,['stagione'=>$plan['stagione'],'settimana_menu'=>$plan['settimana_ciclo']]):[];
    $breakfastCatalog=$meal==='colazione'?menu_week_catalog($db,$family):[];
    foreach($allowedDays as $day) {
        $has=array_key_exists($day,$saved);
        $automatic=($meal==='cena'&&in_array($day,GF_MENU_DAYS,true))||
            ($meal==='colazione'&&gf_menu_format($master[$day]??[])!=='');
        $days[$day]=$has?gf_menu_parts((string)$saved[$day]['piatto']):($automatic?($master[$day]??['cena'=>'','contorno'=>'']):['cena'=>'','contorno'=>'']);
        if(!$has&&$automatic&&$meal==='colazione')$links[$day]=menu_breakfast_catalog_links($days[$day],$breakfastCatalog);
        if($has) $links[$day]=menu_week_links($db,$family,(int)$saved[$day]['id']);
        $links[$day]=$links[$day]??[];
        $origin[$day]=$has?'salvato':($automatic?'previsto_master':'non_pianificato');
    }
    return ['giorni'=>$days,'origine'=>$origin,'piano'=>$plan,'righe'=>$saved,'links'=>$links];
}
try {
    $body=api_body();
    $scope=$body['ambito']??null;
    if (!in_array($scope,['settimana','master'],true)) api_error(422,'Specificare ambito settimana oppure master');
    $actions=$body['operazioni']??null;
    if (!is_array($actions)) api_error(422,'operazioni deve essere un elenco');
    // La generazione esplicita completa soltanto le righe mancanti dal master.
    if (array_key_exists('genera',$body) && !is_bool($body['genera']))
        api_error(422,'genera deve essere booleano');
    $generate=($body['genera']??false)===true;
    if ($generate && ($scope!=='settimana' || $actions!==[]))
        api_error(422,'La generazione richiede ambito settimana e operazioni vuote');
    $meal=array_key_exists('pasto',$body)?$body['pasto']:'cena';
    if ((!in_array($meal,GF_MENU_MEALS,true)&&!($generate&&$meal==='tutti'))||($scope==='master'&&$meal==='pranzo')||($generate&&$meal==='pranzo'))
        api_error(422,'Tipologia pasto non valida: master e generazione disponibili per cene e colazioni');
    $allowedDays=($scope==='master'&&$meal==='colazione')||($scope==='settimana'&&!$generate&&array_key_exists('pasto',$body))?GF_MENU_ALL_DAYS:GF_MENU_DAYS;
    $dry=($body['dry_run']??false)===true;
    if (!$dry) {
        $requestId=api_request_id();
        $expected=$body['expected_hash']??null;
        if (!is_string($expected)||!preg_match('/^[a-f0-9]{64}$/D',$expected))
            api_error(422,'Prima del salvataggio occorre expected_hash della anteprima');
    }
    $start=null;$season=null;$cycle=null;
    if ($scope==='settimana') {
        if (!is_string($body['week_start']??null)) api_error(422,'week_start mancante');
        $start=gf_menu_week($body['week_start']);
        if (isset($body['stagione'])||isset($body['settimana_ciclo'])) api_error(422,'Parametri master non ammessi per la singola settimana');
    } else {
        $season=$body['stagione']??null;$cycle=$body['settimana_ciclo']??null;
        if (!in_array($season,['Estivo','Invernale'],true)||!is_int($cycle)||$cycle<1||$cycle>4)
            api_error(422,'Per il master servono stagione e settimana_ciclo (1-4)');
        if (isset($body['week_start'])) api_error(422,'week_start non ammesso per il master');
    }
    // Il lock copre la lettura, il confronto e il salvataggio del target.
    // GET_LOCK esiste in MySQL 5.6 e non richiede migrazioni.
    $lockKey='gf_menu_'.(int)$familyId.'_'.($scope==='master'?'master':$start->format('Ymd'));
    $lock=$conn->prepare('SELECT GET_LOCK(?,5) AS acquired');
    $lock->bind_param('s',$lockKey);$lock->execute();
    $acquired=(int)($lock->get_result()->fetch_assoc()['acquired']??0);$lock->close();
    if ($acquired!==1) api_error(409,'Menu occupato: riprovare');
    try {
        $conn->begin_transaction();
        menu_rel_lock_family($conn,(int)$familyId);
        if ($generate && $meal==='tutti') {
            $dinnerConfig=gf_menu_master_config($conn,(int)$familyId);
            $state=gf_menu_week_state($conn,(int)$familyId,$start,$dinnerConfig,'cena',GF_MENU_DAYS);
            $missing=[];$preserved=[];
            foreach(GF_MENU_DAYS as $day){
                if(isset($state['righe'][$day])){$preserved[]=$day;continue;}
                $missing[]=['giorno'=>$day,'piatto'=>gf_menu_format($state['giorni'][$day]),'collegamenti'=>$state['links'][$day]];
            }
            $breakfast=menu_breakfast_generation($conn,(int)$familyId,$start);
            $dinnerReport=['giorni_da_generare'=>$missing,'giorni_conservati'=>$preserved,'giorni_non_configurati'=>[]];
            $hash=gf_menu_hash(['genera_tutti',(int)$familyId,$start->format('Y-m-d'),$dinnerConfig,$state,$breakfast['expected_hash']]);
            $flat=array_merge(array_map(static fn($i)=>$i+['pasto'=>'cena'],$missing),
                array_map(static fn($i)=>$i+['pasto'=>'colazione'],$breakfast['giorni_da_generare']));
            $report=['ambito'=>'settimana','week_start'=>$start->format('Y-m-d'),'pasto'=>'tutti',
                'stagione'=>$state['piano']['stagione'],'settimana_ciclo'=>$state['piano']['settimana_ciclo'],
                'generazione'=>true,'giorni_da_generare'=>$flat,'per_pasto'=>['cena'=>$dinnerReport,'colazione'=>$breakfast],
                'da_salvare'=>count($flat)>0,'modificato'=>count($flat)>0,'modifiche'=>[],'expected_hash'=>$hash,
                'avviso_spesa'=>'Si generano solo cene e colazioni previste e mancanti. Prodotti, quantità e pasti già salvati restano invariati.'];
            if($dry){$conn->rollback();api_reply(200,['success'=>true,'dry_run'=>true,'anteprima'=>$report]);}
            if(!hash_equals($hash,$expected)){$conn->rollback();api_error(409,'Menù modificato dopo anteprima: ripetere verifica');}
            api_claim_request($conn,(int)$familyId,'menu_cene',$requestId);
            $week=$start->format('Y-m-d');$generated=[];
            $insert=$conn->prepare("INSERT INTO menu_cene_settimanale(id_famiglia,week_start,giorno,pasto,piatto) VALUES(?,?,?,'cena',?)");
            foreach($missing as $item){
                $day=$item['giorno'];$dish=$item['piatto'];$insert->bind_param('isss',$familyId,$week,$day,$dish);$insert->execute();
                menu_week_write_links($conn,(int)$familyId,(int)$conn->insert_id,$item['collegamenti']);
                $generated[]=['giorno'=>$day,'pasto'=>'cena'];
            }
            $insert->close();
            foreach(menu_breakfast_generate($conn,(int)$familyId,$breakfast) as $day)$generated[]=['giorno'=>$day,'pasto'=>'colazione'];
            $conn->commit();
            api_reply(200,['success'=>true,'aggiornato'=>count($generated)>0,'risultato'=>$report,'giorni_generati'=>$generated]);
        }
        if ($generate && $meal==='colazione') {
            $report=menu_breakfast_generation($conn,(int)$familyId,$start);
            if($dry){$conn->rollback();api_reply(200,['success'=>true,'dry_run'=>true,'anteprima'=>$report]);}
            if(!hash_equals($report['expected_hash'],$expected)){$conn->rollback();api_error(409,'Menù modificato dopo anteprima: ripetere verifica');}
            api_claim_request($conn,(int)$familyId,'menu_cene',$requestId);
            $generated=menu_breakfast_generate($conn,(int)$familyId,$report);
            $conn->commit();
            api_reply(200,['success'=>true,'aggiornato'=>count($generated)>0,'risultato'=>$report,'giorni_generati'=>$generated]);
        }
        $config=$meal==='colazione'?menu_breakfast_read($conn,(int)$familyId):gf_menu_master_config($conn,(int)$familyId);
        if ($scope==='settimana') {
            $state=gf_menu_week_state($conn,(int)$familyId,$start,$config,$meal,$allowedDays);
            $before=$state['giorni'];
            $snapshot=['ambito'=>$scope,'famiglia'=>(int)$familyId,'week_start'=>$start->format('Y-m-d'),
                'pasto'=>$meal,'giorni'=>$before,'origine'=>$state['origine'],'master_hash'=>gf_menu_hash($config),'links'=>$state['links']];
        } else {
            $before=$config['stagioni'][$season][$cycle]??null;
            if (!is_array($before)) throw new InvalidArgumentException('Master incompleto');
            $snapshot=['ambito'=>$scope,'famiglia'=>(int)$familyId,'stagione'=>$season,'settimana_ciclo'=>$cycle,'master'=> $config];
            if($meal==='colazione')$snapshot['pasto']=$meal;
        }
        // An explicit ID is resolved only within the authenticated active catalog.
        $catalog=array_column(menu_week_catalog($conn,(int)$familyId),'nome','id_piatto');
        foreach($actions as &$operation) {
            if(!is_array($operation)||!array_key_exists('id_piatto',$operation)) continue;
            $dishId=$operation['id_piatto'];
            if(!is_int($dishId)||!isset($catalog[$dishId])||!in_array($operation['azione']??null,['aggiungi','sostituisci'],true))
                throw new InvalidArgumentException('ID piatto attivo non valido per questa operazione');
            if(isset($operation['piatto'])&&$operation['piatto']!==$catalog[$dishId])
                throw new InvalidArgumentException('ID e nome piatto non corrispondono');
            $operation['piatto']=$catalog[$dishId];
        }
        unset($operation);
        $after=$generate?$before:gf_menu_change($before,$actions,$scope==='master'&&$meal==='cena',$allowedDays);
        if($scope==='master'&&$meal==='colazione'){
            $candidate=$config['stagioni'];$candidate[$season][$cycle]=$after;
            menu_breakfast_validate($candidate);
        }
        $swapMoves=$scope==='settimana'&&!$generate?spesa_swap_plan($conn,(int)$familyId,$start->format('Y-m-d'),$actions,$meal):[];
        $snapshot['spesa_scambi']=$swapMoves;
        $snapshot['operazioni']=$actions;
        // La preview di generazione non è intercambiabile con una modifica.
        if ($generate) $snapshot['genera']=true;
        $hash=gf_menu_hash($snapshot);
        if (!$dry && !hash_equals($hash,$expected)) {
            $conn->rollback();api_error(409,'Menù modificato dopo anteprima: ripetere verifica');
        }
        $diff=gf_menu_diff($before,$after,$allowedDays);
        if($scope==='settimana') {
            $afterLinks=$generate?$state['links']:gf_menu_change_links($before,$state['links'],$actions);
            foreach($allowedDays as $day) {
                if($before[$day]===$after[$day] && $state['links'][$day]!==$afterLinks[$day])
                    $diff[]=['giorno'=>$day,'prima'=>gf_menu_format($before[$day]),'dopo'=>gf_menu_format($after[$day]),
                        'parti_precedenti'=>$before[$day],'parti_nuove'=>$after[$day]];
            }
        }
        $report=['ambito'=>$scope,'week_start'=>$scope==='settimana'?$start->format('Y-m-d'):null,
            'stagione'=>$scope==='master'?$season:$state['piano']['stagione'],
            'settimana_ciclo'=>$scope==='master'?$cycle:$state['piano']['settimana_ciclo'],
            'pasto'=>$meal,'modifiche'=>$diff,'modificato'=>count($diff)>0||count($swapMoves)>0,'expected_hash'=>$hash,
            'avviso_spesa'=>'I prodotti e le quantità non vengono modificati. I riferimenti rimossi restano da rivedere; negli scambi espliciti le associazioni seguono il piatto quando univoche.',
            'associazioni_in_scambio'=>$swapMoves,
            'avviso_master'=>$scope==='master'?'Questa modifica influenza le future previsioni del ciclo; non sovrascrive settimane gia salvate.':null];
        $missing=[];
        if ($generate) {
            $preserved=[];
            foreach (GF_MENU_DAYS as $day) {
                if (isset($state['righe'][$day])) {
                    $preserved[]=$day;
                } else {
                    $missing[]=['giorno'=>$day,'piatto'=>gf_menu_format($after[$day]),'collegamenti'=>$afterLinks[$day]??[]];
                }
            }
            $report['generazione']=true;
            $report['giorni_da_generare']=$missing;
            $report['giorni_conservati']=$preserved;
            $report['da_salvare']=count($missing)>0;
            $report['avviso_spesa']='Nei giorni generati le associazioni previste vengono collegate solo al piatto corrispondente; prodotti e quantità restano invariati.';
        }
        if ($dry) {
            $conn->rollback();
            api_reply(200,['success'=>true,'dry_run'=>true,'anteprima'=>$report]);
        }
        // Chiave univoca gia presente in api_v1_richieste.
        api_claim_request($conn,(int)$familyId,'menu_cene',$requestId);
        if ($diff||$swapMoves||$missing) {
            if ($scope==='settimana') {
                $week=$start->format('Y-m-d');
                $insert = $conn->prepare('INSERT INTO menu_cene_settimanale (id_famiglia,week_start,giorno,pasto,piatto) VALUES (?,?,?,?,?)');
                $update = $conn->prepare('UPDATE menu_cene_settimanale SET piatto=? WHERE id_famiglia=? AND id=?');
                // Materializzare tutti i 5 giorni: i giorni non toccati non devono
                // essere rigenerati inaspettatamente da una successiva visita alla pagina.
                foreach($allowedDays as $day) {
                    $dish = gf_menu_format($after[$day]);
                    if (!isset($state['righe'][$day])) {
                        // For a breakfast forecast, a manual deletion must persist an empty override.
                        if($meal==='colazione'&&$after[$day]===$before[$day]&&$afterLinks[$day]===$state['links'][$day])continue;
                        if(!($meal==='cena'&&in_array($day,GF_MENU_DAYS,true))&&$dish===''&&$state['origine'][$day]!=='previsto_master')continue;
                        $insert->bind_param('issss', $familyId, $week, $day, $meal, $dish);
                        $insert->execute();
                        menu_week_write_links($conn,(int)$familyId,(int)$conn->insert_id,$afterLinks[$day]??[]);
                    } elseif (!$generate && ($after[$day] !== $before[$day] || $afterLinks[$day] !== $state['links'][$day])) {
                        $rowId = (int)$state['righe'][$day]['id'];
                        if($after[$day]===$before[$day]) $dish=(string)$state['righe'][$day]['piatto'];
                        $update->bind_param('sii', $dish, $familyId, $rowId);
                        $update->execute();
                        menu_week_write_links($conn,(int)$familyId,$rowId,$afterLinks[$day]??[]);
                    }
                }
                $insert->close();
                $update->close();
                if (!$generate) spesa_apply_swaps($conn,(int)$familyId,$week,$swapMoves);
            } else {
                $config['stagioni'][$season][$cycle]=$after;
                if($meal==='colazione'){
                    menu_breakfast_save($conn,(int)$familyId,$config['stagioni']);
                } else {
                if (menu_rel_read($conn,(int)$familyId,true) === null) {
                    $conn->rollback();
                    api_error(409, 'Master relazionale non ancora attivato');
                }
                menu_rel_save($conn,(int)$familyId,$config);
                }
            }
        }
        $conn->commit();
        $result=['success'=>true,'aggiornato'=>count($diff)>0||count($swapMoves)>0||count($missing)>0,'risultato'=>$report];
        if ($generate) $result['giorni_generati']=array_column($missing,'giorno');
        api_reply(200,$result);
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    } finally {
        $release=$conn->prepare('SELECT RELEASE_LOCK(?)');
        $release->bind_param('s',$lockKey);$release->execute();$release->close();
    }
} catch (InvalidArgumentException $e) {
    api_error(422,$e->getMessage());
} catch (Throwable $e) {
    api_json_error($e);
}

