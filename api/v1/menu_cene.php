<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
api_method('GET');

require_once __DIR__ . '/../../includes/menu_cene_settimanale.php';
require_once __DIR__ . '/menu_cene_edit_helper.php';
require_once __DIR__ . '/../../includes/menu_colazioni_master.php';

/**
 * Lettura senza effetti collaterali. Diversamente da ajax/get_menu_cene.php,
 * NON genera né cancella righe in menu_cene_settimanale.
 *
 * GET ?week_start=YYYY-MM-DD (lunedì, opzionale: prossimo lunedì).
 */
try {
    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Rome'));
    $defaultMonday = $today->modify('next monday');
    $requested = $_GET['week_start'] ?? $defaultMonday->format('Y-m-d');
    if (!is_string($requested) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $requested)) {
        api_error(422, 'week_start deve essere un lunedì nel formato YYYY-MM-DD');
    }
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $requested, new DateTimeZone('Europe/Rome'));
    if (!$start || $start->format('Y-m-d') !== $requested || $start->format('N') !== '1') {
        api_error(422, 'week_start deve essere un lunedì valido');
    }
    $weekStart = $start->format('Y-m-d');
    $weekEnd = $start->modify('+6 days')->format('Y-m-d');

    $conn->begin_transaction();
    // Caricare la configurazione della famiglia esplicita, mai dalla sessione web.
    $customMaster = menu_cene_effective_config($conn, (int)$familyId);
    $plan = menu_cene_plan($start, $customMaster);

    $noteColumn=menu_week_has_notes($conn)?'note':'NULL AS note';
    $stmt = $conn->prepare(
        "SELECT id,giorno,piatto,$noteColumn FROM menu_cene_settimanale WHERE id_famiglia=? AND week_start=? AND pasto='cena' ORDER BY id ASC"
    );
    $stmt->bind_param('is', $familyId, $weekStart);
    $stmt->execute();
    $savedRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $saved = [];
    foreach ($savedRows as $row) {
        $day = gf_menu_normalize_day((string)$row['giorno']);
        if (in_array($day,GF_MENU_DAYS,true)) $saved[$day] = $row;
    }

    $days = ['Lunedì', 'Martedì', 'Mercoledì', 'Giovedì', 'Venerdì'];
    $items = [];
    $links=menu_week_master_links($conn,(int)$familyId,$plan);
    foreach ($days as $i => $day) {
        $isSaved = array_key_exists($day, $saved);
        if ($isSaved) $links[$day]=menu_week_links($conn,(int)$familyId,(int)$saved[$day]['id']);
        $items[] = [
            'giorno' => $day,
            'data' => $start->modify('+' . $i . ' days')->format('Y-m-d'),
            'piatto' => $isSaved ? (string)$saved[$day]['piatto'] : menu_cene_format_dish($plan['giorni'][$day] ?? []),
            'origine' => $isSaved ? 'salvato' : 'previsto_master'
        ];
    }

    $recipes = menu_week_match_recipes($conn,(int)$familyId,$items,$links);
    $mode=$_GET['pasti']??null;
    if($mode!==null&&$mode!=='tutti')throw new InvalidArgumentException('pasti deve essere tutti oppure omesso');
    if($mode==='tutti'){
        foreach($items as &$item){$item['collegamenti']=$links[$item['giorno']]??[];$item['note']=(string)($saved[$item['giorno']]['note']??'');}
        unset($item);
        $optional=menu_breakfast_forecast_slots($conn,(int)$familyId,$start,menu_week_optional_slots($conn,(int)$familyId,$start));
        $recipeMap=array_column($recipes['ricette'],null,'id');
        foreach($recipes['non_associati'] as &$missing)$missing['pasto']='cena';
        unset($missing);
        foreach($optional as $item){
            if($item['piatto']==='')continue;
            $matched=menu_week_match_recipes($conn,(int)$familyId,[$item],[$item['giorno']=>$item['collegamenti']]);
            foreach($matched['ricette'] as $recipe)$recipeMap[$recipe['id']]=$recipe;
            foreach($matched['non_associati'] as $missing)$recipes['non_associati'][]=$missing+['pasto'=>$item['pasto']];
        }
        $recipes['ricette']=array_values($recipeMap);
        $items=menu_week_order_slots($items,$optional);
    }
    $conn->commit();
    api_reply(200, [
        'success' => true,
        'week' => ['start'=>$weekStart, 'end'=>$weekEnd],
        'plan' => ['stagione'=>$plan['stagione'], 'settimana_ciclo'=>$plan['settimana_menu']],
        'items' => $items,
        'collegamenti' => $links,
        'ricette' => $recipes['ricette'],
        'non_associati' => $recipes['non_associati'],
        'notice' => 'I piatti con origine previsto_master non sono ancora salvati. La lettura non modifica il menù. Le ricette contengono istruzioni, non una lista strutturata di ingredienti e quantità.'
    ]);
} catch (InvalidArgumentException $e) {
    $conn->rollback();api_error(422,$e->getMessage());
} catch (Throwable $e) {
    $conn->rollback();
    api_json_error($e);
}

