<?php
header('Content-Type: application/json');
include '../includes/session_check.php';
include '../includes/db.php';
require_once '../includes/permissions.php';
require_once '../includes/menu_cene_settimanale.php';
require_once '../api/v1/menu_cene_edit_helper.php';
$conn->set_charset('utf8mb4');

if (!has_permission($conn, 'ajax:update_menu_cena', 'update')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Accesso negato']);
    exit;
}

$id = (int)($_POST['id'] ?? 0);
$raw = $_POST['piatto'] ?? '';
$piatto = is_string($raw) ? $raw : '';
$idFamiglia = $_SESSION['id_famiglia_gestione'] ?? 0;

if (!$idFamiglia || !is_string($raw) || $id<0) {
    echo json_encode(['success' => false, 'error' => 'Dati non validi']);
    exit;
}

$noteProvided = array_key_exists('note', $_POST);
$note = $_POST['note'] ?? '';
if ($noteProvided && (!is_string($note) || mb_strlen(trim($note), 'UTF-8') > 1000)) {
    http_response_code(422);
    echo json_encode(['success'=>false,'error'=>'Nota non valida (massimo 1000 caratteri)']);
    exit;
}
$note = $noteProvided ? trim($note) : '';
$conn->begin_transaction();
try {
    menu_rel_lock_family($conn, $idFamiglia);
    $notesEnabled = menu_week_has_notes($conn);
    if ($noteProvided && !$notesEnabled) {
        $conn->rollback(); http_response_code(409);
        echo json_encode(['success'=>false,'error'=>'Aggiornamento database necessario per le note']); exit;
    }
    $noteColumn = $notesEnabled ? 'note' : 'NULL AS note';
    $revision = $_POST['revision'] ?? null;
    if (!$id) {
        $week=$_POST['week_start']??null;$day=$_POST['giorno_slot']??null;$meal=$_POST['pasto']??null;
        $date=is_string($week)?DateTimeImmutable::createFromFormat('!Y-m-d',$week):false;
        if(!$date||$date->format('Y-m-d')!==$week||$date->format('N')!=='1'||
            !in_array($day,GF_MENU_ALL_DAYS,true)||!in_array($meal,GF_MENU_MEALS,true)||
            ($meal==='cena'&&in_array($day,GF_MENU_DAYS,true))||$revision!=='nuovo')
            throw new InvalidArgumentException('Pasto non valido');
        $q=$conn->prepare('SELECT id FROM menu_cene_settimanale WHERE id_famiglia=? AND week_start=? AND giorno=? AND pasto=? FOR UPDATE');
        $q->bind_param('isss',$idFamiglia,$week,$day,$meal);$q->execute();$exists=$q->get_result()->fetch_assoc();$q->close();
        if($exists){$conn->rollback();http_response_code(409);echo json_encode(['success'=>false,'error'=>'Pasto già modificato: ricarica la settimana']);exit;}
        if(trim($piatto)===''&&$note===''){$conn->rollback();echo json_encode(['success'=>true]);exit;}
        $q=$conn->prepare("INSERT INTO menu_cene_settimanale(id_famiglia,week_start,giorno,pasto,piatto) VALUES(?,?,?,?,'')");
        $q->bind_param('isss',$idFamiglia,$week,$day,$meal);$q->execute();$id=(int)$conn->insert_id;$q->close();
        $row=['piatto'=>'','note'=>''];$old=[];$revision=null;
    } else {
        $q = $conn->prepare("SELECT piatto, $noteColumn FROM menu_cene_settimanale WHERE id=? AND id_famiglia=? FOR UPDATE");
        $q->bind_param('ii',$id,$idFamiglia); $q->execute();
        $row=$q->get_result()->fetch_assoc(); $q->close();
        if (!$row) { $conn->rollback(); http_response_code(404); echo json_encode(['success'=>false,'error'=>'Pasto non trovato']); exit; }
        $old = menu_week_links($conn,$idFamiglia,$id);
    }
    if ($revision !== null && (!is_string($revision) || !hash_equals(menu_week_revision((string)$row['piatto'],$old,$row['note']),$revision))) {
        $conn->rollback(); http_response_code(409);
        echo json_encode(['success'=>false,'error'=>'Menù modificato: ricarica la settimana']); exit;
    }
    $catalogo = $_POST['catalogo'] ?? '[]';
    if (!is_string($catalogo)) throw new InvalidArgumentException('Catalogo non valido');
    $choices = json_decode($catalogo, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($choices)) throw new InvalidArgumentException('Selezioni non valide');
    if(($_POST['catalogo_completo']??null)==='1') {
        // The new editor specifies the exact linked occurrences, including retained
        // archived/renamed entries. A free-text occurrence never inherits an old ID.
        if(!array_is_list($choices)||count($choices)>100) throw new InvalidArgumentException('Catalogo non valido');
        $catalog=array_column(menu_week_catalog($conn,$idFamiglia),'nome','id_piatto');
        $parts=menu_week_text_parts($piatto); $links=[]; $seen=[];
        foreach($choices as $choice) {
            $cid=$choice['id_piatto']??null;$type=$choice['tipo']??null;$order=$choice['ordine']??null;$name=$choice['nome']??null;
            if(!is_int($cid)||!is_int($order)||$order<0||!is_string($name)||!in_array($type,['principale','contorno'],true))
                throw new InvalidArgumentException('Selezione non valida');
            $slot=$type.':'.$order;
            $actual=menu_rel_parts($parts[$type==='principale'?'cena':'contorno'])[$order]??null;
            if($actual!==$name||isset($seen[$slot])) throw new InvalidArgumentException('Posizione piatto non valida');
            $valid=isset($catalog[$cid])&&$catalog[$cid]===$name;
            foreach($old as $entry) if($entry['id_piatto']===$cid&&$entry['nome']===$name) $valid=true;
            if(!$valid) throw new InvalidArgumentException('Piatto non presente nel catalogo');
            $seen[$slot]=true;$links[]=menu_week_link($cid,$name,$type,$order);
        }
    } else {
        $selected = menu_week_selections($conn,$idFamiglia,$choices);
        $links = $piatto === (string)$row['piatto'] && !$selected ? $old :
            menu_week_reconcile(menu_week_text_parts($piatto),array_merge($selected,$old));
    }
    if ($noteProvided) {
        $stmt = $conn->prepare('UPDATE menu_cene_settimanale SET piatto = ?, note = ? WHERE id = ? AND id_famiglia = ?');
        $stmt->bind_param('ssii', $piatto, $note, $id, $idFamiglia);
    } else {
        $stmt = $conn->prepare('UPDATE menu_cene_settimanale SET piatto = ? WHERE id = ? AND id_famiglia = ?');
        $stmt->bind_param('sii', $piatto, $id, $idFamiglia);
    }
    $stmt->execute();
    $stmt->close();
    menu_week_write_links($conn,$idFamiglia,$id,$links);
    $conn->commit();
    echo json_encode(['success' => true]);
} catch (InvalidArgumentException | JsonException $e) {
    $conn->rollback(); http_response_code(422);
    echo json_encode(['success'=>false,'error'=>'Selezione catalogo non valida']);
} catch (Throwable $e) {
    $conn->rollback();
    error_log('Modifica cena: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Errore durante il salvataggio']);
}
