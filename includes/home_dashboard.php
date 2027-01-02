<?php
// Home: sole letture, sempre circoscritte alla famiglia della sessione.
require_once __DIR__ . '/menu_cene_master.php';
require_once __DIR__ . '/menu_cene_settimanale.php';
require_once __DIR__ . '/../api/v1/menu_cene_edit_helper.php';

function home_dashboard_time(?string $value): ?string
{
    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/D', trim((string)$value), $m)) {
        return null;
    }
    return sprintf('%02d:%s', (int)$m[1], $m[2]);
}

function home_dashboard_day_label(DateTimeImmutable $day): string
{
    $days = ['Lunedì', 'Martedì', 'Mercoledì', 'Giovedì', 'Venerdì', 'Sabato', 'Domenica'];
    $months = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
    return $days[(int)$day->format('N') - 1] . ' ' . $day->format('j') . ' ' . $months[(int)$day->format('n') - 1];
}

function home_dashboard_short_date(string $value): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $date->format('d/m') : '';
}

/** Gli eventi pluriennali/plurigiornalieri compaiono anche nelle giornate intermedie. */
function home_dashboard_events(mysqli $db, int $family, DateTimeImmutable $day): array
{
    if ($family <= 0) return [];
    $date = $day->format('Y-m-d');
    $stmt = $db->prepare('SELECT e.id, e.titolo, e.data_evento, e.ora_evento, e.data_fine, e.ora_fine
        FROM eventi e WHERE e.data_evento <= ? AND COALESCE(e.data_fine, e.data_evento) >= ?
        AND EXISTS (SELECT 1 FROM eventi_eventi2famiglie f WHERE f.id_evento=e.id AND f.id_famiglia=?)
        ORDER BY e.data_evento, e.ora_evento, e.id');
    $stmt->bind_param('ssi', $date, $date, $family);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $items = [];
    foreach ($rows as $row) {
        $start = $row['data_evento'] === $date ? home_dashboard_time($row['ora_evento']) : null;
        $end = ($row['data_fine'] ?: $row['data_evento']) === $date ? home_dashboard_time($row['ora_fine']) : null;
        $time = $start ?? ($end !== null ? 'Fino alle ' . $end : 'Tutto il giorno');
        if ($start !== null && $end !== null && $end !== $start) $time .= '–' . $end;
        $items[] = ['kind' => 'event', 'title' => trim((string)$row['titolo']) ?: 'Evento',
            'time' => $time, 'sort' => $start ?? '', 'id' => (int)$row['id']];
    }
    return $items;
}

function home_dashboard_shifts(mysqli $db, int $family, DateTimeImmutable $day): array
{
    if ($family <= 0) return [];
    $date = $day->format('Y-m-d');
    // Stessi orari di default usati dal calendario turni.
    $stmt = $db->prepare("SELECT t.id, tp.descrizione,
        COALESCE(NULLIF(t.ora_inizio,'00:00:00'), tp.ora_inizio) AS ora_inizio,
        COALESCE(NULLIF(t.ora_fine,'00:00:00'), tp.ora_fine) AS ora_fine
        FROM turni_calendario t JOIN turni_tipi tp ON tp.id=t.id_tipo
        WHERE t.id_famiglia=? AND t.data=? ORDER BY ora_inizio, t.id");
    $stmt->bind_param('is', $family, $date);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $items = [];
    foreach ($rows as $row) {
        $start = home_dashboard_time($row['ora_inizio']);
        $end = home_dashboard_time($row['ora_fine']);
        $time = $start ?? ($end !== null ? 'Fino alle ' . $end : 'Senza orario');
        if ($start !== null && $end !== null && $end !== $start) $time .= '–' . $end;
        $items[] = ['kind' => 'shift', 'title' => trim((string)$row['descrizione']) ?: 'Turno',
            'time' => $time, 'sort' => $start ?? '', 'id' => (int)$row['id']];
    }
    return $items;
}

function home_dashboard_sort(array $items): array
{
    usort($items, static fn($a, $b) => [$a['sort'], $a['kind'], $a['id']] <=> [$b['sort'], $b['kind'], $b['id']]);
    return $items;
}

/** Controlla prima il menù salvato, poi il master. Non materializza la settimana. */
function home_dashboard_dinner(mysqli $db, int $family, DateTimeImmutable $day): array
{
    $result = ['text' => '', 'source' => 'none', 'note' => ''];
    if ($family <= 0) return $result;
    $monday = menu_cene_week_start($day);
    $week = $monday->format('Y-m-d');
    $weekday = ['Lunedì', 'Martedì', 'Mercoledì', 'Giovedì', 'Venerdì','Sabato','Domenica'][(int)$day->format('N') - 1];
    $noteColumn = menu_week_has_notes($db) ? 'note' : 'NULL AS note';
    $stmt = $db->prepare("SELECT giorno, piatto, $noteColumn FROM menu_cene_settimanale WHERE id_famiglia=? AND week_start=? AND pasto='cena' ORDER BY id DESC");
    $stmt->bind_param('is', $family, $week);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rows as $row) {
        if (gf_menu_normalize_day((string)$row['giorno']) === $weekday) {
            return ['text' => trim((string)$row['piatto']), 'source' => 'saved', 'note' => trim((string)$row['note'])];
        }
    }
    if((int)$day->format('N')>5)return $result;
    $plan = menu_cene_plan($monday, menu_cene_effective_config($db, $family));
    return ['text' => trim(menu_cene_format_dish($plan['giorni'][$weekday] ?? [])), 'source' => 'master', 'note' => ''];
}

function home_dashboard_pending_shopping(mysqli $db, int $family): int
{
    if ($family <= 0) return 0;
    $stmt = $db->prepare('SELECT COUNT(*) AS pending FROM lista_spesa WHERE id_famiglia=? AND checked=0');
    $stmt->bind_param('i', $family);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)$row['pending'];
}


