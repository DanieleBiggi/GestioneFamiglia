<?php
/** Caller holds the family lock and transaction. Never move an ingredient to a different dish by guesswork. */
function spesa_link_rows(mysqli $db,int $family,int $menuId): array {
    $q=$db->prepare('SELECT a.id AS association_id,a.id_lista_spesa,l.id AS link_id,l.id_piatto,l.nome,l.tipo,l.ordine,m.week_start,m.giorno,m.pasto
        FROM lista_spesa_associazioni a JOIN lista_spesa s ON s.id=a.id_lista_spesa
        JOIN menu_cene_piatti l ON l.id=a.id_menu_piatto JOIN menu_cene_settimanale m ON m.id=l.id_menu
        JOIN piatti p ON p.id_piatto=l.id_piatto AND p.id_famiglia=m.id_famiglia
        WHERE s.id_famiglia=? AND m.id_famiglia=? AND m.id=? ORDER BY a.id FOR UPDATE');
    $q->bind_param('iii',$family,$family,$menuId);$q->execute();$rows=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();return $rows;
}
function spesa_live_links(mysqli $db,int $family,int $menuId): array {
    $q=$db->prepare('SELECT l.id AS link_id,l.id_piatto,l.nome,l.tipo,l.ordine,m.week_start,m.giorno,m.pasto
        FROM menu_cene_piatti l JOIN menu_cene_settimanale m ON m.id=l.id_menu
        JOIN piatti p ON p.id_piatto=l.id_piatto AND p.id_famiglia=m.id_famiglia
        WHERE m.id_famiglia=? AND m.id=? ORDER BY l.tipo,l.ordine');
    $q->bind_param('ii',$family,$menuId);$q->execute();$rows=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();return $rows;
}
function spesa_same_dish(array $a,array $b): bool {
    return (int)$a['id_piatto']===(int)$b['id_piatto'] && $a['nome']===$b['nome'] && $a['tipo']===$b['tipo'];
}
function spesa_rebind_link(mysqli $db,int $family,int $association,array $target): void {
    // All target rows supplied by a family-scoped read. Reject conflicts instead of silently merging.
    $q=$db->prepare('UPDATE lista_spesa_associazioni a JOIN lista_spesa s ON s.id=a.id_lista_spesa
        SET a.id_menu_piatto=?,a.week_start=?,a.giorno=?,a.pasto=?,a.tipo=?,a.ordine=?,a.nome_piatto=?,a.id_piatto_snapshot=?,a.era_collegato=1
        WHERE a.id=? AND s.id_famiglia=?');
    $q->bind_param('issssisiii',$target['link_id'],$target['week_start'],$target['giorno'],$target['pasto'],$target['tipo'],$target['ordine'],$target['nome'],$target['id_piatto'],$association,$family);
    $q->execute();$q->close();
}
function spesa_keep_reordered_links(mysqli $db,int $family,int $menuId,array $oldAssociations,array $oldLinks): void {
    if(!$oldAssociations) return;
    $new=spesa_live_links($db,$family,$menuId);
    foreach($oldAssociations as $a) {
        $retained=array_values(array_filter($new,static fn($r)=>(int)$r['link_id']===(int)$a['link_id']));
        if($retained) continue;
        // Only a unique occurrence can safely move to another slot.
        $before=array_values(array_filter($oldLinks,static fn($r)=>spesa_same_dish($a,$r)));
        $after=array_values(array_filter($new,static fn($r)=>spesa_same_dish($a,$r)));
        if(count($before)===1 && count($after)===1) spesa_rebind_link($db,$family,(int)$a['association_id'],$after[0]);
    }
}

/** A forecast association becomes a live link when that exact occurrence is materialised. */
function spesa_attach_pending(mysqli $db,int $family,int $menuId): void {
    $q=$db->prepare('SELECT a.id AS association_id,a.id_lista_spesa,l.id AS link_id,l.id_piatto,l.nome,l.tipo,l.ordine,m.week_start,m.giorno,m.pasto
        FROM menu_cene_piatti l JOIN menu_cene_settimanale m ON m.id=l.id_menu
        JOIN piatti p ON p.id_piatto=l.id_piatto AND p.id_famiglia=m.id_famiglia
        JOIN lista_spesa_associazioni a ON a.week_start=m.week_start AND a.giorno=m.giorno AND a.pasto=m.pasto AND a.tipo=l.tipo AND a.ordine=l.ordine
            AND a.id_piatto_snapshot=l.id_piatto AND BINARY a.nome_piatto=BINARY l.nome AND a.id_menu_piatto IS NULL AND a.era_collegato=0
        JOIN lista_spesa s ON s.id=a.id_lista_spesa AND s.id_famiglia=m.id_famiglia
        WHERE m.id_famiglia=? AND m.id=? FOR UPDATE');
    $q->bind_param('ii',$family,$menuId);$q->execute();$rows=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
    foreach($rows as $t){
        $check=$db->prepare('SELECT id FROM lista_spesa_associazioni WHERE id_lista_spesa=? AND id_menu_piatto=?');
        $check->bind_param('ii',$t['id_lista_spesa'],$t['link_id']);$check->execute();$exists=$check->get_result()->fetch_assoc();$check->close();
        if(!$exists)spesa_rebind_link($db,$family,(int)$t['association_id'],$t);
    }
}
