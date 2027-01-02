<?php
declare(strict_types=1);

/**
 * MCP 2025-06-18 stateless JSON-RPC adapter.
 * Uses the same API key authentication as /api/v1/*.php.
 * Only expose through HTTPS; the REST API still enforces family access.
 */
define('GF_MCP_CONTEXT', true);
require_once __DIR__ . '/v1/bootstrap.php';

header('MCP-Protocol-Version: 2025-06-18');
api_method('POST');

function mcp_json($id, array $body): void {
    api_reply(200, ['jsonrpc' => '2.0', 'id' => $id] + $body);
}
function mcp_failure($id, int $code, string $message): void {
    mcp_json($id, ['error' => ['code' => $code, 'message' => $message]]);
}
function mcp_schema(array $properties = [], array $required = []): array {
    // JSON Schema impone "properties" come oggetto JSON, anche quando e' vuoto.
    // In PHP [] serializzato direttamente diventerebbe un array JSON non valido.
    return ['type' => 'object', 'properties' => (object)$properties, 'required' => $required, 'additionalProperties' => false];
}
function mcp_tool(string $name, string $title, string $description, array $schema, bool $readOnly): array {
    return [
        'name' => $name,
        'title' => $title,
        'description' => $description,
        'inputSchema' => $schema,
        'securitySchemes' => [['type'=>'oauth2','scopes'=>[$readOnly ? 'family:read' : 'family:write']]],
        'annotations' => [
            'readOnlyHint' => $readOnly,
            'destructiveHint' => $name === 'modifica_organizzazione_bambini',
            'idempotentHint' => $readOnly,
            'openWorldHint' => false
        ]
    ];
}
function mcp_tools(): array {
    $payload = ['type'=>'object', 'description'=>'Dati nel formato delle API REST Gestione Famiglia, senza il campo dry_run.'];
    $confirm = ['type'=>'boolean', 'description'=>'Impostare true solo dopo esplicita conferma dell’utente in chat.'];
    $requestId = ['type'=>'string', 'pattern'=>'^[A-Za-z0-9_-]{16,64}$',
        'description'=>'Identificativo univoco stabile per questa operazione. Riutilizzare lo stesso ID se la richiesta viene ripetuta.'];
    return [
        mcp_tool('leggi_calendario', 'Leggi calendario familiare e turni',
            'Sola lettura, intervallo massimo 366 giorni. Restituisce turni, eventi e organizzazione bambini della famiglia. Disponibilità da regole esplicite; con Google aggiornato, giorni vuoti dei mesi con turni ordinari importati (Matt, Pome, Notte) sono riposo; mesi con soli corsi o senza turni ordinari restano da verificare.',
            mcp_schema(['from'=>['type'=>'string','format'=>'date'],'to'=>['type'=>'string','format'=>'date']],['from','to']), true),
        mcp_tool('leggi_organizzazione_bambini', 'Leggi organizzazione bambini',
            'Leggi catalogo bambini e responsabili, periodi, assegnazioni (ID, minuti da mezzanotte, 1440=24:00) e fasce non confermate. Intervallo massimo 366 giorni; non assumere che assenza di periodo significhi copertura. Include regole, tipi turno, eccezioni, coperture automatiche, fasce richieste anche nel weekend, orari_scuola, fasce_scuola, variazioni turni e coperture da rivedere dopo un cambio.',
            mcp_schema(['from'=>['type'=>'string','format'=>'date'],'to'=>['type'=>'string','format'=>'date']],['from','to']), true),
        mcp_tool('verifica_copertura_bambini', 'Verifica copertura bambini',
            'Sola lettura: individua intervalli non coperti da assegnazioni confermate durante periodi configurati e weekend automatici; segnala possibili scoperture nei giorni scolastici con indisponibilità esplicita e orari scuola non configurati. Include variazioni turni, coperture automatiche, accordi incompatibili e coperture da rivedere dopo un cambio.',
            mcp_schema(['from'=>['type'=>'string','format'=>'date'],'to'=>['type'=>'string','format'=>'date']],['from','to']), true),
        mcp_tool('anteprima_organizzazione_bambini', 'Anteprima organizzazione bambini',
            'NON salva. Leggere sempre il catalogo prima. payload: azione=assegna, dal, al (YYYY-MM-DD inclusi), bambini (ID, omettere per tutti i profili configurati), id_responsabile, inizio/fine HH:MM (default 00:00/24:00), stato confermato|da_confermare, note, escludi (date), giorni_settimana (1=lun,7=dom), sostituisci_ids solo per sostituzioni esplicite. Oppure azione=crea_periodo con titolo, dal, al, bambini, inizio/fine; crea_bambino con nome e dal/al; elimina_assegnazioni|elimina_periodi con ids e dal/al. Per disponibilità: crea_regola con id_responsabile, modalita=fissa|fuori_turno, valida_dal, giorni_settimana, inizio/fine e per fuori_turno tipi_lavoro/tipi_riposo (ID dal catalogo), margine_prima e margine_dopo (minuti); sostituisci_id opzionale. crea_eccezione con id_responsabile, dal/al, inizio/fine, disponibilita=disponibile|indisponibile, note. elimina_regola|elimina_eccezione con id, dal/al. Dal/al per regole delimitano l anteprima, non la validità. Orari scolastici: crea_orario_scuola con id_bambino, dal/al di validità, giorni_settimana (1–5), inizio/fine scuola e custodia_inizio/custodia_fine HH:MM; elimina_orario_scuola con id e dal/al che comprendono tutta la validità. Per modificare: sostituisci_id, validita_dal, validita_al; dal/al coprono vecchia e nuova validità. Mostrare operazioni, rimozioni, conflitti, avvisi, chiedere consenso esplicito; non sovrascrivere automaticamente.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('modifica_organizzazione_bambini', 'Salva organizzazione bambini',
            'Scrive SOLO dopo anteprima senza conflitti e consenso esplicito. Ripetere stesso payload con expected_hash, confirm=true e request_id univoco. Non modifica turni o Google.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('cerca_movimenti', 'Cerca movimenti bancari',
            'Sola lettura: cerca i movimenti importati dei conti autorizzati per un intervallo massimo di 366 giorni. Restituisce importi firmati, data, descrizione e identificativo fonte; usa la paginazione e non dedurre che un movimento sia una spesa vacanza senza verifica.',
            mcp_schema(['from'=>['type'=>'string','format'=>'date'],'to'=>['type'=>'string','format'=>'date'],'q'=>['type'=>'string','maxLength'=>150],'source'=>['type'=>'string','enum'=>['bilancio_uscite','bilancio_entrate','movimenti_revolut']],'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>100],'offset'=>['type'=>'integer','minimum'=>0,'maximum'=>5000]], ['from','to']), true),
        mcp_tool('leggi_movimento', 'Leggi movimento bancario',
            'Sola lettura: recupera un movimento per identificativo e fonte, con controllo di autorizzazione dell utente configurato.',
            mcp_schema(['source'=>['type'=>'string','enum'=>['bilancio_uscite','bilancio_entrate','movimenti_revolut']],'id'=>['type'=>'integer','minimum'=>1]], ['source','id']), true),
        mcp_tool('elenca_gruppi_movimenti', 'Elenca gruppi dei movimenti',
            'Sola lettura: elenca i gruppi disponibili dell utente per assegnare correttamente id_gruppo_transazione.',
            mcp_schema(), true),
        mcp_tool('elenca_etichette_movimenti', 'Elenca etichette dei movimenti',
            'Sola lettura: elenca ID e descrizioni delle etichette presenti, per scegliere quelle da associare ai movimenti.',
            mcp_schema(), true),
        mcp_tool('anteprima_modifica_movimento', 'Anteprima modifica movimento',
            'NON salva. Consente di preparare modifica descrizione_extra, note, id_gruppo_transazione ed etichette (lista completa di ID). Le note sono un campo separato dalla descrizione e possono contenere dettagli estesi.  Prima leggere il movimento e mostrare sempre differenze e associazioni che verrebbero rimosse. La risposta include expected_hash.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('modifica_movimento', 'Modifica movimento dopo conferma',
            'Salva descrizione extra, note, gruppo ed etichette SOLO dopo anteprima e consenso esplicito. payload contiene source, id, campi desiderati e expected_hash dell anteprima. etichette sostituisce l elenco completo; i collegamenti conservati mantengono i dati aggiuntivi.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('elenca_finanze_collegabili', 'Elenca vacanze, salvadanai, budget, etichette ed eventi',
            'Sola lettura: mostra gli ID disponibili per identificare i record corretti. Il catalogo mostra solo risorse finanziarie accessibili dalla famiglia configurata.',
            mcp_schema(), true),
        mcp_tool('leggi_finanze_collegate', 'Leggi collegamenti finanziari',
            'Sola lettura: legge un tipo vacanza|salvadanaio|etichetta|evento e i collegamenti con budget, etichette, salvadanai o eventi. Per le etichette include operazioni effettive. Non sommare movimenti duplicati sotto più etichette.',
            mcp_schema(['tipo'=>['type'=>'string','enum'=>['vacanza','salvadanaio','etichetta','evento']],'id'=>['type'=>'integer','minimum'=>1]],['tipo','id']), true),
        mcp_tool('anteprima_collegamento_finanze', 'Anteprima collegamento finanze',
            'NON salva. payload con tipo=etichetta_salvadanaio|etichetta_evento|budget_salvadanaio|vacanza_salvadanaio, azione=collega|scollega e ID pertinenti (id_etichetta, id_salvadanaio, id_evento, id_budget, id_viaggio). Mostra relazione precedente e expected_hash. Verificare tutti gli ID nel catalogo.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('modifica_collegamento_finanze', 'Collega o scollega finanze dopo conferma',
            'Scrive SOLO dopo anteprima e consenso esplicito; payload come anteprima con expected_hash, confirm=true e request_id. Non cambia importi, saldo salvadanaio o spese preventivate.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('leggi_menu_settimanale', 'Leggi menù settimanale',
            'Legge per default le cinque cene feriali (compatibilità); con pasti=tutti legge colazioni, pranzi e cene su sette giorni, compresi slot non pianificati. Distingue salvato, previsto_master e non_pianificato. Nessuna modifica. Senza week_start usa il prossimo lunedì. Confrontare con leggi_lista_spesa e chiedere conferma prima di aggiungere prodotti.',
            mcp_schema(['week_start'=>['type'=>'string','pattern'=>'^[0-9]{4}-[0-9]{2}-[0-9]{2}$','description'=>'Lunedì nel formato YYYY-MM-DD; omettere per il prossimo lunedì'],'pasti'=>['type'=>'string','enum'=>['tutti'],'description'=>'Omettere per le cinque cene feriali; tutti per i 21 pasti']]), true),
        mcp_tool('leggi_menu_master_cene', 'Leggi il master ciclico delle cene',
            'Restituisce il menu master della famiglia: settimane cicliche 1-4, stagioni Estivo e Invernale, cena e contorno per ogni giorno. Nessuna scrittura. Leggere prima di proporre cambiamenti permanenti.',
            mcp_schema(), true),
        mcp_tool('leggi_menu_master_colazioni', 'Leggi il master ciclico delle colazioni',
            'Legge il master facoltativo della famiglia, quattro settimane per stagione e sette giorni. Ciclo condiviso con le cene, contenuti indipendenti. Nessuna scrittura. I campi cena e contorno indicano colazione principale e accompagnamento.',
            mcp_schema(), true),
        mcp_tool('anteprima_modifica_menu_cene', 'Anteprima modifiche al menù',
            'NON salva. Leggere prima leggi_menu_settimanale. payload: ambito=settimana, week_start=YYYY-MM-DD lunedi, pasto=colazione|pranzo|cena (esplicito per sette giorni; omesso per le cinque cene feriali), operazioni:[{azione:sostituisci|aggiungi|elimina|scambia,giorno,parte:cena|contorno,piatto,altro_giorno,id_piatto opzionale per aggiungi/sostituisci}]. Per master: ambito=master, stagione=Estivo|Invernale, settimana_ciclo=1..4; effetto permanente sui cicli futuri, NON sulle settimane gia salvate. La risposta riporta prima/dopo e expected_hash. Per scambia senza parte si scambia tutto il pasto con contorno. In parte=cena il termine indica il piatto principale anche per pranzo/colazione. Per master colazioni specificare pasto=colazione e leggere prima leggi_menu_master_colazioni; per le cene pasto=cena oppure omesso. Sette giorni per colazioni, cinque per cene; pranzo senza master. I giorni vuoti delle colazioni sono ammessi.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('modifica_menu_cene', 'Modifica pasti settimanali o menu master',
            'Salva modifiche SOLO dopo anteprima e consenso esplicito. payload identico all anteprima con expected_hash; conferma obbligatoria e request_id univoco. Specificare sempre ambito=settimana oppure master: le modifiche master sono permanenti. Ripetere pasto esplicito rispetto alla anteprima (colazione, pranzo o cena). Non aggiorna automaticamente la lista spesa: ricontrollare associazioni ingredienti e menu.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('anteprima_generazione_menu_cene', 'Anteprima generazione menù settimanale',
            'NON salva. Mostra le cene mancanti (default) o, con pasto=colazione, le colazioni configurate mancanti (pasto=tutti per entrambi i master) da generare dal master per il lunedì indicato, i giorni già salvati da conservare e expected_hash. Non modifica il master o i prodotti della spesa. Chiedere conferma esplicita prima di generare.',
            mcp_schema(['week_start'=>['type'=>'string','pattern'=>'^[0-9]{4}-[0-9]{2}-[0-9]{2}$'],'pasto'=>['type'=>'string','enum'=>['cena','colazione','tutti']]],['week_start']), true),
        mcp_tool('genera_menu_cene', 'Genera menù settimanale dal master',
            'Solo dopo anteprima_generazione_menu_cene e consenso esplicito. Ripetere week_start, pasto (cena default, colazione o tutti) e expected_hash; confirm=true e request_id univoco. Salva solo i giorni mancanti, conservando piatti, note e collegamenti dei giorni già salvati. Non modifica il master.',
            mcp_schema(['week_start'=>['type'=>'string','pattern'=>'^[0-9]{4}-[0-9]{2}-[0-9]{2}$'],'pasto'=>['type'=>'string','enum'=>['cena','colazione','tutti']],'expected_hash'=>['type'=>'string','pattern'=>'^[a-f0-9]{64}$'],'confirm'=>$confirm,'request_id'=>$requestId],['week_start','expected_hash','confirm','request_id']), false),
        mcp_tool('leggi_catalogo_piatti', 'Leggi catalogo e ricettario',
            'Elenca piatti e ricette della famiglia, ID, stato e collegamenti. Nessuna modifica.',
            mcp_schema(), true),
        mcp_tool('anteprima_catalogo_menu', 'Anteprima catalogo e ricette',
            'NON salva. payload: risorsa=piatto|ricetta, azione=crea|modifica|archivia|riattiva, id per elementi esistenti, campi={nome, id_ricetta (piatto, null per scollegare), istruzioni (ricetta)}. Restituisce prima/dopo ed expected_hash.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('modifica_catalogo_menu', 'Modifica catalogo e ricette',
            'Solo dopo consenso esplicito. Ripetere payload di anteprima con expected_hash, confirm=true e request_id univoco. Archivia senza cancellare; i piatti nel master attivo non possono essere rinominati o archiviati.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('anteprima_modifica_spesa', 'Anteprima modifica o eliminazione prodotto',
            'NON salva. payload: azione=modifica|elimina, id prodotto, campi={nome,quantita,checked booleano} per modifica. Le note rimangono invariate; eliminare rimuove anche le relative associazioni.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('modifica_prodotto_spesa', 'Salva modifica o eliminazione prodotto',
            'Solo dopo anteprima e consenso esplicito: stesso payload con expected_hash, confirm=true e request_id univoco.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('leggi_verifica_spesa', 'Verifica spesa per la settimana',
            'Sola lettura. OBBLIGATORIO prima di preparare la spesa del menu. Legge targets con key, id_piatto_snapshot, id_menu_piatto (se disponibili), ingredienti associati e suggerimenti storici NON associati. Non genera il menu. Non garantisce completezza ingredienti o quantità. Specificare week_start lunedì.',
            mcp_schema(['week_start'=>['type'=>'string','pattern'=>'^[0-9]{4}-[0-9]{2}-[0-9]{2}$']],['week_start']), true),
        mcp_tool('anteprima_spesa_relazionale', 'Anteprima lista spesa e associazioni della settimana',
            'NON salva. Leggere prima leggi_verifica_spesa. payload={week_start,operazioni:[{azione:crea|modifica|associa,id (se esistente),campi:{nome,quantita,note,checked},target_keys:[key dei targets]}]}. target_keys obbligatorio per crea/associa; usare tutte le key lette dei piatti a cui serve il prodotto. [] indica acquisto generico o scollega la settimana; in modifica omettere per mantenere. Non scrivere i riferimenti ai piatti nelle note. Non inventare key. Conserva prodotti e altre settimane. Mostrare anteprima ed expected_hash.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('modifica_spesa_relazionale', 'Salva lista spesa e associazioni',
            'Solo dopo anteprima e consenso esplicito: stesso payload con expected_hash, confirm=true e request_id univoco. Nessuna eliminazione automatica dei prodotti.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('leggi_lista_spesa', 'Leggi lista spesa',
            'Legge i prodotti nella lista della spesa della famiglia configurata.',
            mcp_schema(), true),
        mcp_tool('anteprima_spesa', 'Anteprima inserimento spesa',
            'Valida SOLO acquisti generici non collegati al menu, senza salvare. payload.items con nome, quantita e note libere opzionali. Per ingredienti del menu usare obbligatoriamente leggi_verifica_spesa e anteprima_spesa_relazionale con target_keys; non inserire i piatti nelle note.',
            mcp_schema(['payload'=>$payload], ['payload']), true),
        mcp_tool('crea_spesa', 'Inserisci prodotti nella spesa',
            'Aggiunge SOLO acquisti generici dopo anteprima e consenso esplicito. Non accetta associazioni testuali; per ingredienti del menu usare modifica_spesa_relazionale dopo anteprima relazionale con target_keys. Le note sono annotazioni libere, non collegamenti.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('anteprima_associazioni_spesa', 'Obsoleto: anteprima associazioni testuali',
            'DISMESSO: non chiamare. Per collegare prodotti esistenti leggere leggi_verifica_spesa e usare anteprima_spesa_relazionale con azione associa, ID del prodotto e target_keys.',
            mcp_schema(['payload'=>$payload], ['payload']), true),
        mcp_tool('aggiorna_associazioni_spesa', 'Obsoleto: associazioni testuali',
            'DISMESSO: non chiamare. Usare modifica_spesa_relazionale con la precedente anteprima, expected_hash e conferma esplicita. Non scrivere associazioni nelle note.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('anteprima_aggiornamento_scenari', 'Anteprima aggiornamento scenari',
            'NON salva. Prima leggere la vacanza. payload: id_viaggio, scenari:[{id_scenario,voci:[{categoria:trasporti|alloggi|pasti|altri_costi,id opzionale,campi:{...}}]}]. Restituisce prima/dopo ed expected_hash. Usare ID delle voci esistenti; per nuove voci fornire nome/descrizione stabile. Non usare per modificare prenotazioni o pagato.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('aggiorna_scenari', 'Aggiorna scenari esistenti',
            'Salva SOLO le voci esplicitate, mai cancella. Richiede anteprima, consenso esplicito e gli expected_hash restituiti in anteprima per ogni scenario. Supporta uno o piu scenari della stessa vacanza in un unico commit.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('anteprima_aggiornamento_scenario', 'Anteprima modifica scenario',
            'Alias anteprima per un solo scenario: stesso payload di anteprima_aggiornamento_scenari ma scenari contiene esattamente un elemento.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('aggiorna_scenario', 'Modifica scenario esistente',
            'Alias scrittura per un solo scenario: stesso payload di aggiorna_scenari ma scenari contiene esattamente un elemento; richiede conferma ed expected_hash della precedente anteprima.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('anteprima_aggiunta_scenario', 'Anteprima aggiunta scenario a vacanza esistente',
            'NON salva. Prima leggere la vacanza. payload: {id_viaggio,nome}. Verifica appartenenza alla famiglia, nome non duplicato e numero massimo di scenari. Restituisce expected_hash. Il nuovo scenario nasce vuoto: aggiungere successivamente costi con anteprima_aggiornamento_scenario.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('aggiungi_scenario', 'Aggiungi scenario a vacanza esistente',
            'Crea uno scenario vuoto SOLO dopo anteprima e consenso esplicito. payload: {id_viaggio,nome,expected_hash}. Richiede confirm=true e request_id. Non altera gli altri scenari. Poi usare aggiorna_scenario per aggiungere i costi.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('anteprima_modifica_date_vacanza', 'Anteprima modifica date generali di una vacanza',
            'NON salva. Leggere prima la vacanza. payload: id_viaggio, data_inizio e/o data_fine nel formato YYYY-MM-DD. Restituisce date e notti precedenti e nuove più expected_hash. Non modifica le date di alloggi, trasporti o prenotazioni.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('modifica_date_vacanza', 'Modifica le date generali di una vacanza esistente',
            'Aggiorna solo data_inizio, data_fine e notti della vacanza autorizzata. Richiede anteprima precedente, expected_hash, conferma esplicita e request_id. Non modifica scenari, prenotazioni, alloggi o relative date.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('anteprima_eliminazione_voce_scenario', 'Anteprima eliminazione voce di uno scenario',
            'NON elimina nulla. Prima leggere la vacanza tramite leggi_vacanza e individuare id_scenario, categoria e id_voce. payload: {id_viaggio,id_scenario,categoria:trasporti|alloggi|pasti|altri_costi,id_voce}. Mostra costo sottratto, scenari interessati e se verra rimosso solo il collegamento oppure eliminata la voce.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('elimina_voce_scenario', 'Elimina una voce da uno scenario dopo conferma',
            'Operazione distruttiva: mostrare l anteprima e chiedere consenso esplicito. payload con id_viaggio, id_scenario, categoria, id_voce e expected_hash ricevuto dalla precedente anteprima; richiede confirm e request_id. Una voce condivisa e scollegata solo dallo scenario scelto; una voce usata esclusivamente da esso viene cancellata. Voci pagate protette.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false),
        mcp_tool('elenca_vacanze', 'Elenca vacanze API',
            'Elenca vacanze associate alla famiglia, importate tramite API.',
            mcp_schema(), true),
        mcp_tool('leggi_vacanza', 'Dettagli vacanza API',
            'Legge vacanza e alternative tramite id_viaggio autorizzato.',
            mcp_schema(['id_viaggio'=>['type'=>'integer','minimum'=>1]],['id_viaggio']), true),
        mcp_tool('anteprima_vacanza', 'Anteprima nuova vacanza',
            'Valida senza scrivere. payload: titolo, data_inizio/data_fine AAAA-MM-GG, persone, scenari array; scenario.nome, trasporti (tipo, descrizione, origine, destinazione, costo_volo_eur, costo_traghetto_eur, altri_costi_eur, note), alloggi (nome, indirizzo, checkin, checkout, costo_notte_eur, note), altri_costi (descrizione, importo_eur, note). Non inventare dati assenti.',
            mcp_schema(['payload'=>$payload],['payload']), true),
        mcp_tool('crea_vacanza', 'Crea vacanza',
            'Crea REALMENTE una vacanza con scenari. Chiamare solo dopo anteprima, riepilogo costi e approvazione esplicita dell’utente. Non inviare informazioni non confermate come prenotate.',
            mcp_schema(['payload'=>$payload,'confirm'=>$confirm,'request_id'=>$requestId],['payload','confirm','request_id']), false)
    ];
}
function mcp_request(string $path, string $verb, string $token, ?array $payload = null, ?string $requestId = null): array {
    if (!function_exists('curl_init')) throw new RuntimeException('Estensione PHP cURL non disponibile');
    $baseUrl = $GLOBALS['apiConfig']['mcp_rest_base_url'] ?? 'https://www.gestionefamiglia.it/Gestionale25/api/v1/';
    $parts = is_string($baseUrl) ? parse_url($baseUrl) : false;
    if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
        || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
        throw new RuntimeException('URL REST MCP non valido');
    }
    $url = rtrim($baseUrl, '/') . '/' . $path;
    $headers = ['Accept: application/json'];
    $jsonBody = $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
    if ($payload !== null) $headers[] = 'Content-Type: application/json; charset=utf-8';
    if ($requestId !== null) $headers[] = 'X-GF-Request-Id: ' . $requestId;
    if ($token !== '') {
        $headers[]='X-GF-Api-Key: ' . $token;
    } else {
        $key = $GLOBALS['apiConfig']['mcp_internal_key'] ?? '';
        if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/Di',$key)) throw new RuntimeException('Chiave interna MCP assente');
        $timestamp=(string)time();
        $canonicalPath = parse_url($url, PHP_URL_PATH);
        $signed=$timestamp . "\n" . $verb . "\n" . $canonicalPath . "\n" . hash('sha256',$jsonBody);
        $headers[]='X-GF-Internal-Time: ' . $timestamp;
        $headers[]='X-GF-Internal-Signature: ' . hash_hmac('sha256',$signed,hex2bin($key));
    }
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $verb,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_HEADER => false
    ]);
    if ($payload !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, $jsonBody);
    $result = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($result === false || $status === 0) throw new RuntimeException('REST API non raggiungibile: ' . $error);
    $json = json_decode($result, true);
    if (!is_array($json)) throw new RuntimeException('Risposta REST non JSON');
    if ($status >= 400) return ['success'=>false,'status'=>$status,'error'=>$json['error'] ?? 'Errore API'];
    return $json;
}

$raw = file_get_contents('php://input');
if (!is_string($raw) || strlen($raw) > 131072) api_error(413, 'Messaggio troppo grande');
$input = json_decode($raw, true);
if (!is_array($input) || ($input['jsonrpc'] ?? null) !== '2.0' || !is_string($input['method'] ?? null)) {
    mcp_failure(null, -32600, 'Richiesta JSON-RPC non valida');
}
$id = $input['id'] ?? null;
$method = $input['method'];
if ($id === null && str_starts_with($method, 'notifications/')) {
    http_response_code(202);
    exit;
}
if ($method === 'initialize') {
    mcp_json($id, [
        'result'=>[
            'protocolVersion'=>'2025-06-18',
            'capabilities'=>['tools'=>['listChanged'=>false]],
            'serverInfo'=>['name'=>'gestione-famiglia','version'=>'0.2.0'],
            'instructions'=>'Leggi e prepara liberamente. Prima di ogni modifica reale, mostra un riepilogo e chiedi il consenso esplicito dell’utente. Le anteprime non salvano dati. Per la spesa collegata al menu usare esclusivamente leggi_verifica_spesa, anteprima_spesa_relazionale e modifica_spesa_relazionale; le note non costituiscono associazioni.'
        ]
    ]);
}
if ($method === 'ping') mcp_json($id, ['result'=>(object)[]]);
if ($method === 'tools/list') mcp_json($id, ['result'=>['tools'=>mcp_tools()]]);
if ($method !== 'tools/call') mcp_failure($id, -32601, 'Metodo non supportato');

$params = $input['params'] ?? [];
if (!is_array($params) || !is_string($params['name'] ?? null)) mcp_failure($id,-32602,'Parametri non validi');
$name = $params['name'];
$args = $params['arguments'] ?? [];
if (!is_array($args)) mcp_failure($id,-32602,'Argomenti non validi');
$allowed = array_column(mcp_tools(),'name');
if (!in_array($name, $allowed, true)) mcp_failure($id,-32602,'Strumento non disponibile');
$write = in_array($name,['genera_menu_cene','modifica_organizzazione_bambini','modifica_spesa_relazionale','modifica_catalogo_menu','modifica_prodotto_spesa','crea_spesa','crea_vacanza','aggiungi_scenario','aggiorna_associazioni_spesa','aggiorna_scenario','aggiorna_scenari','modifica_date_vacanza','elimina_voce_scenario','modifica_menu_cene','modifica_movimento','modifica_collegamento_finanze'],true);
if ($write && ($args['confirm'] ?? null) !== true) mcp_failure($id,-32602,'Conferma esplicita obbligatoria');
if ($write && (!is_string($args['request_id'] ?? null) ||
    !preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $args['request_id']))) mcp_failure($id,-32602,'request_id mancante o non valido');
