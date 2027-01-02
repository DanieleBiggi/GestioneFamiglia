<?php
require_once __DIR__.'/turni_google_pianificazione.php';
// Daily semantic snapshots, irrespective of Google event IDs. No Google writes.
function gf_tgv_ready(mysqli $db):bool {
    $q=$db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='turni_google_variazioni'");
    $row=$q->fetch_assoc();$q->free();
    return strtolower($row['ENGINE']??'')==='innodb';
}
function gf_tgv_snapshots(array $rows):array {
    $days=[];
    foreach($rows as $r){
        $a=$r['ora_inizio'];$b=$r['ora_fine'];
        if($a==='00:00:00')$a=$r['default_start']??$a;
        if($b==='00:00:00')$b=$r['default_end']??$b;
        $days[$r['data']][]=['id_tipo'=>(int)$r['id_tipo'],'ora_inizio'=>$a,'ora_fine'=>$b];
    }
    foreach($days as &$shifts)usort($shifts,fn($a,$b)=>[$a['id_tipo'],$a['ora_inizio'],$a['ora_fine']]<=>[$b['id_tipo'],$b['ora_inizio'],$b['ora_fine']]);
    unset($shifts);ksort($days);return $days;
}
function gf_tgv_diff(array $local,array $remote,string $from,string $to,array $ordinaryIds):array {
    // A window may have been synced long before its monthly roster is published.
    $planned=array_fill_keys(gf_tgp_planned_months($local,$ordinaryIds),true);
    $before=gf_tgv_snapshots($local);$after=gf_tgv_snapshots($remote);
    $days=array_unique(array_merge(array_keys($before),array_keys($after)));sort($days);
    $changes=[];
    foreach($days as $d){
        if($d<$from||$d>$to||!isset($planned[substr($d,0,7)]))continue;
        $old=$before[$d]??[];$new=$after[$d]??[];
        if($old===$new)continue;
        $changes[]=['giorno'=>$d,'tipo_variazione'=>!$old?'inserimento':(!$new?'cancellazione':'modifica'),'prima'=>$old,'dopo'=>$new];
    }
    return $changes;
}
function gf_tgv_record(mysqli $db,int $family,array $changes):void {
    if(!$changes||!gf_tgv_ready($db))return;
    $q=$db->prepare('INSERT INTO turni_google_variazioni (id_famiglia,giorno,tipo_variazione,dati_precedenti,dati_nuovi,rilevato_il) VALUES (?,?,?,?,?,UTC_TIMESTAMP())');
    foreach($changes as $c){
        $day=$c['giorno'];$type=$c['tipo_variazione'];$old=json_encode($c['prima'],JSON_THROW_ON_ERROR);$new=json_encode($c['dopo'],JSON_THROW_ON_ERROR);
        $q->bind_param('issss',$family,$day,$type,$old,$new);$q->execute();
    }
    $q->close();
}
function gf_tgv_read(mysqli $db,int $family,string $from,string $to,bool $unread=false):array {
    if(!gf_tgv_ready($db))return [];
    $sql='SELECT id,giorno,tipo_variazione,dati_precedenti,dati_nuovi,rilevato_il,letto_il FROM turni_google_variazioni WHERE id_famiglia=? AND giorno BETWEEN ? AND ?'.($unread?' AND letto_il IS NULL':'').' ORDER BY giorno,id DESC';
    $q=$db->prepare($sql);$q->bind_param('iss',$family,$from,$to);$q->execute();$rows=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
    if(!$rows)return [];
    $types=array_column($db->query('SELECT id,descrizione FROM turni_tipi')->fetch_all(MYSQLI_ASSOC),'descrizione','id');
    foreach($rows as &$row){
        foreach(['prima'=>'dati_precedenti','dopo'=>'dati_nuovi'] as $key=>$field){
            $row[$key]=json_decode($row[$field],true,512,JSON_THROW_ON_ERROR);
            foreach($row[$key] as &$shift)$shift['descrizione']=$types[$shift['id_tipo']]??('Tipo '.$shift['id_tipo']);
            unset($shift);unset($row[$field]);
        }
    }
    unset($row);return $rows;
}
function gf_tgv_ack(mysqli $db,int $family,int $id):bool {
    if(!gf_tgv_ready($db))return false;
    $q=$db->prepare('UPDATE turni_google_variazioni SET letto_il=COALESCE(letto_il,UTC_TIMESTAMP()) WHERE id_famiglia=? AND id=?');
    $q->bind_param('ii',$family,$id);$q->execute();$affected=$q->affected_rows;$q->close();
    if($affected)return true;
    $q=$db->prepare('SELECT id FROM turni_google_variazioni WHERE id_famiglia=? AND id=?');
    $q->bind_param('ii',$family,$id);$q->execute();$exists=(bool)$q->get_result()->fetch_assoc();$q->close();return $exists;
}
