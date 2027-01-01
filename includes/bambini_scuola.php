<?php
declare(strict_types=1);
function gf_bs_state(mysqli $db,int $family):array {
    $q=$db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bambini_orari_scuola'");
    $ready=$q->num_rows===1;
    return ['scuola_configurabile'=>$ready,'orari_scuola'=>$ready?gf_b_rows($db,'SELECT id,id_bambino,dal,al,giorni_mask,minuto_inizio,minuto_fine,custodia_inizio,custodia_fine FROM bambini_orari_scuola WHERE id_famiglia=? ORDER BY dal,id','i',$family):[]];
}
function gf_bs_normalize(array $p,array $state):?array {
    $action=$p['azione']??null;
    if(!in_array($action,['crea_orario_scuola','elimina_orario_scuola'],true))return null;
    if(empty($state['scuola_configurabile']))throw new InvalidArgumentException('Applicare prima la migrazione orari scolastici');
    $days=gf_b_days($p['dal']??null,$p['al']??null);$from=$days[0];$to=end($days);
    if($action==='elimina_orario_scuola'){
        $id=gf_b_id($p['id']??null);
        foreach($state['orari_scuola'] as $old)if((int)$old['id']===$id&&$from<=$old['dal']&&$to>=$old['al'])return [['tipo'=>'orari_scuola','id'=>$id]];
        throw new InvalidArgumentException('Orario non disponibile: anteprima deve comprendere tutta la validità');
    }
    $validFrom=gf_b_date($p['validita_dal']??$from);$validTo=gf_b_date($p['validita_al']??$to);
    gf_b_days($validFrom,$validTo);
    if($validFrom<$from||$validTo>$to)throw new InvalidArgumentException('Anteprima deve comprendere tutta la validità');
    $child=gf_b_id($p['id_bambino']??null);
    gf_b_children($state,['bambini'=>[$child]]);
    [$start,$end]=gf_b_range(['inizio'=>$p['inizio']??null,'fine'=>$p['fine']??null]);
    // No implicit school times; the care window is explicitly bounded.
    if(!isset($p['inizio'],$p['fine'],$p['custodia_inizio'],$p['custodia_fine']))throw new InvalidArgumentException('Specificare orari scuola e custodia');
    [$careStart,$careEnd]=gf_b_range(['inizio'=>$p['custodia_inizio'],'fine'=>$p['custodia_fine']]);
    if($careStart>$start||$careEnd<$end||($careStart===$start&&$careEnd===$end))throw new InvalidArgumentException('La fascia da verificare deve includere la scuola e almeno un intervallo esterno');
    $week=$p['giorni_settimana']??null;if(!is_array($week)||!$week)throw new InvalidArgumentException('Selezionare i giorni scolastici');
    $mask=0;foreach($week as $w){if(!is_int($w)||$w<1||$w>5)throw new InvalidArgumentException('Giorni scolastici: lunedì-venerdì');$mask|=1<<($w-1);}
    $op=['tipo'=>'orario_scuola','id_bambino'=>$child,'dal'=>$validFrom,'al'=>$validTo,'giorni_mask'=>$mask,'minuto_inizio'=>$start,'minuto_fine'=>$end,'custodia_inizio'=>$careStart,'custodia_fine'=>$careEnd];
    $ops=[];$replace=null;
    if(isset($p['sostituisci_id'])){
        $replace=gf_b_id($p['sostituisci_id']);
        foreach($state['orari_scuola'] as $old)if((int)$old['id']===$replace&&(int)$old['id_bambino']===$child&&$from<=$old['dal']&&$to>=$old['al'])$ops[]=['tipo'=>'orari_scuola','id'=>$replace];
        if(!$ops)throw new InvalidArgumentException('Orario da sostituire non disponibile nella famiglia o nel periodo');
    }
    foreach($state['orari_scuola'] as $old){
        if($replace!==null&&(int)$old['id']===$replace)continue;
        if((int)$old['id_bambino']!==$child||$old['dal']>$validTo||$old['al']<$validFrom||!((int)$old['giorni_mask']&$mask))continue;
        $same=true;foreach($op as $k=>$v)if($k!=='tipo'&&(string)$old[$k]!== (string)$v)$same=false;
        if($same)return $ops;
        throw new InvalidArgumentException('Orario scolastico sovrapposto: rimuovere esplicitamente la configurazione precedente');
    }
    $ops[]=$op;return $ops;
}
function gf_bs_day(array $state,string $day,array $closures):array {
    $school=[];$care=[];$weekday=(int)(new DateTimeImmutable($day))->format('N');
    if($weekday>5)return ['scuola'=>$school,'custodia'=>$care];
    foreach($state['orari_scuola']??[] as $r){
        if($r['dal']>$day||$r['al']<$day||!((int)$r['giorni_mask']&(1<<($weekday-1))))continue;
        $child=(int)$r['id_bambino'];
        $attendance=gf_b_subtract([[(int)$r['minuto_inizio'],(int)$r['minuto_fine']]],$closures[$child]??[]);
        foreach($attendance as $range)$school[$child][]=$range;
        foreach(gf_b_subtract([[(int)$r['custodia_inizio'],(int)$r['custodia_fine']]],$attendance) as $range)$care[$child][]=$range;
    }
    return ['scuola'=>$school,'custodia'=>$care];
}
