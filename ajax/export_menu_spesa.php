<?php
header('Content-Type: application/json; charset=utf-8');
include '../includes/session_check.php';
include '../includes/db.php';
require_once '../includes/permissions.php';
require_once '../includes/menu_cene_settimanale.php';
require_once '../includes/spesa_relazionale.php';
$conn->set_charset('utf8mb4');
$idFamiglia = (int)($_SESSION['id_famiglia_gestione'] ?? 0);
if ($idFamiglia <= 0 || !has_permission($conn, 'page:menu_cene.php', 'view')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Accesso negato']);
    exit;
}
$week = $_GET['week_start'] ?? '';
$date = is_string($week) ? DateTimeImmutable::createFromFormat('!Y-m-d', $week) : false;
if (!$date || $date->format('Y-m-d') !== $week || $date->format('N') !== '1') {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Settimana non valida']);
    exit;
}
$conn->begin_transaction();
try {
    $all=($_GET['pasti']??null)==='tutti';
    $stmt=$conn->prepare("SELECT id,giorno,pasto,piatto FROM menu_cene_settimanale WHERE id_famiglia=? AND week_start=? ORDER BY id");
    $stmt->bind_param('is', $idFamiglia, $week);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $menu=[];$recipes=[];$missing=[];
    foreach($rows as $row){
        $day=gf_menu_normalize_day((string)$row['giorno']);
        if(!$all&&($row['pasto']!=='cena'||!in_array($day,GF_MENU_DAYS,true)))continue;
        $links=menu_week_links($conn,$idFamiglia,(int)$row['id']);
        unset($row['id']);
        if(!$all)unset($row['pasto']);
        $match=menu_week_match_recipes($conn,$idFamiglia,[$row],[$row['giorno']=>$links]);
        foreach($match['ricette'] as $r)$recipes[$r['id']]=$r;
        foreach($match['non_associati'] as $m)$missing[]=$all?$m+['pasto'=>$row['pasto']]:$m;
        $menu[]=$row;
    }
    $rows=$menu;
    $matches=['ricette'=>array_values($recipes),'non_associati'=>$missing];
    $targets=spesa_targets($conn,$idFamiglia,$week);
    if(!$all)$targets=array_values(array_filter($targets,static fn($t)=>$t['pasto']==='cena'&&in_array($t['giorno'],GF_MENU_DAYS,true)));
    $conn->commit();
    echo json_encode(['success' => true, 'week_start' => $week, 'menu' => $rows, 'targets'=>$targets] + $matches, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    $conn->rollback();
    error_log('Esportazione menù: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Impossibile esportare il menù']);
}
