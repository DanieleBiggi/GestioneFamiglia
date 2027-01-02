# Modifica agentica del menu cene (settimana e master)

## Endpoint e strumenti
- REST: POST /api/v1/menu_cene_modifica.php con dry_run=true per anteprima, false dopo conferma.
- REST lettura: GET /api/v1/menu_cene.php?week_start=YYYY-MM-DD, GET /api/v1/menu_cene_master.php.
- MCP: leggi_menu_settimanale (esistente), leggi_menu_master_cene, anteprima_modifica_menu_cene, modifica_menu_cene, anteprima_generazione_menu_cene e genera_menu_cene.
- L'API associa la famiglia esclusivamente al contesto autenticato del server: familyId, mai id_famiglia dal payload.

## Generazione esplicita senza cambiare piatti
La pagina web genera già automaticamente i giorni mancanti quando si apre una settimana. La lettura REST/MCP rimane senza effetti collaterali. Per ottenere lo stesso salvataggio senza alterare il menu utilizzare:
- REST: POST /api/v1/menu_cene_modifica.php con `{"ambito":"settimana","week_start":"2027-01-04","operazioni":[],"genera":true,"dry_run":true}`. L'anteprima elenca giorni_da_generare (piatti e collegamenti), giorni_conservati, da_salvare e expected_hash. Dopo conferma inviare lo stesso payload con dry_run=false, expected_hash e X-GF-Request-Id univoco. Le operazioni vuote sono ammesse solo in questa modalità; la generazione del master è rifiutata.
- MCP: `anteprima_generazione_menu_cene({week_start})`, poi `genera_menu_cene({week_start,expected_hash,confirm:true,request_id})` dopo consenso esplicito. La risposta indica giorni_generati. Se tutti i giorni sono già salvati, una nuova anteprima segnala da_salvare=false e nessuna riga viene aggiunta. Una richiesta duplicata o con hash superato è rifiutata secondo il contratto esistente.
- I giorni esistenti, comprese note e riferimenti, rimangono invariati. I nuovi giorni mantengono gli ID del master; le associazioni spesa previste vengono agganciate solo se corrispondono esattamente. Prodotti, quantità e master non cambiano.
- La navigazione web e Verifica menù usano lo stesso helper ISO basato sul 4 gennaio e su date civili UTC per non slittare tra anni o con l'ora legale.

## Due ambiti obbligatori
- ambito=settimana e week_start=YYYY-MM-DD (lunedì): modifica unicamente menu_cene_settimanale per la famiglia e la settimana indicate. I cinque giorni sono salvati (inclusi quelli invariati e vuoti) così una visita successiva all'interfaccia non rigenera i giorni mancanti dal master.
- ambito=master, stagione=Estivo o Invernale e settimana_ciclo=1..4: salva una nuova versione del master relazionale per la famiglia API dopo l’attivazione. Le settimane già salvate conservano i piatti esistenti. Resta il ciclo di quattro settimane. Il master richiede una cena non vuota in ciascun giorno.

Per i pasti multipli e il master colazioni applicare le migrazioni indicate nelle sezioni Fase 1 e Fase 2.

## Formato operazioni
L'elenco contiene 1-30 operazioni:
- sostituisci: giorno, parte=cena|contorno (default cena), piatto (testo)
- aggiungi: stessi campi, accoda il piatto alla parte scelta usando " + ", senza duplicare un valore già presente identico
- elimina: giorno, parte opzionale, piatto opzionale; con piatto rimuove solo quel componente separato da " + "; senza piatto svuota la parte scelta. Il master rifiuta cene vuote.
- scambia: giorno, altro_giorno; senza parte scambia cena E contorno fra i due giorni; con parte scambia solo cena oppure contorno.

Conservare sempre il formato dei piatti separati da newline tra cena e contorno, perché la UI e la verifica menu-spesa lo usano.

### Esempio: anteprima singola settimana
~~~json
{
  "ambito":"settimana",
  "week_start":"2026-11-16",
  "operazioni":[
    {"azione":"sostituisci","giorno":"Lunedì","parte":"cena","piatto":"Pasta al pesto"},
    {"azione":"scambia","giorno":"Martedì","altro_giorno":"Giovedì"}
  ]
}
~~~

