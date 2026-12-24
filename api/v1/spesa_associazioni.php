<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
api_method('POST');
// Il vecchio endpoint modificava soltanto le note, senza collegare i piatti.
// Un client non aggiornato deve ricevere un errore esplicito, non un falso successo.
api_error(410, 'Servizio associazioni testuali dismesso: usare spesa_verifica.php con week_start, ID prodotto e target_keys restituiti dalla verifica. In MCP usare leggi_verifica_spesa, anteprima_spesa_relazionale e modifica_spesa_relazionale.');
