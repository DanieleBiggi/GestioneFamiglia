<?php
require_once __DIR__.'/menu_cene_relazionale.php';

function mc_query(mysqli $db,string $sql,string $types,...$values): array {
    $q=$db->prepare($sql);
    $q->bind_param($types,...$values);
    $q->execute();
    $result=$q->get_result();
    $rows=$result?$result->fetch_all(MYSQLI_ASSOC):[['insert_id'=>(int)$q->insert_id]];
    $q->close();
    return $rows;
}
function mc_catalog(mysqli $db,int $family): array {
    return [
        'piatti'=>mc_query($db,'SELECT p.id_piatto,p.nome,p.id_ricetta,p.attivo,EXISTS(SELECT 1 FROM menu_cene_master_piatti mp JOIN menu_cene_master m ON m.id_master=mp.id_master WHERE mp.id_piatto=p.id_piatto AND m.id_famiglia=p.id_famiglia AND m.attivo=1) AS nel_master FROM piatti p WHERE p.id_famiglia=? ORDER BY p.nome,p.id_piatto','i',$family),
        'ricette'=>mc_query($db,'SELECT id_ricetta,codice,nome,istruzioni,attiva FROM ricette WHERE id_famiglia=? ORDER BY nome,id_ricetta','i',$family)
    ];
}
function mc_text($val,int $max,bool $required=true): string {
    if(!is_string($val) || ($required && trim($val)==='') || mb_strlen(trim($val),'UTF-8')>$max)
        throw new InvalidArgumentException('Testo obbligatorio o troppo lungo');
    return trim($val);
}
function mc_hash(int $family,array $plan): string {
    return hash('sha256',json_encode([$family,$plan],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}
function mc_plan(mysqli $db,int $family,array $body): array {
    if(menu_rel_read($db,$family)===null) throw new InvalidArgumentException('Attivare prima il master relazionale');
    $resource=$body['risorsa']??null; $action=$body['azione']??null;
    if(!in_array($resource,['piatto','ricetta'],true)||!in_array($action,['crea','modifica','archivia','riattiva'],true))
        throw new InvalidArgumentException('Risorsa o azione non valida');
    $dish=$resource==='piatto'; $key=$dish?'id_piatto':'id_ricetta'; $active=$dish?'attivo':'attiva';
    $snapshot=mc_catalog($db,$family); $rows=array_column($snapshot[$dish?'piatti':'ricette'],null,$key);
    $id=$body['id']??null;
    if($action==='crea') {
        if($id!==null) throw new InvalidArgumentException('ID non ammesso per creazione');
        $before=null; $after=['nome'=>'',$active=>1];
        if($dish) $after['id_ricetta']=null; else $after['istruzioni']='';
    } else {
        if(!is_int($id)||!isset($rows[$id])) throw new InvalidArgumentException('Elemento non trovato nella famiglia');
        $before=$rows[$id]; $after=$before;
    }
    $fields=$body['campi']??[];
    if(!is_array($fields)||array_diff(array_keys($fields),$dish?['nome','id_ricetta']:['nome','istruzioni']))
        throw new InvalidArgumentException('Campi non validi');
    if(in_array($action,['archivia','riattiva'],true)) {
        if($fields) throw new InvalidArgumentException('Campi non ammessi');
        $after[$active]=$action==='riattiva'?1:0;
    } else {
        if(array_key_exists('nome',$fields)) $after['nome']=mc_text($fields['nome'],$dish?500:150);
        if($after['nome']==='') throw new InvalidArgumentException('Nome obbligatorio');
        if($dish && preg_match('/[+;\r\n]/u',$after['nome'])) throw new InvalidArgumentException('Inserire un solo piatto per nome');
        if($dish && array_key_exists('id_ricetta',$fields)) {
            $rid=$fields['id_ricetta']; $recipes=array_column($snapshot['ricette'],null,'id_ricetta');
            if($rid!==null && (!is_int($rid)||!isset($recipes[$rid])||!(int)$recipes[$rid]['attiva']))
                throw new InvalidArgumentException('Ricetta attiva non presente nella famiglia');
            $after['id_ricetta']=$rid;
        }
        if(!$dish && array_key_exists('istruzioni',$fields)) $after['istruzioni']=mc_text($fields['istruzioni'],3000,false);
    }
    if($dish) {
        if($before && (int)$before['nel_master'] && ($after['nome']!==$before['nome']||!(int)$after['attivo']))
            throw new InvalidArgumentException('Piatto nel master attivo: sostituirlo nel master prima di rinominare o archiviare');
        foreach($rows as $otherId=>$row) if((int)$otherId!==$id && food_config_norm($row['nome'])===food_config_norm($after['nome']))
            throw new InvalidArgumentException('Nome già presente nel catalogo, anche se archiviato');
    }
    if(!$dish) foreach($rows as $otherId=>$row) if((int)$otherId!==$id && food_config_norm($row['nome'])===food_config_norm($after['nome']))
        throw new InvalidArgumentException('Nome ricetta già presente');
    return ['risorsa'=>$resource,'azione'=>$action,'prima'=>$before,'dopo'=>$after,'catalogo_hash'=>mc_hash($family,$snapshot)];
}
function mc_apply(mysqli $db,int $family,array $plan): int {
    $a=$plan['dopo']; $b=$plan['prima']; $name=$a['nome'];
    if($plan['risorsa']==='piatto') {
        $hash=hash('sha256',food_config_norm($name)); $rid=$a['id_ricetta']; $active=(int)$a['attivo'];
        if(!$b) {
            $insert=mc_query($db,'INSERT INTO piatti(id_famiglia,nome,nome_hash,id_ricetta,attivo) VALUES(?,?,?,?,?)','issii',$family,$name,$hash,$rid,$active);
            return $insert[0]['insert_id'];
        }
        $id=(int)$b['id_piatto'];
        mc_query($db,'UPDATE piatti SET nome=?,nome_hash=?,id_ricetta=?,attivo=? WHERE id_famiglia=? AND id_piatto=?','ssiiii',$name,$hash,$rid,$active,$family,$id);
    } else {
        $instructions=$a['istruzioni']; $active=(int)$a['attiva'];
        if(!$b) {
            $code='ricetta-'.bin2hex(random_bytes(16));
            $insert=mc_query($db,'INSERT INTO ricette(id_famiglia,codice,nome,istruzioni,attiva) VALUES(?,?,?,?,?)','isssi',$family,$code,$name,$instructions,$active);
            return $insert[0]['insert_id'];
        }
        $id=(int)$b['id_ricetta'];
        mc_query($db,'UPDATE ricette SET nome=?,istruzioni=?,attiva=? WHERE id_famiglia=? AND id_ricetta=?','ssiii',$name,$instructions,$active,$family,$id);
    }
    return $id;
}