function home_dashboard_childcare(mysqli $db,int $family,DateTimeImmutable $day): array
{
    require_once __DIR__.'/organizzazione_bambini.php';
    $date=$day->format('Y-m-d');$end=$day->modify('+60 days')->format('Y-m-d');
    $state=gf_b_state($db,$family,$date,$end);
    $children=array_column($state['bambini'],'nome','id');
    $adults=array_column($state['responsabili'],'nome','id');
    $today=[];$periods=[];
    foreach($state['assegnazioni'] as $a)if($a['giorno']===$date){
        $today[]=['nome'=>$children[$a['id_bambino']]??'Bambino','responsabile'=>$adults[$a['id_responsabile']]??'Responsabile non più disponibile',
            'orario'=>gf_b_time((int)$a['minuto_inizio']).'–'.gf_b_time((int)$a['minuto_fine']),'stato'=>$a['stato']];
    }
    foreach($state['periodi'] as $p)if($p['dal']<=$date&&$p['al']>=$date)$periods[]=$p['titolo'];
    $resolved=gf_b_resolved($state,$date,$end);
    foreach($resolved['coperture_automatiche'] as $a)if($a['giorno']===$date){
        $today[]=['nome'=>$children[$a['id_bambino']]??'Bambino','responsabile'=>$adults[$a['id_responsabile']]??'Responsabile non più disponibile',
            'orario'=>gf_b_time((int)$a['minuto_inizio']).'–'.gf_b_time((int)$a['minuto_fine']),'stato'=>'automatico'];
    }
    usort($today,fn($a,$b)=>strcmp($a['orario'],$b['orario']));
    if(!$periods&&array_filter($resolved['fasce_richieste'],fn($a)=>$a['giorno']===$date))$periods[]=(int)$day->format('N')>=6?'Weekend':'Orari scolastici';
    $display=gf_b_display_alerts($state,$resolved,$date,$end);
    $gaps=array_values(array_filter($display['fasce'],fn($a)=>!$a['solo_sync']));$next=$gaps[0]??null;
    $gapToday=(bool)array_filter($resolved['fasce_non_confermate'],fn($a)=>$a['giorno']===$date);
    $warnings=$display['assegnazioni'];
    $names=fn($a)=>implode(' e ',array_map(fn($id)=>$children[$id]??'Bambino',$a['id_bambini']));
    foreach($warnings as &$warning)$warning['nome']=$names($warning);
    unset($warning);
    require_once __DIR__.'/turni_google_variazioni.php';
    $allChanges=gf_tgv_read($db,$family,gf_b_date_add($date,-1),gf_b_date_add($end,1),true);
    $changes=array_values(array_filter($allChanges,fn($c)=>$c['giorno']>=$date&&$c['giorno']<=$end));
    $reviews=gf_b_shift_reviews($state,$resolved,$allChanges);
    foreach($reviews as &$review){$review['nome']=$names($review);$review['responsabile']=$adults[$review['id_responsabile']]??'Responsabile';}unset($review);
    $status=$state['turni_google_status']??null;
    if($next)$next['nome']=$names($next);
    return ['oggi'=>$today,'periodi'=>array_unique($periods),'prossima'=>$next,'avvisi'=>$warnings,'gap_count'=>count($gaps),'gap_today'=>$gapToday,'variazioni'=>$changes,'coperture_da_rivedere'=>$reviews,'sync_stale'=>!empty($status['stale'])];
}
