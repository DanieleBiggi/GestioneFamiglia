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
    $stmt = $conn->prepare('SELECT id, giorno, piatto FROM menu_cene_settimanale WHERE id_famiglia = ? AND week_start = ?');
    $stmt->bind_param('is', $idFamiglia, $week);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $links=[];
    foreach ($rows as &$row) {
        $links[$row['giorno']]=menu_week_links($conn,$idFamiglia,(int)$row['id']);
        unset($row['id']);
    }
    unset($row);
    $matches = menu_week_match_recipes($conn,$idFamiglia,$rows,$links);
    $targets=spesa_targets($conn,$idFamiglia,$week);
    $conn->commit();
    echo json_encode(['success' => true, 'week_start' => $week, 'menu' => $rows, 'targets'=>$targets] + $matches, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    $conn->rollback();
    error_log('Esportazione menù: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Impossibile esportare il menù']);
}
