<?php
header('Content-Type: application/json');
include '../includes/session_check.php';
include '../includes/db.php';
include '../includes/permissions.php';
if (!has_permission($conn, 'table:turni_calendario', 'update')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Accesso negato']);
    exit;
}
$data = json_decode(file_get_contents('php://input'), true);
$id = isset($data['id']) ? (int)$data['id'] : 0;
$date = $data['date'] ?? null;
$idTipo = isset($data['id_tipo']) ? (int)$data['id_tipo'] : null;
$oraInizio = $data['ora_inizio'] ?? null;
$oraFine = $data['ora_fine'] ?? null;
$idBambini = $data['id_utenti_bambini'] ?? '';
$note = $data['note'] ?? '';
$idFamiglia = $_SESSION['id_famiglia_gestione'] ?? 0;

require_once __DIR__.'/../includes/turni_google_config.php';
if (gf_turni_google_enabled((int)$idFamiglia)) {
    $uid=(int)($_SESSION['utente_id']??0);
    $token=(string)($_SERVER['HTTP_X_CSRF_TOKEN']??'');
    $member=$conn->prepare('SELECT id_u2f FROM utenti2famiglie WHERE id_famiglia=? AND id_utente=?');
    $member->bind_param('ii',$idFamiglia,$uid);$member->execute();$allowed=(bool)$member->get_result()->fetch_assoc();$member->close();
    if(!$allowed||empty($_SESSION['turni_google_csrf'])||!hash_equals($_SESSION['turni_google_csrf'],$token)){http_response_code(403);echo json_encode(['success'=>false,'error'=>'Accesso negato']);exit;}
    if($id<=0){http_response_code(409);echo json_encode(['success'=>false,'error'=>'Turni gestiti da Google Calendar']);exit;}
    // Work date, type and times cannot be changed locally. Preserve local-only metadata.
    $stmt=$conn->prepare('UPDATE turni_calendario SET id_utenti_bambini=?,note=? WHERE id=? AND id_famiglia=?');
    $stmt->bind_param('ssii',$idBambini,$note,$id,$idFamiglia);
    $success=$stmt->execute();$stmt->close();
    echo json_encode(['success'=>$success]);exit;
}
if ($id > 0) {
    if (!$idFamiglia || !$idTipo || !$oraInizio || !$oraFine) {
        echo json_encode(['success' => false]);
        exit;
    }
    $q=$conn->prepare("SELECT t.id_tipo, COALESCE(NULLIF(t.ora_inizio,'00:00:00'),tp.ora_inizio) AS ora_inizio, COALESCE(NULLIF(t.ora_fine,'00:00:00'),tp.ora_fine) AS ora_fine FROM turni_calendario t JOIN turni_tipi tp ON tp.id=t.id_tipo WHERE t.id=? AND t.id_famiglia=?");
    $q->bind_param('ii',$id,$idFamiglia);$q->execute();$old=$q->get_result()->fetch_assoc();$q->close();
    if(!$old){http_response_code(404);echo json_encode(['success'=>false,'error'=>'Turno non disponibile']);exit;}
    if((int)$old['id_tipo']!==$idTipo&&substr($oraInizio,0,5)===substr((string)$old['ora_inizio'],0,5)&&substr($oraFine,0,5)===substr((string)$old['ora_fine'],0,5)){
        $q=$conn->prepare('SELECT ora_inizio,ora_fine FROM turni_tipi WHERE id=? AND attivo=1');
        $q->bind_param('i',$idTipo);$q->execute();$defaults=$q->get_result()->fetch_assoc();$q->close();
        if(!$defaults){http_response_code(422);echo json_encode(['success'=>false,'error'=>'Tipo turno non valido']);exit;}
        $oraInizio=$defaults['ora_inizio'];$oraFine=$defaults['ora_fine'];
    }
    $stmt = $conn->prepare('UPDATE turni_calendario SET id_tipo = ?, ora_inizio = ?, ora_fine = ?, id_utenti_bambini = ?, note = ? WHERE id = ? AND id_famiglia = ?');
    $stmt->bind_param('issssii', $idTipo, $oraInizio, $oraFine, $idBambini, $note, $id, $idFamiglia);
    $success = $stmt->execute();
    $stmt->close();
} else {
    if (!$date || !$idFamiglia) {
        echo json_encode(['success' => false]);
        exit;
    }
    if ($idTipo) {
        $stmt = $conn->prepare('INSERT INTO turni_calendario (id_famiglia, data, id_tipo) VALUES (?,?,?)');
        $stmt->bind_param('isi', $idFamiglia, $date, $idTipo);
        $success = $stmt->execute();
        $stmt->close();
    } else {
        $stmt = $conn->prepare('DELETE FROM turni_calendario WHERE id_famiglia = ? AND data = ?');
        $stmt->bind_param('is', $idFamiglia, $date);
        $success = $stmt->execute();
        $stmt->close();
    }
}

echo json_encode(['success' => $success]);
