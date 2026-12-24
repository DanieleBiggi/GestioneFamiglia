<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__.'/../../includes/spesa_relazionale.php';
api_method('GET', 'POST');
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $conn->begin_transaction();
        $items=spesa_items($conn,$familyId);
        $conn->commit();
        usort($items,static fn($a,$b)=>(int)$a['id']<=>(int)$b['id']);
        api_reply(200, ['success'=>true, 'items'=>$items]);
    }
    $body = api_body();
    if (array_key_exists('week_start', $body) || array_key_exists('operazioni', $body)) {
        api_error(422, 'Per la spesa legata al menu usare spesa_verifica.php con week_start e target_keys');
    }
    $items = api_list($body['items'] ?? null, 100);
    if (!$items) api_error(422, 'La lista non può essere vuota');
    $validated = [];
    foreach ($items as $item) {
        $item = api_assoc($item);
        $note = api_str($item['note'] ?? null, 255);
        // Un vecchio client non deve poter trasformare collegamenti in semplici note.
        if ((array_key_exists('associazioni', $item) && $item['associazioni'] !== [])
            || array_intersect(['target_keys','id_piatto','id_menu_piatto','id_piatto_snapshot'], array_keys($item))) {
            api_error(422, 'Le associazioni testuali non sono piu supportate: usare spesa_verifica.php (GET targets, POST target_keys) oppure leggi_verifica_spesa e anteprima_spesa_relazionale');
        }
        $validated[] = [
            api_str($item['nome'] ?? null, 255, true),
            api_str($item['quantita'] ?? null, 100),
            $note
        ];
    }
    if (($body['dry_run'] ?? false) === true) api_reply(200, ['success'=>true,'dry_run'=>true,'items'=>$validated]);
    $requestId = api_request_id();
    $conn->begin_transaction();
    api_claim_request($conn, $familyId, 'spesa', $requestId);
    $stmt = $conn->prepare('INSERT INTO lista_spesa (id_famiglia, nome, quantita, note, associazioni_esplicite) VALUES (?, ?, ?, ?, 1)');
    $nome = $quantita = $note = null;
    $stmt->bind_param('isss', $familyId, $nome, $quantita, $note);
    $ids = [];
    foreach ($validated as $data) {
        [$nome, $quantita, $note] = $data;
        $stmt->execute();
        $ids[] = $conn->insert_id;
    }
    $stmt->close();
    $conn->commit();
    api_reply(201, ['success'=>true,'created'=>count($ids),'ids'=>$ids]);
} catch (Throwable $e) {
    $conn->rollback();
    api_json_error($e);
}