Gli strumenti MCP impostano dry_run automaticamente in base a preview o scrittura. L'anteprima restituisce modifiche per giorno (prima/dopo), origine, riferimento del ciclo, expected_hash e avvertenze.

### Esempio: anteprima master
~~~json
{
  "ambito":"master",
  "stagione":"Invernale",
  "settimana_ciclo":2,
  "operazioni":[{"azione":"sostituisci","giorno":"Venerdì","parte":"contorno","piatto":"Insalata mista"}]
}
~~~

Il master si ripete ogni quattro settimane per la stagione richiesta; questa modifica è PERMANENTE per le previsioni future ma non cambia settimane già salvate.

## Conferma e sicurezza
Leggere, preparare anteprima, mostrare cambiamenti prima/dopo e distinguere chiaramente l'ambito; chiedere conferma esplicita. Per il salvataggio ritrasmettere le stesse operazioni con expected_hash, confirm=true e request_id nuovo 16-64 caratteri. Senza hash o con dati cambiati dal momento dell'anteprima, la scrittura è rifiutata. L'ID richiesta impedisce riapplicazioni. Le scritture della singola settimana sono transazionali; i master usano il salvataggio transazionale nel database e il lock applicativo MySQL.

## Lista della spesa
Questa estensione NON elimina né riassegna automaticamente ingredienti già nella lista della spesa. Le associazioni relazionali sono distinte dalle note storiche, che restano soltanto suggerimenti da verificare. Dopo una modifica segnalare all'utente di verificare la lista, rieseguire la verifica menu e, se opportuno, usare gli strumenti di anteprima/aggiornamento delle associazioni già disponibili. Il master non aggiorna automaticamente né la spesa né le settimane materializzate.

## Deploy
Caricare su Aruba insieme api/mcp.php, api/v1/menu_cene_modifica.php, api/v1/menu_cene_master.php e api/v1/menu_cene_edit_helper.php, dopo backup. Per la correzione della navigazione pubblicare anche menu_cene.php, js/menu_week_shared.js, js/menu_cene.js, js/lista_spesa.js e js/verifica_menu_spesa.js. Riavviare/aggiornare discovery MCP.
Prima del merge/deploy verificare lint PHP 8.3, test unitari, famiglia errata, settimana non lunedì, stato hash obsoleto, request_id duplicato, master JSON non scrivibile, concorrenza e l'assenza di modifiche alla lista spesa. Non usare dati di produzione per test distruttivi.

## Fase 1: menù settimanale con più pasti
- Applicare una sola volta `sql/migrations/20270102_menu_pasti.sql` **prima** di pubblicare i file PHP/JS aggiornati (backup del database; non cancellare righe). La migrazione aggiunge pasto=cena di default alle righe e associazioni storiche; il master resta invariato. Dopo aver generato pasti non-cena non ripristinare file vecchi senza un piano di rollback dati.
- GET menu_cene.php?week_start=YYYY-MM-DD conserva la risposta legacy delle cinque cene; aggiungere `pasti=tutti` per i 21 slot. MCP leggi_menu_settimanale con pasti=tutti. Per il nuovo formato usare i collegamenti del singolo item, non la mappa legacy per giorno.
- POST menu_cene_modifica.php con ambito=settimana e pasto=colazione|pranzo|cena estende le operazioni a lunedì-domenica. Omettere pasto per compatibilità con le cinque cene feriali. La parte cena continua a significare piatto principale. Anteprima e conferma/hash/request_id invariati. Ogni richiesta riguarda un solo tipo di pasto; per più tipi usare richieste distinte. Scambi limitati allo stesso pasto.
- Nella fase 1, il master e la generazione esplicita salvavano esclusivamente le cinque cene feriali; con la fase 2 le colazioni si possono generare su richiesta. Nessuna generazione automatica di pranzi, colazioni o weekend. Gli slot manuali vuoti non vengono creati durante una lettura.
- La spesa associa per settimana, giorno, pasto, tipo, ordine e piatto; le chiavi delle cene storiche rimangono identiche. Le note storiche senza pasto sono suggerimenti per le cene soltanto. I filtri della pagina non limitano la lista della spesa.
- La UI usa il tema dell'app: cene di default, selettore dei pasti, navigazione settimanale, accesso alla spesa, import/export nel menu secondario. L'importazione legacy riguarda solo le cinque cene; esportazione web completa.
- Ricorrenze colazioni, master weekend e riepilogo di tutti i pasti in home rimangono fuori dalla fase 1.

