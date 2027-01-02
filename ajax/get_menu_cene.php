<?php
header('Content-Type: application/json');
include '../includes/session_check.php';
include '../includes/db.php';
require_once '../includes/permissions.php';
require_once '../includes/menu_cene_settimanale.php';
require_once '../api/v1/menu_cene_edit_helper.php';
require_once '../includes/menu_colazioni_master.php';
$conn->set_charset('utf8mb4');

if (!has_permission($conn, 'ajax:get_menu_cene', 'view')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Accesso negato']);
    exit;
}

$idFamiglia = $_SESSION['id_famiglia_gestione'] ?? 0;
if (!$idFamiglia) {
    echo json_encode(['success' => false, 'error' => 'Famiglia non selezionata']);
    exit;
}

function normalize_time(?string $time): ?string
{
    $time = trim($time ?? '');
    if ($time === '' || $time === '00:00:00') return null;
    if (preg_match('/^\d{2}:\d{2}$/', $time)) return $time . ':00';
    if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) return $time;
    return null;
}

function time_in_range(?string $time, string $from, string $to): bool
{
    return $time && $time >= $from && $time <= $to;
}

function italian_day_name(string $date): string
{
    $days = ['Lunedì', 'Martedì', 'Mercoledì', 'Giovedì', 'Venerdì', 'Sabato', 'Domenica'];
    return $days[(int)date('N', strtotime($date)) - 1] ?? '';
}

function build_turni(array $rows, array $windows): array
{
    $turni = [];
    foreach ($rows as $row) {
        $startTime = normalize_time($row['ora_inizio'] ?? null);
        $endTime = normalize_time($row['ora_fine'] ?? null);
        $startFrom = $windows['start_from'] ?? '18:00:00';
        $startTo = $windows['start_to'] ?? '22:00:00';
        $endFrom = $windows['end_from'] ?? $startFrom;
        $endTo = $windows['end_to'] ?? $startTo;
        if (!time_in_range($startTime, $startFrom, $startTo) && !time_in_range($endTime, $endFrom, $endTo)) continue;
        $turni[$row['data']][] = [
            'descrizione' => $row['descrizione'],
            'ora_inizio' => $startTime,
            'ora_fine' => $endTime,
            'giorno' => italian_day_name($row['data']),
            'data' => $row['data']
        ];
    }
    return $turni;
}

$days = ['Lunedì', 'Martedì', 'Mercoledì', 'Giovedì', 'Venerdì'];

// Settimana selezionata: accettiamo solo una data valida e la normalizziamo al lunedì.
$weekStartParam = trim($_GET['week_start'] ?? '');
$startOfWeek = menu_cene_week_start(new DateTimeImmutable('today'));
if ($weekStartParam !== '') {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $weekStartParam);
    if ($parsed !== false && $parsed->format('Y-m-d') === $weekStartParam) {
        $startOfWeek = menu_cene_week_start($parsed);
    }
}

$startCurrent = $startOfWeek->format('Y-m-d');
$endOfWeek = $startOfWeek->modify('+6 days');
$endCurrent = $endOfWeek->format('Y-m-d');
$currentWeekNumber = (int)$startOfWeek->format('W');
$nextWeekStart = $startOfWeek->modify('+1 week');
$nextWeekEnd = $nextWeekStart->modify('+6 days');
$startNext = $nextWeekStart->format('Y-m-d');
$endNext = $nextWeekEnd->format('Y-m-d');

$conn->begin_transaction();
try {
    // Serialize generation and master changes for this family.
    menu_rel_lock_family($conn, $idFamiglia);
    $planInfo = menu_cene_plan($startOfWeek, menu_cene_effective_config($conn, $idFamiglia));
    $masterLinks = menu_week_master_links($conn, $idFamiglia, $planInfo);
    // Carica esclusivamente il menu della settimana selezionata.
    $menu = [];
    $notesEnabled = menu_week_has_notes($conn);
    $noteColumn = $notesEnabled ? 'note' : 'NULL AS note';
    $stmt = $conn->prepare("SELECT id, giorno, piatto, $noteColumn FROM menu_cene_settimanale WHERE id_famiglia = ? AND week_start = ? AND pasto = 'cena' ORDER BY id ASC");
    $stmt->bind_param('is', $idFamiglia, $startCurrent);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $day = gf_menu_normalize_day((string)$row['giorno']);
        if (in_array($day,$days,true)) {
            // In caso di record storici duplicati, prevale il più recente.
            $menu[$day] = ['id' => (int)$row['id'], 'giorno' => $day, 'piatto' => $row['piatto'] ?? '', 'note' => $row['note'] ?? ''];
        }
    }
    $stmt->close();


    $generated = count($menu) === 0;
    $insert = $conn->prepare('INSERT INTO menu_cene_settimanale (id_famiglia, week_start, giorno, piatto) VALUES (?, ?, ?, ?)');
    foreach ($days as $day) {
        if (isset($menu[$day])) continue;
        $dish = menu_cene_format_dish($planInfo['giorni'][$day] ?? []);
        $insert->bind_param('isss', $idFamiglia, $startCurrent, $day, $dish);
        $insert->execute();
        $menuId = (int)$conn->insert_id;
        menu_week_write_links($conn, $idFamiglia, $menuId, $masterLinks[$day] ?? []);
        $menu[$day] = ['id' => $menuId, 'giorno' => $day, 'piatto' => $dish, 'note' => ''];
    }
    $insert->close();
    foreach ($menu as &$item) {
        $item['collegamenti'] = menu_week_links($conn, $idFamiglia, $item['id']);
        $item['revision'] = menu_week_revision($item['piatto'], $item['collegamenti'], $item['note']);
    }
    unset($item);
    // Opening a week materialises every configured master, regardless of filter.
    // Same family lock and transaction as dinners: no partial writes or overwrites.
    $breakfastPlan=menu_breakfast_generation($conn,(int)$idFamiglia,$startOfWeek);
    $generatedBreakfasts=menu_breakfast_generate($conn,(int)$idFamiglia,$breakfastPlan);
    $catalog = menu_week_catalog($conn, $idFamiglia);
    $allMeals=($_GET['pasti']??null)==='tutti';
    $optional=$allMeals?menu_week_optional_slots($conn,$idFamiglia,$startOfWeek):[];
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    error_log('Generazione menù: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Errore durante la generazione del menù']);
    exit;
}

