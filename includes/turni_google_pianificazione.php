<?php
// Shared monthly-roster evidence for coverage and change detection.
// Resolve ordinary shift IDs from the active catalogue, never from family-specific IDs.
function gf_tgp_ordinary_ids(array $types):array {
    $ordinary=[];
    foreach($types as $t)if(in_array(strtolower(trim((string)$t['descrizione'])),['matt','mattina','mattino','pome','pomeriggio','notte'],true))
        $ordinary[]=(int)$t['id'];
    return array_values(array_unique($ordinary));
}
function gf_tgp_clock($value):?int {
    if($value==='24:00'||$value==='24:00:00')return 86400;
    if(!is_string($value)||!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])(?::([0-5][0-9]))?$/D',$value,$m))return null;
    return (int)$m[1]*3600+(int)$m[2]*60+(int)($m[3]??0);
}
function gf_tgp_planned_months(array $rows,array $ordinaryIds):array {
    $months=[];
    foreach($rows as $r){
        if(!in_array((int)$r['id_tipo'],$ordinaryIds,true))continue;
        $a=$r['ora_inizio']??null;$b=$r['ora_fine']??null;
        if($a==='00:00:00')$a=$r['default_start']??$a;
        if($b==='00:00:00')$b=$r['default_end']??$b;
        $start=gf_tgp_clock($a);$end=gf_tgp_clock($b);
        if($start===null||$end===null||$start===86400||$start===$end)continue;
        $months[substr($r['data'],0,7)]=true;
    }
    $months=array_keys($months);sort($months);return $months;
}
