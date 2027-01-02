<?php
require_once __DIR__.'/menu_cene_master.php';
require_once __DIR__.'/spesa_link_lifecycle.php';

/** Allows the existing menu to keep working until the additive migration is applied. */
function menu_week_has_notes(mysqli $db): bool {
    $q=$db->query("SHOW COLUMNS FROM menu_cene_settimanale LIKE 'note'");
    $exists=$q->num_rows>0; $q->free();
    return $exists;
}

/** The text remains authoritative for display. Links are optional per occurrence. */
function menu_week_catalog(mysqli $db, int $family): array {
    $q=$db->prepare('SELECT id_piatto,nome FROM piatti WHERE id_famiglia=? AND attivo=1 ORDER BY nome,id_piatto');
    $q->bind_param('i',$family); $q->execute();
    $rows=$q->get_result()->fetch_all(MYSQLI_ASSOC); $q->close();
    return array_map(static fn($r)=>['id_piatto'=>(int)$r['id_piatto'],'nome'=>$r['nome']],$rows);
}

function menu_week_link(int $id,string $name,string $type,int $order): array {
    return ['id_piatto'=>$id,'nome'=>$name,'tipo'=>$type,'ordine'=>$order];
}

/** Obtain the actual relational master slots, not a name-based lookup. */
function menu_week_master_links(mysqli $db,int $family,array $plan): array {
    $q=$db->prepare('SELECT mp.giorno,mp.tipo,mp.ordine,mp.id_piatto,mp.testo_originale,p.nome
        FROM menu_cene_master m JOIN menu_cene_master_piatti mp ON mp.id_master=m.id_master
        JOIN piatti p ON p.id_piatto=mp.id_piatto AND p.id_famiglia=m.id_famiglia
        WHERE m.id_famiglia=? AND m.attivo=1 AND mp.stagione=? AND mp.settimana=?
        ORDER BY mp.giorno,mp.tipo,mp.ordine');
    $season=$plan['stagione']; $cycle=$plan['settimana_menu'];
    $q->bind_param('isi',$family,$season,$cycle); $q->execute();
    $rows=$q->get_result()->fetch_all(MYSQLI_ASSOC); $q->close();
    $result=[]; $parts=[];
    foreach($rows as $r) {
        $day=$r['giorno']; $type=$r['tipo']; $order=(int)$r['ordine'];
        if ($r['testo_originale']!==null) $parts[$day][$type]=menu_rel_parts($r['testo_originale']);
        $name=$parts[$day][$type][$order]??$r['nome'];
        $result[$day][]=menu_week_link((int)$r['id_piatto'],$name,$type,$order);
    }
    return $result;
}

function menu_week_links(mysqli $db,int $family,int $menuId): array {
    $q=$db->prepare('SELECT l.id_piatto,l.nome,l.tipo,l.ordine FROM menu_cene_piatti l
        JOIN menu_cene_settimanale m ON m.id=l.id_menu
        JOIN piatti p ON p.id_piatto=l.id_piatto AND p.id_famiglia=m.id_famiglia
        WHERE m.id_famiglia=? AND m.id=? ORDER BY l.tipo,l.ordine');
    $q->bind_param('ii',$family,$menuId); $q->execute();
    $rows=$q->get_result()->fetch_all(MYSQLI_ASSOC); $q->close();
    return array_map(static fn($r)=>menu_week_link((int)$r['id_piatto'],$r['nome'],$r['tipo'],(int)$r['ordine']),$rows);
}

function menu_week_revision(string $text,array $links,?string $note=null): string {
    $data=[$text,$links];
    if($note!==null&&$note!=='')$data[]=$note;
    return hash('sha256',json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}

/** Match only existing/explicit selections to retained text, never auto-link free text. */
function menu_week_reconcile(array $parts,array $candidates): array {
    $links=[]; $slots=[]; $pool=array_values($candidates);
    foreach(['cena'=>'principale','contorno'=>'contorno'] as $field=>$type) {
        foreach(menu_rel_parts($parts[$field]??'') as $order=>$name) {
            $slots[]=['nome'=>$name,'tipo'=>$type,'ordine'=>$order];
        }
    }
    // First retain same-role occurrences, then allow an existing occurrence to
    // move between roles (e.g. editing a multiline master in the text editor).
    foreach([true,false] as $sameType) foreach($slots as $i=>$slot) {
        if(isset($links[$i])) continue;
        foreach($pool as $j=>$r) {
            if(($sameType&&$slot['tipo']!==$r['tipo'])||food_config_norm($slot['nome'])!==food_config_norm($r['nome'])) continue;
            $links[$i]=menu_week_link($r['id_piatto'],$slot['nome'],$slot['tipo'],$slot['ordine']);
            unset($pool[$j]); break;
        }
    }
    ksort($links);
    $links=array_values($links);
    return $links;
}

function menu_week_text_parts(string $text): array {
    $lines=preg_split('/\r?\n/u',$text,2);
    return ['cena'=>$lines[0]??'','contorno'=>$lines[1]??''];
}

/** Validate explicit selections against the family catalog; each selection has a use. */
function menu_week_selections(mysqli $db,int $family,array $choices): array {
    if (!array_is_list($choices)||count($choices)>100) throw new InvalidArgumentException('Selezioni non valide');
    if (!$choices) return [];
    $catalog=array_column(menu_week_catalog($db,$family),'nome','id_piatto');
    $out=[];
    foreach($choices as $r) {
        if (!is_array($r)||!is_int($r['id_piatto']??null)||!isset($catalog[$r['id_piatto']])
            ||!in_array($r['tipo']??null,['principale','contorno'],true)) throw new InvalidArgumentException('Piatto non presente nel catalogo della famiglia');
        $out[]=menu_week_link($r['id_piatto'],$catalog[$r['id_piatto']],$r['tipo'],0);
    }
    return $out;
}

/** Caller holds the family lock and transaction. Preserve unchanged rows and their associations. */
function menu_week_write_links(mysqli $db,int $family,int $menuId,array $links): void {
    $q=$db->prepare('SELECT id FROM menu_cene_settimanale WHERE id=? AND id_famiglia=? FOR UPDATE');
    $q->bind_param('ii',$menuId,$family); $q->execute();
    $found=$q->get_result()->fetch_assoc(); $q->close();
    if(!$found) throw new InvalidArgumentException('Giorno non trovato');
    $old=menu_week_links($db,$family,$menuId);
    if($old===$links) return;
    $shoppingLinks=spesa_link_rows($db,$family,$menuId);
    $oldLive=$shoppingLinks?spesa_live_links($db,$family,$menuId):[];
    // Keep an identical slot rather than deleting and recreating it.
    $desired=[]; foreach($links as $r) $desired[$r['tipo'].':'.$r['ordine']]=$r;
    $delete=$db->prepare('DELETE FROM menu_cene_piatti WHERE id_menu=? AND tipo=? AND ordine=?');
    foreach($old as $r) {
        $type=$r['tipo']; $order=$r['ordine']; $key=$type.':'.$order;
        if(isset($desired[$key])&&$desired[$key]===$r) { unset($desired[$key]); continue; }
        $delete->bind_param('isi',$menuId,$type,$order); $delete->execute();
    }
    $delete->close();
    // Independently verify tenancy on the insert, even if a caller supplies invalid data.
    $ins=$db->prepare('INSERT INTO menu_cene_piatti(id_menu,id_piatto,nome,tipo,ordine)
        SELECT ?,id_piatto,?,?,? FROM piatti WHERE id_piatto=? AND id_famiglia=?');
    foreach($desired as $r) {
        $id=$r['id_piatto']; $name=$r['nome']; $type=$r['tipo']; $order=$r['ordine'];
        $ins->bind_param('issiii',$menuId,$name,$type,$order,$id,$family); $ins->execute();
        if($ins->affected_rows!==1) throw new InvalidArgumentException('Piatto non presente nella famiglia');
    }
    $ins->close();
    spesa_keep_reordered_links($db,$family,$menuId,$shoppingLinks,$oldLive);
    spesa_attach_pending($db,$family,$menuId);
}

/** Resolve linked occurrences by ID; name lookup is only for unlinked occurrences. */
function menu_week_match_recipes(mysqli $db,int $family,array $items,array $linksByDay): array {
    $legacy=menu_cene_effective_recipes($db,$family);
    $q=$db->prepare('SELECT p.id_piatto,r.codice AS id,r.nome,r.istruzioni FROM piatti p
        JOIN ricette r ON r.id_ricetta=p.id_ricetta AND r.id_famiglia=p.id_famiglia AND r.attiva=1
        WHERE p.id_famiglia=?');
    $q->bind_param('i',$family); $q->execute();
    $recipes=[]; foreach($q->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $id=(int)$r['id_piatto']; unset($r['id_piatto']); $recipes[$id]=$r;
    }
    $q->close();
    $matched=[]; $missing=[];
    foreach($items as $item) {
        $day=$item['giorno']; $pool=$linksByDay[$day]??[];
        $text=(string)($item['piatto']??'');
        $names=menu_rel_parts($text);
        $ordered=array_values($pool);
        // Generated master slots can contain multiple lines within the main course.
        // When each token is linked, use master ordering; otherwise rely on editor positions.
        $complete=count($names)===count($ordered);
        if($complete) foreach($names as $i=>$name) {
            if(food_config_norm($name)!==food_config_norm($ordered[$i]['nome'])) { $complete=false; break; }
        }
        $at=[];
        if($complete) $at=$ordered;
        else {
            $slots=[]; foreach($pool as $r) $slots[$r['tipo'].':'.$r['ordine']]=$r;
            $offset=0;
            foreach(menu_week_text_parts($text) as $field=>$part) {
                $type=$field==='cena'?'principale':'contorno';
                foreach(menu_rel_parts($part) as $order=>$name) {
                    $r=$slots[$type.':'.$order]??null;
                    if($r!==null&&food_config_norm($r['nome'])===food_config_norm($name)) $at[$offset]=$r;
                    $offset++;
                }
            }
        }
        foreach($names as $i=>$name) {
            $link=$at[$i]??null;
            if($link!==null) {
                $recipe=$recipes[$link['id_piatto']]??null;
                if($recipe!==null) $matched[$recipe['id']]=$recipe;
                else $missing[]=['giorno'=>$day,'piatto'=>$name,'motivo'=>'senza ricetta'];
            } else {
                $result=food_config_match_recipes([['giorno'=>$day,'piatto'=>$name]],$legacy);
                foreach($result['ricette'] as $recipe) $matched[$recipe['id']]=$recipe;
                array_push($missing,...$result['non_associati']);
            }
        }
    }
    return ['ricette'=>array_values($matched),'non_associati'=>$missing];
}

/** Return only optional slots; weekday dinners are supplied by the existing master/weekly path. */
function menu_week_optional_slots(mysqli $db,int $family,DateTimeImmutable $start): array {
    $week=$start->format('Y-m-d');
    $noteColumn=menu_week_has_notes($db)?'note':'NULL AS note';
    $q=$db->prepare("SELECT id,giorno,pasto,piatto,$noteColumn FROM menu_cene_settimanale
        WHERE id_famiglia=? AND week_start=? ORDER BY id");
    $q->bind_param('is',$family,$week);$q->execute();$rows=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
    $dayNames=['Lunedì','Martedì','Mercoledì','Giovedì','Venerdì','Sabato','Domenica'];
    $bySlot=[];
    foreach($rows as $row){
        $day=gf_menu_normalize_day((string)$row['giorno']);
        if($day!==null)$bySlot[$day][$row['pasto']]=$row;
    }
    $result=[];
    foreach($dayNames as $i=>$day)foreach(['colazione','pranzo','cena'] as $meal){
        if($i<5&&$meal==='cena')continue;
        $row=$bySlot[$day][$meal]??null;
        $id=$row?(int)$row['id']:null;
        $links=$id?menu_week_links($db,$family,$id):[];
        $dish=(string)($row['piatto']??'');$note=(string)($row['note']??'');
        $result[]=['id'=>$id,'giorno'=>$day,'pasto'=>$meal,'data'=>$start->modify("+{$i} days")->format('Y-m-d'),
            'piatto'=>$dish,'note'=>$note,'origine'=>$row?'salvato':'non_pianificato','collegamenti'=>$links,
            'revision'=>$id?menu_week_revision($dish,$links,$note):'nuovo'];
    }
    return $result;
}
function menu_week_order_slots(array $dinners,array $optional): array {
    $all=[];
    foreach($dinners as $item){$item['pasto']='cena';$all[]=$item;}
    $all=array_merge($all,$optional);
    $days=['Lunedì','Martedì','Mercoledì','Giovedì','Venerdì','Sabato','Domenica'];
    $meals=['colazione','pranzo','cena'];
    usort($all,static fn($a,$b)=>[array_search($a['giorno'],$days,true),array_search($a['pasto'],$meals,true)]
        <=>[array_search($b['giorno'],$days,true),array_search($b['pasto'],$meals,true)]);
    return $all;
}