// Turni della settimana corrente e successiva.
$turniSql = 'SELECT t.data,
    COALESCE(NULLIF(t.ora_inizio, "00:00:00"), tp.ora_inizio) AS ora_inizio,
    COALESCE(NULLIF(t.ora_fine, "00:00:00"), tp.ora_fine) AS ora_fine,
    tp.descrizione
    FROM turni_calendario t
    JOIN turni_tipi tp ON t.id_tipo = tp.id
    WHERE t.id_famiglia = ? AND t.data BETWEEN ? AND ?
    ORDER BY t.data, COALESCE(NULLIF(t.ora_inizio, "00:00:00"), tp.ora_inizio)';

$turniStmt = $conn->prepare($turniSql);
$turniStmt->bind_param('iss', $idFamiglia, $startCurrent, $endCurrent);
$turniStmt->execute();
$turniRows = $turniStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$turniStmt->close();

$turniNextStmt = $conn->prepare($turniSql);
$turniNextStmt->bind_param('iss', $idFamiglia, $startNext, $endNext);
$turniNextStmt->execute();
$turniNextRows = $turniNextStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$turniNextStmt->close();

$turniByDate = build_turni($turniRows, [
    'start_from' => '18:00:00', 'start_to' => '22:00:00',
    'end_from' => '18:00:00', 'end_to' => '22:00:00'
]);
$turniNextByDate = build_turni($turniNextRows, [
    'start_from' => '18:00:00', 'start_to' => '22:00:00',
    'end_from' => '18:00:00', 'end_to' => '21:00:00'
]);

// Eventi serali della settimana selezionata.
$eventiStmt = $conn->prepare('SELECT e.id, e.titolo, e.data_evento, e.ora_evento, e.data_fine, e.ora_fine
    FROM eventi e
    JOIN eventi_eventi2famiglie f ON e.id = f.id_evento
    WHERE f.id_famiglia = ? AND e.data_evento <= ? AND COALESCE(e.data_fine, e.data_evento) >= ?');
$eventiStmt->bind_param('iss', $idFamiglia, $endCurrent, $startCurrent);
$eventiStmt->execute();
$eventRows = $eventiStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$eventiStmt->close();

$eventiByDate = [];
foreach ($eventRows as $event) {
    $eventStart = $event['data_evento'];
    $eventEnd = $event['data_fine'] ?: $event['data_evento'];
    $startTime = normalize_time($event['ora_evento'] ?? null);
    $endTime = normalize_time($event['ora_fine'] ?? null);
    if (!time_in_range($startTime, '18:00:00', '22:00:00') && !time_in_range($endTime, '18:00:00', '22:00:00')) continue;
    $cursor = new DateTime($eventStart);
    $limit = new DateTime($eventEnd);
    while ($cursor <= $limit) {
        $dateKey = $cursor->format('Y-m-d');
        if ($dateKey >= $startCurrent && $dateKey <= $endCurrent) {
            $eventiByDate[$dateKey][] = [
                'titolo' => $event['titolo'],
                'ora_evento' => $startTime,
                'ora_fine' => $endTime,
                'giorno' => italian_day_name($dateKey)
            ];
        }
        $cursor->modify('+1 day');
    }
}

$ordered = [];
foreach ($days as $index => $day) {
    $dataGiorno = $startOfWeek->modify("+{$index} day")->format('Y-m-d');
    $ordered[] = array_merge($menu[$day], [
        'data' => $dataGiorno,
        'turni' => $turniByDate[$dataGiorno] ?? [],
        'eventi' => $eventiByDate[$dataGiorno] ?? []
    ]);
}

if ($allMeals) {
    // Evening commitments belong to dinners; avoid repeating them in other meals.
    foreach($optional as &$item)if($item['pasto']==='cena'){
        $item['turni']=$turniByDate[$item['data']]??[];
        $item['eventi']=$eventiByDate[$item['data']]??[];
    }
    unset($item);
    $ordered=menu_week_order_slots($ordered,$optional);
}
echo json_encode([
    'success' => true,
    'items' => $ordered,
    'note_configurabili' => $notesEnabled,
    'catalogo' => $catalog,
    'generated' => $generated,
    'colazioni_generate' => $generatedBreakfasts,
    'menuPlan' => [
        'season' => $planInfo['stagione'],
        'cycleWeek' => $planInfo['settimana_menu']
    ],
    'week' => [
        'number' => $currentWeekNumber,
        'year' => (int)$startOfWeek->format('o'),
        'start' => $startCurrent,
        'end' => $endCurrent
    ],
    'nextWeek' => [
        'number' => (int)$nextWeekStart->format('W'),
        'year' => (int)$nextWeekStart->format('o'),
        'start' => $startNext,
        'end' => $endNext,
        'turni' => $turniNextByDate
    ]
]);

