<?php
require_once __DIR__.'/menu_cene_settimanale.php';
require_once __DIR__.'/../api/v1/menu_cene_edit_helper.php';

function menu_breakfast_empty(): array {
    $out=[];
    foreach(['Estivo','Invernale'] as $season) for($week=1;$week<=4;$week++)
        foreach(GF_MENU_ALL_DAYS as $day) $out[$season][$week][$day]=['cena'=>'','contorno'=>''];
    return $out;
}
/** Same cycle/season as dinners, but independent contents. No default breakfasts. */
function menu_breakfast_read(mysqli $db,int $family): array {
    $dinner=menu_cene_effective_config($db,$family);
    $q=$db->prepare('SELECT stagioni_json FROM menu_colazioni_master WHERE id_famiglia=?');
    $q->bind_param('i',$family);$q->execute();$row=$q->get_result()->fetch_assoc();$q->close();
    $seasons=$row?json_decode($row['stagioni_json'],true,64,JSON_THROW_ON_ERROR):menu_breakfast_empty();
    return ['version'=>1,'pasto'=>'colazione',
        'ciclo'=>$dinner['ciclo']??['settimane'=>4,'data_riferimento'=>'2026-09-14','settimana_riferimento'=>2],
        'stagioni'=>$seasons];
}
function menu_breakfast_validate(array $seasons): array {
    $out=menu_breakfast_empty();
    if(count($seasons)!==2)throw new InvalidArgumentException('Specificare entrambe le stagioni');
    foreach($out as $season=>&$weeks){
        if(!is_array($seasons[$season]??null)||count($seasons[$season])!==4)throw new InvalidArgumentException('Servono quattro settimane per stagione');
        foreach($weeks as $week=>&$days){
            if(!is_array($seasons[$season][$week]??null)||count($seasons[$season][$week])!==7)throw new InvalidArgumentException('Servono sette giorni per settimana');
            foreach($days as $day=>&$parts){
                $input=$seasons[$season][$week][$day]??null;
                if(!is_array($input)||count($input)!==2)throw new InvalidArgumentException('Pasto non valido');
                foreach($parts as $key=>&$value){
                    $text=$input[$key]??null;
                    if(!is_string($text)||mb_strlen($text,'UTF-8')>500||str_contains($text,"\n")||str_contains($text,"\r"))throw new InvalidArgumentException('Testo pasto non valido (massimo 500 caratteri per parte, una riga)');
                    $value=trim($text);
                }
                unset($value);
                // Keep the first line meaningful even if only an accompaniment exists.
                if($parts['cena']===''&&$parts['contorno']!=='')throw new InvalidArgumentException('Indicare prima la colazione principale');
            }
            unset($parts);
        }
        unset($days);
    }
    unset($weeks);
    return $out;
}
/** Caller must hold family lock and transaction. */
function menu_breakfast_save(mysqli $db,int $family,array $seasons): void {
    $json=json_encode(menu_breakfast_validate($seasons),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $q=$db->prepare('INSERT INTO menu_colazioni_master(id_famiglia,stagioni_json) VALUES(?,?) ON DUPLICATE KEY UPDATE stagioni_json=VALUES(stagioni_json)');
    $q->bind_param('is',$family,$json);$q->execute();$q->close();
}
/** The master is text-based; link only an exact, unambiguous active catalog name. */
function menu_breakfast_catalog_links(array $parts,array $catalog): array {
    $byName=[];
    foreach($catalog as $item)$byName[food_config_norm($item['nome'])][]=$item;
    $out=[];
    foreach(['cena'=>'principale','contorno'=>'contorno'] as $field=>$type)
        foreach(menu_rel_parts($parts[$field]) as $order=>$name){
            $matches=$byName[food_config_norm($name)]??[];
            if(count($matches)===1&&mb_strlen($name,'UTF-8')<=255)
                $out[]=menu_week_link((int)$matches[0]['id_piatto'],$name,$type,$order);
        }
    return $out;
}
/** Preview only. Caller holds the family lock for both read and confirmation. */
function menu_breakfast_generation(mysqli $db,int $family,DateTimeImmutable $start): array {
    $config=menu_breakfast_read($db,$family);
    $week=$start->format('Y-m-d');
    $season=menu_cene_season($start);$cycle=menu_cene_cycle_week($start,$config);
    $days=$config['stagioni'][$season][$cycle];$catalog=menu_week_catalog($db,$family);
    $q=$db->prepare("SELECT id,giorno,piatto FROM menu_cene_settimanale WHERE id_famiglia=? AND week_start=? AND pasto='colazione' ORDER BY id");
    $q->bind_param('is',$family,$week);$q->execute();$saved=[];
    foreach($q->get_result()->fetch_all(MYSQLI_ASSOC) as $row){
        $day=gf_menu_normalize_day($row['giorno']);if($day!==null)$saved[$day]=$row;
    }
    $q->close();
    $missing=[];$preserved=[];$empty=[];
    foreach(GF_MENU_ALL_DAYS as $day){
        if(isset($saved[$day])){$preserved[]=$day;continue;}
        $dish=gf_menu_format($days[$day]);
        if($dish===''){$empty[]=$day;continue;}
        $missing[]=['giorno'=>$day,'piatto'=>$dish,'collegamenti'=>menu_breakfast_catalog_links($days[$day],$catalog)];
    }
    $hash=gf_menu_hash(['genera_colazioni',$family,$week,$config,$saved,$missing]);
    return ['ambito'=>'settimana','week_start'=>$week,'pasto'=>'colazione','stagione'=>$season,'settimana_ciclo'=>$cycle,
        'generazione'=>true,'giorni_da_generare'=>$missing,'giorni_conservati'=>$preserved,'giorni_non_configurati'=>$empty,
        'da_salvare'=>count($missing)>0,'modificato'=>count($missing)>0,'modifiche'=>[],'expected_hash'=>$hash,
        'avviso_spesa'=>'Non modifica prodotti o quantità. Le colazioni previste sono visibili in sola lettura; i riferimenti esatti vengono collegati al salvataggio.'];
}
/** Enrich unsaved optional slots with forecasts, without writing any row. */
function menu_breakfast_forecast_slots(mysqli $db,int $family,DateTimeImmutable $start,array $slots): array {
    $missing=array_column(menu_breakfast_generation($db,$family,$start)['giorni_da_generare'],null,'giorno');
    foreach($slots as &$item){
        if($item['pasto']!=='colazione'||$item['origine']!=='non_pianificato'||!isset($missing[$item['giorno']]))continue;
        $forecast=$missing[$item['giorno']];
        $item['piatto']=$forecast['piatto'];$item['collegamenti']=$forecast['collegamenti'];$item['origine']='previsto_master';
    }
    unset($item);
    return $slots;
}
function menu_breakfast_generate(mysqli $db,int $family,array $report): array {
    $week=$report['week_start'];$ids=[];
    $q=$db->prepare("INSERT INTO menu_cene_settimanale(id_famiglia,week_start,giorno,pasto,piatto) VALUES(?,?,?,'colazione',?)");
    foreach($report['giorni_da_generare'] as $item){
        $day=$item['giorno'];$dish=$item['piatto'];
        $q->bind_param('isss',$family,$week,$day,$dish);$q->execute();
        menu_week_write_links($db,$family,(int)$db->insert_id,$item['collegamenti']);$ids[]=$day;
    }
    $q->close();
    return $ids;
}

