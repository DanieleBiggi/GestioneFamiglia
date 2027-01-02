<?php
require_once __DIR__.'/menu_cene_settimanale.php';
require_once __DIR__.'/menu_colazioni_master.php';
require_once __DIR__.'/menu_catalogo.php';
require_once __DIR__.'/../api/v1/menu_cene_edit_helper.php';

function spesa_week($week): DateTimeImmutable {
    if(!is_string($week)) throw new InvalidArgumentException('Specificare week_start (lunedì YYYY-MM-DD)');
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$week,new DateTimeZone('Europe/Rome'));
    if(!$date||$date->format('Y-m-d')!==$week||$date->format('N')!=='1') throw new InvalidArgumentException('Settimana non valida');
    return $date;
}
function spesa_target_key(array $t): string {
    $parts=[$t['week_start'],gf_menu_normalize_day($t['giorno'])??$t['giorno'],$t['tipo'],(int)$t['ordine'],
        $t['nome_piatto'],$t['id_piatto_snapshot']===null?null:(int)$t['id_piatto_snapshot']];
    // Existing dinner keys stay byte-for-byte identical; other meals have a distinct key.
    if(($t['pasto']??'cena')!=='cena')$parts[]=$t['pasto'];
    return hash('sha256',json_encode($parts,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}
function spesa_target(string $week,string $day,string $type,int $order,string $name,?int $dish,?int $link,string $origin,string $meal='cena'): array {
    $t=['week_start'=>$week,'giorno'=>$day,'pasto'=>$meal,'tipo'=>$type,'ordine'=>$order,'nome_piatto'=>$name,'id_piatto_snapshot'=>$dish,
        'id_menu_piatto'=>$link,'origine'=>$origin];
    return ['key'=>spesa_target_key($t)]+$t;
}
/** Read-only, including days that have not yet been materialised. */
function spesa_targets(mysqli $db,int $family,string $week): array {
    $start=spesa_week($week);
    $plan=menu_cene_plan($start,menu_cene_effective_config($db,$family));
    $masterLinks=menu_week_master_links($db,$family,$plan);
    $saved=mc_query($db,'SELECT id,giorno,pasto,piatto FROM menu_cene_settimanale WHERE id_famiglia=? AND week_start=? ORDER BY id','is',$family,$week);
    $byDay=[];
    foreach($saved as $row){$day=gf_menu_normalize_day($row['giorno']);if($day!==null)$byDay[$day][$row['pasto']]=$row;}
    $breakfasts=array_column(menu_breakfast_generation($db,$family,$start)['giorni_da_generare'],null,'giorno');
    $targets=[];
    foreach(GF_MENU_ALL_DAYS as $day)foreach(GF_MENU_MEALS as $meal) {
        $row=$byDay[$day][$meal]??null;
        $automatic=$meal==='cena'&&in_array($day,GF_MENU_DAYS,true);
        $breakfast=$meal==='colazione'?($breakfasts[$day]??null):null;
        if(!$automatic&&(!$row||trim((string)$row['piatto'])==='')&&$breakfast===null)continue;
        $origin=$row?'salvato':'previsto_master';
        if($row) {
            $links=spesa_live_links($db,$family,(int)$row['id']);
            $names=menu_rel_parts((string)$row['piatto']);
            $complete=count($links)===count($names);
            if($complete) foreach($links as $i=>$l) if(food_config_norm($l['nome'])!==food_config_norm($names[$i])) {$complete=false;break;}
            if($complete) {
                foreach($links as $l)$targets[]=spesa_target($week,$day,$l['tipo'],(int)$l['ordine'],$l['nome'],(int)$l['id_piatto'],(int)$l['link_id'],$origin,$meal);
            } else {
                $parts=menu_week_text_parts((string)$row['piatto']);
                foreach(['cena'=>'principale','contorno'=>'contorno'] as $field=>$type)foreach(menu_rel_parts($parts[$field]) as $order=>$name) {
                    $match=null;
                    foreach($links as $l)if($l['tipo']===$type&&(int)$l['ordine']===$order&&food_config_norm($l['nome'])===food_config_norm($name)){$match=$l;break;}
                    $targets[]=spesa_target($week,$day,$type,$order,$name,$match?(int)$match['id_piatto']:null,$match?(int)$match['link_id']:null,$origin,$meal);
                }
            }
        } else {
            $parts=$breakfast!==null?menu_week_text_parts($breakfast['piatto']):($plan['giorni'][$day]??[]);
            $plannedLinks=$breakfast!==null?$breakfast['collegamenti']:($masterLinks[$day]??[]);
            foreach(['cena'=>'principale','contorno'=>'contorno'] as $field=>$type)foreach(menu_rel_parts($parts[$field]??'') as $order=>$name) {
                $match=null;
                foreach($plannedLinks as $l)if($l['tipo']===$type&&(int)$l['ordine']===$order&&food_config_norm($l['nome'])===food_config_norm($name)){$match=$l;break;}
                $targets[]=spesa_target($week,$day,$type,$order,$name,$match?(int)$match['id_piatto']:null,null,$origin,$meal);
            }
        }
        // Separate generic condiments, not a purported catalog dish.
        $targets[]=spesa_target($week,$day,'altro',65535,'Condimenti',null,null,$origin,$meal);
    }
    return $targets;
}
function spesa_items(mysqli $db,int $family,bool $status=true): array {
    $items=mc_query($db,'SELECT id,nome,quantita,note,checked,associazioni_esplicite FROM lista_spesa WHERE id_famiglia=? ORDER BY checked,created_at DESC,id','i',$family);
    $refs=mc_query($db,'SELECT a.id,a.id_lista_spesa,a.id_menu_piatto,a.id_ingrediente,a.week_start,a.giorno,a.pasto,a.tipo,a.ordine,a.nome_piatto,a.id_piatto_snapshot,a.era_collegato
        FROM lista_spesa_associazioni a JOIN lista_spesa s ON s.id=a.id_lista_spesa
        LEFT JOIN menu_cene_piatti l ON l.id=a.id_menu_piatto LEFT JOIN menu_cene_settimanale m ON m.id=l.id_menu
        LEFT JOIN piatti p ON p.id_piatto=l.id_piatto
        WHERE s.id_famiglia=? AND a.week_start IS NOT NULL AND (a.id_menu_piatto IS NULL OR (m.id_famiglia=s.id_famiglia AND p.id_famiglia=s.id_famiglia))
        ORDER BY a.id','i',$family);
    $map=[];$weeks=[];
    foreach($refs as $r) {
        $r['giorno']=gf_menu_normalize_day($r['giorno'])??$r['giorno'];
        $r['key']=spesa_target_key($r);
        if($status){
            $week=$r['week_start'];
            if(!isset($weeks[$week]))$weeks[$week]=array_column(spesa_targets($db,$family,$week),null,'key');
            $target=$weeks[$week][$r['key']]??null;
            $r['stato']=$target && (!(int)$r['era_collegato'] || ($r['id_menu_piatto']!==null&&(int)$r['id_menu_piatto']===(int)$target['id_menu_piatto']))?'associato':'da_rivedere';
        }
        $map[$r['id_lista_spesa']][]=$r;
    }
    foreach($items as &$item)$item['associazioni']=$map[$item['id']]??[];
    unset($item);
    return $items;
}
function spesa_note_refs(?string $note): array {
    $refs=[];
    $days=['Lunedì','Martedì','Mercoledì','Giovedì','Venerdì','Sabato','Domenica'];
    foreach(explode(';',(string)$note) as $part) {
        preg_match_all('/(?<!\p{L})(luned[iì]|marted[iì]|mercoled[iì]|gioved[iì]|venerd[iì]|sabato|domenica)(?!\p{L})/iu',$part,$matches,PREG_OFFSET_CAPTURE);
        if(!$matches[0])continue;
        $indexes=[];
        foreach($matches[0] as [$name,$pos]){
            $day=gf_menu_normalize_day($name)??ucfirst(mb_strtolower($name,'UTF-8'));
            $i=array_search($day,$days,true);if($i!==false)$indexes[]=$i;
        }
        if(!$indexes)continue;
        $name=trim(substr($part,0,$matches[0][0][1])," ,\t\n\r-[]()");
        if(preg_match('/\s*-\s*/',substr($part,$matches[0][0][1]))&&count($indexes)>1)$indexes=range(min($indexes),max($indexes));
        foreach(array_unique($indexes) as $i)$refs[]=['giorno'=>$days[$i],'nome'=>$name];
    }
    return $refs;
}
/** Historical notes are suggestions, never certain associations. */
function spesa_legacy_candidates(array $item,array $targets): array {
    if((int)$item['associazioni_esplicite']) return ['keys'=>[],'unresolved'=>false];
    $refs=spesa_note_refs($item['note']);$keys=[];$unresolved=false;
    foreach($refs as $ref){
        $name=food_config_norm($ref['nome']);
        $candidates=array_values(array_filter($targets,static function($t)use($ref,$name){
            if($t['giorno']!==$ref['giorno']||$t['pasto']!=='cena')return false;
            if($name==='contorno')return $t['tipo']==='contorno';
            return $name!==''&&food_config_norm($t['nome_piatto'])===$name;
        }));
        if(count($candidates)===1)$keys[]=$candidates[0]['key'];else $unresolved=true;
    }
    return ['keys'=>array_values(array_unique($keys)),'unresolved'=>$unresolved];
}
function spesa_verification(mysqli $db,int $family,string $week): array {
    $targets=spesa_targets($db,$family,$week);
    $items=spesa_items($db,$family);$assigned=[];$legacy=[];$review=[];$generic=[];$other=[];
    foreach($items as $item) {
        $any=false;$inWeek=false;$bad=false;
        foreach($item['associazioni'] as $a) {
            if($a['week_start']!==$week)continue;
            $inWeek=true;
            if($a['stato']==='associato'){$assigned[$a['key']][]=$item;$any=true;}
            else {$review[]=['item'=>$item,'associazione'=>$a,'motivo'=>'Piatto modificato o non più presente'];$bad=true;}
        }
        $legacyRefs=spesa_legacy_candidates($item,$targets);
        foreach($legacyRefs['keys'] as $key){$legacy[$key][]=$item;$any=true;}
        if($legacyRefs['unresolved']){$review[]=['item'=>$item,'associazione'=>null,'motivo'=>'Nota storica non univoca'];$bad=true;}
        if(!$inWeek&&!$any&&!$bad){
            if($item['associazioni'])$other[]=$item;else $generic[]=$item;
        }
    }
    foreach($targets as &$t){$t['items']=$assigned[$t['key']]??[];$t['storici']=$legacy[$t['key']]??[];}
    unset($t);
    return ['week_start'=>$week,'targets'=>$targets,'items'=>$items,'da_rivedere'=>$review,'generici'=>$generic,'altre_settimane'=>$other,
        'avviso'=>'La verifica controlla associazioni, non la completezza degli ingredienti o delle quantità. Le note storiche sono suggerimenti da confermare.'];
}
function spesa_replace_targets(mysqli $db,int $family,int $item,string $week,array $targets): void {
    $old=mc_query($db,'SELECT a.* FROM lista_spesa_associazioni a JOIN lista_spesa s ON s.id=a.id_lista_spesa
        WHERE s.id_famiglia=? AND a.id_lista_spesa=? AND a.week_start=? FOR UPDATE','iis',$family,$item,$week);
    $wanted=array_column($targets,null,'key');
    foreach($old as $ref){
        $key=spesa_target_key($ref);
        $t=$wanted[$key]??null;
        if($t && ($ref['id_menu_piatto']!==null?(int)$ref['id_menu_piatto']===(int)$t['id_menu_piatto']:(!(int)$ref['era_collegato']&&$t['id_menu_piatto']===null))){
            unset($wanted[$key]);continue;
        }
        // Keep the ingredient reference when explicitly confirming the same saved target.
        if($t&&$t['id_menu_piatto']!==null&&$ref['id_menu_piatto']===null&&!(int)$ref['era_collegato']){
            $target=['link_id'=>$t['id_menu_piatto'],'week_start'=>$week,'giorno'=>$t['giorno'],'pasto'=>$t['pasto'],'tipo'=>$t['tipo'],'ordine'=>$t['ordine'],'nome'=>$t['nome_piatto'],'id_piatto'=>$t['id_piatto_snapshot']];
            spesa_rebind_link($db,$family,(int)$ref['id'],$target);
            unset($wanted[$key]);continue;
        }
        mc_query($db,'DELETE a FROM lista_spesa_associazioni a JOIN lista_spesa s ON s.id=a.id_lista_spesa WHERE s.id_famiglia=? AND a.id=?','ii',$family,$ref['id']);
    }
    $targets=array_values($wanted);
    foreach($targets as $t){
        $link=$t['id_menu_piatto'];$dish=$t['id_piatto_snapshot'];$linked=$link===null?0:1;
        mc_query($db,'INSERT INTO lista_spesa_associazioni(id_lista_spesa,id_menu_piatto,week_start,giorno,pasto,tipo,ordine,nome_piatto,id_piatto_snapshot,era_collegato)
            VALUES(?,?,?,?,?,?,?,?,?,?)','iissssisii',$item,$link,$week,$t['giorno'],$t['pasto'],$t['tipo'],$t['ordine'],$t['nome_piatto'],$dish,$linked);
    }
    mc_query($db,'UPDATE lista_spesa SET associazioni_esplicite=1 WHERE id_famiglia=? AND id=?','ii',$family,$item);
}
/** Validate proposed batch without writing. Caller holds the family lock. */
function spesa_edit_plan(mysqli $db,int $family,array $body): array {
    $week=spesa_week($body['week_start']??null)->format('Y-m-d');
    $ops=$body['operazioni']??null;
    if(!is_array($ops)||!array_is_list($ops)||!$ops||count($ops)>100)throw new InvalidArgumentException('Specificare da 1 a 100 operazioni');
    mc_query($db,'SELECT id FROM lista_spesa WHERE id_famiglia=? FOR UPDATE','i',$family);
    $targets=array_column(spesa_targets($db,$family,$week),null,'key');
    $items=array_column(spesa_items($db,$family),null,'id');
    $changes=[];$seen=[];$names=[];$duplicates=[];
    foreach($items as $item)$names[food_config_norm($item['nome'])]=true;
    foreach($ops as $op) {
        if(!is_array($op)||!in_array($op['azione']??null,['crea','modifica','associa'],true))throw new InvalidArgumentException('Operazione non valida');
        if(array_diff(array_keys($op),['azione','id','campi','target_keys']))throw new InvalidArgumentException('Campi operazione non validi: usare target_keys per collegare i piatti');
        $action=$op['azione'];$id=$op['id']??null;$before=null;
        if($action==='crea'){if($id!==null)throw new InvalidArgumentException('ID non ammesso');}
        else {if(!is_int($id)||!isset($items[$id])||isset($seen[$id]))throw new InvalidArgumentException('Prodotto non valido, duplicato o di altra famiglia');$seen[$id]=1;$before=$items[$id];}
        $fields=$op['campi']??[];
        if(!is_array($fields)||array_diff(array_keys($fields),['nome','quantita','note','checked'])||($action==='associa'&&$fields))
            throw new InvalidArgumentException('Campi non validi');
        $after=$before??['nome'=>'','quantita'=>null,'note'=>null,'checked'=>0,'associazioni'=>[],'associazioni_esplicite'=>0];
        foreach($fields as $key=>$value) {
            if($key==='checked'){if(!is_bool($value))throw new InvalidArgumentException('checked deve essere booleano');$after[$key]=(int)$value;}
            else $after[$key]=$value===null&&$key!=='nome'?null:mc_text($value,$key==='quantita'?100:255,$key==='nome');
        }
        if(trim($after['nome'])==='')throw new InvalidArgumentException('Nome prodotto obbligatorio');
        $selected=null;
        if(array_key_exists('target_keys',$op)) {
            $keys=$op['target_keys'];
            if(!is_array($keys)||!array_is_list($keys)||count($keys)>100)throw new InvalidArgumentException('Associazioni non valide');
            $selected=[];$unique=[];
            foreach($keys as $key){if(!is_string($key)||!isset($targets[$key])||isset($unique[$key]))throw new InvalidArgumentException('Piatto non presente nella settimana o duplicato');$unique[$key]=1;$selected[]=$targets[$key];}
        } elseif($action==='associa'||$action==='crea')throw new InvalidArgumentException('target_keys obbligatorio: usare le chiavi della verifica oppure [] per un acquisto generico o per scollegare');
        if($action==='crea'){ $norm=food_config_norm($after['nome']);if(isset($names[$norm]))$duplicates[]=$after['nome'];$names[$norm]=true; }
        $changes[]=['azione'=>$action,'prima'=>$before,'dopo'=>array_intersect_key($after,array_flip(['nome','quantita','note','checked'])),'associazioni_nuove'=>$selected];
    }
    // Include all existing products in the revision, so a change to the list or targets invalidates a preview.
    return ['week_start'=>$week,'modifiche'=>$changes,'duplicati_possibili'=>array_values(array_unique($duplicates)),'revisione'=>mc_hash($family,[$items,$targets])];
}
function spesa_apply_plan(mysqli $db,int $family,array $plan): array {
    $ids=[];
    foreach($plan['modifiche'] as $change) {
        $a=$change['dopo'];$before=$change['prima'];
        if(!$before){
            $r=mc_query($db,'INSERT INTO lista_spesa(id_famiglia,nome,quantita,note,checked) VALUES(?,?,?,?,?)','isssi',$family,$a['nome'],$a['quantita'],$a['note'],$a['checked']);
            $id=$r[0]['insert_id'];
        } else {
            $id=(int)$before['id'];
            if($change['azione']==='modifica')mc_query($db,'UPDATE lista_spesa SET nome=?,quantita=?,note=?,checked=? WHERE id_famiglia=? AND id=?','sssiii',$a['nome'],$a['quantita'],$a['note'],$a['checked'],$family,$id);
        }
        if($change['associazioni_nuove']!==null)spesa_replace_targets($db,$family,$id,$plan['week_start'],$change['associazioni_nuove']);
        $ids[]=$id;
    }
    return $ids;
}

/** Explicit swaps only: map associations by day/role/occurrence, never by a guessed similar name. */
function spesa_swap_plan(mysqli $db,int $family,string $week,array $actions,string $meal='cena'): array {
    foreach($actions as $a)if(($a['azione']??null)!=='scambia')return [];
    $moves=[];
    foreach(spesa_items($db,$family) as $item)foreach($item['associazioni'] as $a){
        if($a['week_start']!==$week||$a['pasto']!==$meal||$a['stato']!=='associato'||$a['tipo']==='altro')continue;
        $target=$a;
        foreach($actions as $op){
            $type=isset($op['parte'])?($op['parte']==='cena'?'principale':'contorno'):null;
            if($type!==null&&$type!==$target['tipo'])continue;
            if($target['giorno']===$op['giorno'])$target['giorno']=$op['altro_giorno'];
            elseif($target['giorno']===$op['altro_giorno'])$target['giorno']=$op['giorno'];
        }
        if($target['giorno']!==$a['giorno'])$moves[]=['prima'=>$a,'target_key'=>spesa_target_key($target)];
    }
    return $moves;
}
function spesa_apply_swaps(mysqli $db,int $family,string $week,array $moves): void {
    if(!$moves)return;
    $targets=array_column(spesa_targets($db,$family,$week),null,'key');$valid=[];
    foreach($moves as $move){
        $t=$targets[$move['target_key']]??null;
        if(!$t)continue;
        $id=(int)$move['prima']['id'];
        mc_query($db,'UPDATE lista_spesa_associazioni a JOIN lista_spesa s ON s.id=a.id_lista_spesa SET a.id_menu_piatto=NULL WHERE s.id_famiglia=? AND a.id=?','ii',$family,$id);
        $valid[]=[$id,$t];
    }
    foreach($valid as [$id,$t]){
        if($t['id_menu_piatto']!==null)spesa_rebind_link($db,$family,$id,['link_id'=>$t['id_menu_piatto'],'week_start'=>$week,'giorno'=>$t['giorno'],'pasto'=>$t['pasto'],'tipo'=>$t['tipo'],'ordine'=>$t['ordine'],'nome'=>$t['nome_piatto'],'id_piatto'=>$t['id_piatto_snapshot']]);
        else mc_query($db,'UPDATE lista_spesa_associazioni a JOIN lista_spesa s ON s.id=a.id_lista_spesa SET a.giorno=?,a.tipo=?,a.ordine=?,a.nome_piatto=?,a.id_piatto_snapshot=?,a.era_collegato=0 WHERE s.id_famiglia=? AND a.id=?','ssisiii',$t['giorno'],$t['tipo'],$t['ordine'],$t['nome_piatto'],$t['id_piatto_snapshot'],$family,$id);
    }
}