if (in_array($name,['anteprima_organizzazione_bambini','modifica_organizzazione_bambini','anteprima_spesa_relazionale','modifica_spesa_relazionale','anteprima_catalogo_menu','modifica_catalogo_menu','anteprima_modifica_spesa','modifica_prodotto_spesa','crea_spesa','crea_vacanza','anteprima_spesa','anteprima_vacanza','anteprima_aggiunta_scenario','aggiungi_scenario','anteprima_associazioni_spesa','aggiorna_associazioni_spesa','anteprima_aggiornamento_scenario','anteprima_aggiornamento_scenari','aggiorna_scenario','aggiorna_scenari','anteprima_modifica_date_vacanza','modifica_date_vacanza','anteprima_eliminazione_voce_scenario','elimina_voce_scenario','anteprima_modifica_menu_cene','modifica_menu_cene','anteprima_modifica_movimento','modifica_movimento','anteprima_collegamento_finanze','modifica_collegamento_finanze'],true) &&
    (!is_array($args['payload'] ?? null) || array_is_list($args['payload']))) mcp_failure($id,-32602,'payload JSON non valido');

try {
    if (in_array($name,['anteprima_generazione_menu_cene','genera_menu_cene'],true)) {
        $week=$args['week_start']??null;
        if (!is_string($week)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$week))
            mcp_failure($id,-32602,'Specificare week_start lunedì YYYY-MM-DD');
        // Costruzione server-side: i due strumenti non possono modificare piatti/master.
        $meal=array_key_exists('pasto',$args)?$args['pasto']:'cena';
        if(!in_array($meal,['cena','colazione','tutti'],true))mcp_failure($id,-32602,'pasto non valido');
        $args['payload']=['ambito'=>'settimana','week_start'=>$week,'operazioni'=>[],'genera'=>true,'pasto'=>$meal];
        if ($write) {
            $expected=$args['expected_hash']??null;
            if (!is_string($expected)||!preg_match('/^[a-f0-9]{64}$/D',$expected))
                mcp_failure($id,-32602,'expected_hash mancante o non valido');
            $args['payload']['expected_hash']=$expected;
        }
    }
    $file = in_array($name, ['leggi_lista_spesa','anteprima_spesa','crea_spesa'],true) ? 'spesa.php' : 'vacanze.php';
    if (in_array($name,['leggi_catalogo_piatti','anteprima_catalogo_menu','modifica_catalogo_menu'],true)) $file='menu_catalogo.php';
    if (in_array($name,['anteprima_spesa_relazionale','modifica_spesa_relazionale'],true)) $file='spesa_verifica.php';
    if ($name==='leggi_verifica_spesa') {
        $week=$args['week_start']??null;
        if(!is_string($week)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$week))mcp_failure($id,-32602,'Specificare week_start lunedì');
        $file='spesa_verifica.php?week_start='.rawurlencode($week);
    }
    if (in_array($name,['anteprima_modifica_spesa','modifica_prodotto_spesa'],true)) $file='spesa_modifica.php';
    if (in_array($name, ['anteprima_associazioni_spesa','aggiorna_associazioni_spesa'], true)) {
        $file = 'spesa_associazioni.php';
    }
    if (in_array($name, ['anteprima_aggiornamento_scenario','anteprima_aggiornamento_scenari','aggiorna_scenario','aggiorna_scenari'],true)) {
        $file='vacanze_scenari.php';
        $count=count($args['payload']['scenari'] ?? []);
        if (in_array($name,['anteprima_aggiornamento_scenario','aggiorna_scenario'],true) && $count !== 1) {
            mcp_failure($id,-32602,'Lo strumento singolo richiede esattamente uno scenario');
        }
    }
    if (in_array($name, ['anteprima_aggiunta_scenario','aggiungi_scenario'],true)) {
        $file='vacanze_scenario_crea.php';
    }
    if (in_array($name, ['anteprima_modifica_date_vacanza','modifica_date_vacanza'],true)) {
        $file='vacanze_date.php';
    }
    if (in_array($name,['anteprima_eliminazione_voce_scenario','elimina_voce_scenario'],true)) {
        $file='vacanze_voci_elimina.php';
    }
    if (in_array($name,['anteprima_modifica_menu_cene','modifica_menu_cene','anteprima_generazione_menu_cene','genera_menu_cene'],true)) {
        $file='menu_cene_modifica.php';
    }
    if (in_array($name, ['cerca_movimenti','leggi_movimento'], true)) {
        // OAuth tokens identify a single person. Family-level grants must not
        // expose that person's bank history to another authorized member.
        $ownerId = filter_var($apiConfig['movimenti_user_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$ownerId) mcp_failure($id, -32602, 'Lettura movimenti non configurata');
        if ($oauthAccess && (int)$oauthAccess['id_utente'] !== (int)$ownerId) mcp_failure($id, -32602, 'Utente non autorizzato ai movimenti');
        $file = 'movimenti.php';
        if ($name === 'leggi_movimento') {
            $src = $args['source'] ?? null;
            $movId = filter_var($args['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!in_array($src,['bilancio_uscite','bilancio_entrate','movimenti_revolut'],true) || !$movId) mcp_failure($id,-32602,'Fonte o ID movimento non valido');
            $file .= '?mode=detail&source=' . rawurlencode($src) . '&id=' . $movId;
        } else {
            $from = $args['from'] ?? null;
            $to = $args['to'] ?? null;
            if (!is_string($from) || !is_string($to) || !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D',$from) || !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D',$to)) mcp_failure($id,-32602,'Date obbligatorie YYYY-MM-DD');
            $query = ['from'=>$from,'to'=>$to];
            foreach (['q','source','limit','offset'] as $key) if (array_key_exists($key,$args)) $query[$key]=$args[$key];
            $file .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
    }
    if (in_array($name,['elenca_gruppi_movimenti','elenca_etichette_movimenti'],true)) {
        $ownerId = filter_var($apiConfig['movimenti_user_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$ownerId) mcp_failure($id,-32602,'Movimenti non configurati');
        if ($oauthAccess && (int)$oauthAccess['id_utente'] !== (int)$ownerId) mcp_failure($id,-32602,'Utente non autorizzato');
        $file='movimenti_cataloghi.php?mode=' . ($name==='elenca_gruppi_movimenti' ? 'gruppi' : 'etichette');
    }
    if (in_array($name,['anteprima_modifica_movimento','modifica_movimento'],true)) {
        $ownerId = filter_var($apiConfig['movimenti_user_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$ownerId) mcp_failure($id,-32602,'Modifica movimenti non configurata');
        if ($oauthAccess && (int)$oauthAccess['id_utente'] !== (int)$ownerId) mcp_failure($id,-32602,'Utente non autorizzato ai movimenti');
        $file='movimenti_modifica.php';
    }
    if (in_array($name,['elenca_finanze_collegabili','leggi_finanze_collegate','anteprima_collegamento_finanze','modifica_collegamento_finanze'],true)) {
        $ownerId = filter_var($apiConfig['movimenti_user_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$ownerId) mcp_failure($id,-32602,'Finanze personali non configurate');
        if ($oauthAccess && (int)$oauthAccess['id_utente'] !== (int)$ownerId) mcp_failure($id,-32602,'Utente non autorizzato alle finanze');
        $file='finanze_collegamenti.php';
        if ($name==='elenca_finanze_collegabili') {
            $file.='?tipo=catalogo';
        } elseif ($name==='leggi_finanze_collegate') {
            $tipo=$args['tipo'] ?? null;
            $finId=filter_var($args['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!in_array($tipo,['vacanza','salvadanaio','etichetta','evento'],true) || !$finId) mcp_failure($id,-32602,'Tipo o ID finanza non valido');
            $file.='?tipo='.rawurlencode($tipo).'&id='.$finId;
        }
    }
    if ($name === 'leggi_menu_master_cene') {
        $file='menu_cene_master.php';
    }
    if ($name === 'leggi_menu_master_colazioni') $file='menu_cene_master.php?pasto=colazione';
    if ($name === 'leggi_menu_settimanale') {
        $file = 'menu_cene.php';
        if (array_key_exists('week_start', $args)) {
            $week = $args['week_start'];
            if (!is_string($week) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $week)) {
                mcp_failure($id, -32602, 'week_start non valido: usare YYYY-MM-DD');
            }
            $file .= '?week_start=' . rawurlencode($week);
        }
        if(array_key_exists('pasti',$args)){
            if($args['pasti']!=='tutti')mcp_failure($id,-32602,'pasti deve essere tutti oppure omesso');
            $file.=(str_contains($file,'?')?'&':'?').'pasti=tutti';
        }
    }
    if (in_array($name,['leggi_calendario','leggi_organizzazione_bambini','verifica_copertura_bambini','anteprima_organizzazione_bambini','modifica_organizzazione_bambini'],true)) {
        $file='organizzazione_bambini.php';
        if (in_array($name,['leggi_calendario','leggi_organizzazione_bambini','verifica_copertura_bambini'],true)) {
            $from=$args['from']??null; $to=$args['to']??null;
            if (!is_string($from)||!is_string($to)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$from)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$to)) mcp_failure($id,-32602,'Date obbligatorie YYYY-MM-DD');
            $file.='?'.http_build_query(['from'=>$from,'to'=>$to],'','&',PHP_QUERY_RFC3986);
        }
    }
    $verb = in_array($name, ['anteprima_generazione_menu_cene','genera_menu_cene','anteprima_organizzazione_bambini','modifica_organizzazione_bambini','anteprima_spesa_relazionale','modifica_spesa_relazionale','anteprima_catalogo_menu','modifica_catalogo_menu','anteprima_modifica_spesa','modifica_prodotto_spesa','anteprima_spesa','crea_spesa','anteprima_vacanza','crea_vacanza','anteprima_aggiunta_scenario','aggiungi_scenario','anteprima_associazioni_spesa','aggiorna_associazioni_spesa','anteprima_aggiornamento_scenario','anteprima_aggiornamento_scenari','aggiorna_scenario','aggiorna_scenari','anteprima_modifica_date_vacanza','modifica_date_vacanza','anteprima_eliminazione_voce_scenario','elimina_voce_scenario','anteprima_modifica_menu_cene','modifica_menu_cene','anteprima_modifica_movimento','modifica_movimento','anteprima_collegamento_finanze','modifica_collegamento_finanze'],true) ? 'POST' : 'GET';
    if ($name === 'leggi_vacanza') {
        $vacId = filter_var($args['id_viaggio'] ?? null, FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$vacId) mcp_failure($id,-32602,'ID vacanza non valido');
        $file .= '?id=' . $vacId;
    }
    $payload = $verb === 'POST' ? $args['payload'] : null;
    if ($payload !== null) {
        unset($payload['dry_run']);
        $payload['dry_run'] = !$write;
    }
    if ($oauthAccess && !in_array($write ? 'family:write' : 'family:read', explode(' ', (string)$oauthAccess['scope']), true)) {
        mcp_failure($id, -32602, 'Permesso OAuth insufficiente');
    }
    $data = mcp_request($file, $verb, $_SERVER['HTTP_X_GF_API_KEY'] ?? '', $payload,
        $write ? $args['request_id'] : null);
    mcp_json($id,['result'=>['content'=>[['type'=>'text','text'=>json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
        'isError'=>($data['success'] ?? false) !== true]]);
} catch (Throwable $e) {
    error_log('MCP API error: ' . $e->getMessage());
    mcp_json($id,['result'=>['content'=>[['type'=>'text','text'=>'Operazione non riuscita: verifica API e log server.']], 'isError'=>true]]);
}