## Master colazioni (fase 2)

- Migrazione additiva `sql/migrations/20270102_master_colazioni.sql` dopo la migrazione pasti. Il master delle colazioni parte vuoto, è separato dalle cene e contiene 4 settimane × 7 giorni per stagione. Stagioni e riferimento del ciclo condivisi con il master cene; modificarne l'ancoraggio influenza quindi anche le previsioni future delle colazioni.
- `GET api/v1/menu_cene_master.php?pasto=colazione` (MCP: `leggi_menu_master_colazioni`), senza effetti collaterali. Per le cene omettere il parametro oppure usare `pasto=cena`.
- `anteprima_modifica_menu_cene` / `modifica_menu_cene`: per entrambi i master usare `ambito=master`, `stagione=Estivo|Invernale`, `settimana_ciclo=1..4`, `pasto=cena|colazione`. Per retrocompatibilità il pasto omesso è cena. Cambiare piatti con le stesse operazioni e confermare con hash. Per colazione, `parte=cena` significa principale e `contorno` accompagnamento. I sette giorni possono restare vuoti; se presente un accompagnamento serve il principale. Le settimane salvate non vengono modificate.
- `anteprima_generazione_menu_cene` / `genera_menu_cene`: aggiungere `pasto=colazione` per anteprima e conferma della sola generazione colazioni; ometterlo per le cinque cene feriali. Nella fase 2 la colazione si generava su richiesta. Dalla fase 3, anche aprendo la pagina, si generano solo le colazioni configurate e non già salvate. La risposta distingue giorni da generare, conservati e non configurati. Un hash precedente a modifiche del master non è valido.
- REST equivalente: POST `menu_cene_modifica.php` con `{"ambito":"settimana","week_start":"2027-01-04","pasto":"colazione","genera":true,"operazioni":[],"dry_run":true}`; dopo conferma inviare lo stesso payload senza dry_run, con expected_hash e X-GF-Request-Id.
- Il master colazioni conserva testo. Durante la generazione i nomi esatti e univoci nel catalogo attivo vengono collegati, altrimenti restano testo libero. Il ricettario conserva procedure, non introduce ingredienti strutturati. La lista della spesa distingue previsioni e colazioni salvate, mantenendo le stesse chiavi per i riferimenti.
- UI: Configurazione → Master colazioni; Menù settimanale → generazione automatica dei master alla selezione della settimana (fase 3). Nessuna modifica alle cene, ai pranzi o ai prodotti della spesa.



## Fase 3: generazione automatica di tutti i master

- L'apertura della settimana genera le cene feriali e le colazioni configurate mancanti nella stessa transazione, anche se il filtro selezionato è Cene. Nessun master pranzi: non genera pranzi o cene del weekend. Le righe salvate, anche vuote, vengono sempre preservate. Nessuna nuova migrazione.
- GET REST/MCP con pasti=tutti mostra le colazioni previste dal master, senza salvare. I riferimenti della spesa sono validi anche prima del salvataggio, con chiavi identiche dopo la generazione. Nessun nuovo prodotto automatico.
- MCP: nelle due funzioni di generazione esistenti, `pasto=tutti` richiede entrambi i master, con anteprima unica (giorni_da_generare per giorno/pasto e per_pasto) e conferma con expected_hash e request_id. Il valore omesso resta cena per retrocompatibilità. Il salvataggio è atomico.
- L'editor REST/MCP usa le colazioni previste come base delle modifiche settimanali; cancellarne una salva un override vuoto, che non sarà rigenerato. La UI web non ha più il pulsante di generazione manuale; il vecchio endpoint rimane compatibile. Le cene restano la vista iniziale.
