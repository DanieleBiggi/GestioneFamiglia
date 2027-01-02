# Organizzazione bambini

Indipendente da turni/eventi; nessuna modifica al calendario Google, alle configurazioni di produzione o al campo storico id_utenti_bambini. I turni importati sono letti come contesto, mai come prova che un genitore sia disponibile. Le assegnazioni restano valide quando si reimportano/cambiano/cancellano turni. I dati storico-turno non sono migrati automaticamente: verificare gli accordi a mano prima di dismettere il campo.

## Attivazione dopo approvazione

1. Backup del database e verifica struttura effettiva. Eseguire `sql/migrations/20261227_organizzazione_bambini.sql` (additiva, tre tabelle InnoDB).
2. Deploy della PR. La Home resta funzionante se le nuove tabelle non sono ancora presenti; la vista Bambini richiede la migrazione.
3. Turni → Bambini → Aggiungi alla pianificazione → Configura nuovo bambino. Creare i profili dei figli (solo nome, senza obbligo di account).
4. Nell'anagrafica utenti attivare Disponibile per bambini per genitori e adulti autorizzati; la lista è circoscritta alla famiglia. I permessi riusano vista turni e modifica turni; la pagina verifica anche l'appartenenza effettiva alla famiglia.
5. Creare un periodo da coprire per ogni figlio, con fascia giornaliera desiderata. Le lacune sono calcolate nei periodi configurati e nei weekend automatici; fuori da questi intervalli, assenza di periodo non significa copertura.
6. Aprire ChatGPT e aggiornare la lista strumenti del plugin MCP se necessario. Verificare anteprima/salvataggio in ambiente di prova prima di usare dati veri.

## Operazioni

Giornate incluse, fuso Europe/Rome, intervalli semiaperti: 07:00–18:00 e 18:00–20:00 non si sovrappongono. La fine 24:00 è rappresentata da 1440 minuti; per giornate intere 00:00–24:00. Per un intervallo notturno, creare due fasce su date adiacenti. Le date escluse e giorni della settimana permettono ricorrenze finite. I profili sono espliciti e non desunti da età/account. I responsabili sono utenti con il flag già esistente.

## REST/MCP

GET `api/v1/organizzazione_bambini.php?from=2027-07-12&to=2027-07-25` (max 366 giorni) restituisce bambini, responsabili, turni, eventi, periodi, assegnazioni e fasce non confermate.
POST con dry_run=true restituisce dettaglio, rimozioni, conflitti, expected_hash. POST dry_run=false richiede stesso payload e expected_hash, X-GF-Request-Id univoco. L'MCP richiede anche confirm=true come per gli altri tool; l'utente deve approvare prima di salvare. I conflitti bloccano tutto il batch.

Esempio (ID dimostrativo, leggere catalogo per risolverlo):

```json
{"azione":"assegna","dal":"2027-07-12","al":"2027-07-25","id_responsabile":11,"inizio":"00:00","fine":"24:00"}
```

Omettere bambini per includere tutti i profili già configurati; altrimenti passare un array di ID. Per un cambio di persona, creare fasce distinte. Per modificare una fascia, includere sostituisci_ids con l'ID precedente nello stesso giorno e bambino, mostrando sempre le rimozioni. Per annullare, azione elimina_assegnazioni con ids e dal/al che contengono le righe. Le modifiche non coinvolgono Google. La verifica automatica di sovrapposizioni riguarda le assegnazioni del singolo figlio; la sovrapposizione con turni e impegni resta da valutare manualmente (manca un'identità lavoratore nel modello turni). Nessuna notifica automatica.

## Test

`php tests/organizzazione_bambini.php` verifica il modello; la variabile GF_B_TEST_DB abilita anche il test DB **su uno schema di test vuoto**, mai produzione. Workflow Organizzazione bambini con PHP 8.3/MySQL 5.6.

## Disponibilità ordinaria ed eccezioni (migrazione aggiuntiva)

Applicare `sql/migrations/20261228_bambini_disponibilita.sql` dopo la migrazione originale. Nessuna riscrittura di dati esistenti. Nel pannello Disponibilità ordinaria ed eccezioni, selezionare responsabilità dall'anagrafica abilitata. Configurare una regola fissa per il weekend di papà e una o più regole fisse per la notte, attribuite agli adulti effettivamente disponibili. Configurare UNA regola fuori turno per la persona cui appartiene il calendario turni condiviso, classificando ID dei tipi di lavoro e riposo esplicito e i margini prima/dopo (0–180 min). Nessuna regola viene attivata automaticamente. In modalità Google aggiornata, se il mese contiene almeno un turno ordinario importato (Matt/Mattina/Mattino, Pome/Pomeriggio, Notte) con orario valido, i giorni senza turni equivalgono a riposo (presupposto: pubblicazione mensile completa). La verifica interroga l'intero mese anche per una vista giornaliera. Mesi vuoti o contenenti soltanto corsi, ferie o altre tipologie non ordinarie, date fuori finestra, calendario obsoleto e tipi non classificati restano da verificare; in modalità manuale non si deduce riposo dagli spazi vuoti. Nessuna migrazione o conferma mensile. Per regole notturne che attraversano mezzanotte creare due fasce distinte, il turno lavorativo notturno invece viene considerato anche nel giorno seguente.

Le disponibilità valgono per tutti i bambini nei periodi da coprire e nei weekend automatici. Le assegnazioni (anche provvisorie) hanno precedenza: non sono sovrascritte né rimosse; se incompatibili con indisponibilità o orari noti si segnala il conflitto e la fascia non coperta. Tra più adulti disponibili, la visualizzazione sceglie un candidato deterministico per ID, non crea un accordo. Indisponibilità esplicita e lavoro noto prevalgono su disponibilità ordinaria o eccezionale. Le eccezioni sono finite (anche ferie); per cambiarle eliminare e ricreare con anteprima.

API/MCP: riutilizzare gli strumenti esistenti e la stessa conferma esplicita. Leggere catalogo e ID prima di scrivere. `crea_regola`: id_responsabile, modalita (fissa/fuori_turno), valida_dal, giorni_settimana, inizio/fine, dal/al per il periodo di anteprima; fuori_turno richiede tipi_lavoro e tipi_riposo (array di ID) e margine_prima/margine_dopo. Modifica tramite sostituisci_id esplicito. `crea_eccezione`: id_responsabile, dal/al, inizio/fine, disponibilita (disponibile/indisponibile), note. `elimina_regola` / `elimina_eccezione`: id, dal/al. Le regole sono permanenti dal giorno configurato; sostituzione/rimozione modifica anche il calcolo dei periodi storici a partire da tale data, senza alterare gli accordi salvati. L'anteprima mostra il risultato nel periodo indicato, non in tutto il futuro. Nessun aggiornamento di Google o dei turni.


## Avvisi e weekend (2026-12-29)

Con almeno una regola ordinaria attiva, o un'eccezione di indisponibilità, i weekend sono verificati per tutti i profili, senza creare righe in bambini_periodi. Le fasce richieste esplicite restano valide e sono unite a quelle del weekend. Nei feriali senza periodo, un'eccezione di indisponibilità segnala solo le possibili scoperture (`orari_scuola_non_configurati`), non prova che i bambini siano a casa. Per un giorno scolastico specifico configurare un periodo con le fasce effettive di custodia. La normale giornata feriale senza periodo/eccezione non genera avvisi. La Home consulta 60 giorni e aggrega le fasce; il dettaglio è nella pagina Bambini. Coperture e avvisi si ricalcolano alla lettura senza scritture; le assegnazioni restano intatte. Le variazioni Google sono consultabili dalla Home e dalla pagina Turni/Bambini; la presa visione condivisa avviene solo tramite pulsante nella pagina Bambini (permesso modifica turni e CSRF). REST/MCP GET restituiscono anche fasce_richieste, variazioni_turni e variazioni_disponibili. Le notifiche push/email sono opzionali (vedere configurazione sotto).

## Orari scolastici ricorrenti
Applicare `sql/migrations/20270101_bambini_scuola.sql`. Nessun orario viene inserito automaticamente. In Bambini > Gestisci pianificazione > Orari scolastici, selezionare il figlio, il periodo di validità (massimo 366 giorni), i giorni lun–ven, ingresso/uscita e la finestra nella quale verificare la custodia. Per un rientro pomeridiano creare una seconda configurazione con giorni distinti. I periodi di chiusura scolastica già registrati prevalgono e non sono eliminati; su giorni non configurati rimane la logica precedente. Preparare l'anteprima e confermare esplicitamente. Per modificare una configurazione esistente usare Modifica: rimozione e sostituzione avvengono insieme, previa conferma; la finestra di anteprima comprende vecchia e nuova validità (massimo 366 giorni).
L'API/MCP usa le stesse operazioni `crea_orario_scuola` (`id_bambino, dal, al, giorni_settimana, inizio, fine, custodia_inizio, custodia_fine`) e `elimina_orario_scuola` (`id, dal, al` con l'intera validità). Per sostituire: `sostituisci_id, validita_dal, validita_al` opzionali, con `dal/al` che comprendono entrambe le configurazioni. La lettura espone `orari_scuola` e `fasce_scuola`.

## Notifiche automatiche email e push
Applicare `sql/migrations/20270101_bambini_notifiche.sql`. Il cron già configurato di Turni Google gestisce anche gli avvisi bambini, senza modificare Google. Avvisi nuovi: variazioni non lette e fasce realmente da organizzare o assegnazioni incompatibili. Le disponibilità incerte e le coperture con sync obsoleta non generano email/push. I nuovi avvisi sono aggregati per destinatario e canale, con deduplicazione persistente; una scopertura risolta e poi ricomparsa può essere segnalata di nuovo. Il cron riprova un invio fallito; consegna esterna e registrazione DB non sono atomiche.
1. Email: nel file privato `config/turni_google.php` impostare `'bambini_alert_email' => 'INDIRIZZO_VERIFICATO'`; usa SMTP esistente. Opzionale `'bambini_alert_giorni' => 14` (1–60).
2. Push: su macchina PHP 8.2+ con curl, openssl, mbstring e Composer eseguire `composer install --working-dir=push --no-dev --optimize-autoloader` dalla radice del progetto. Sul server installare o distribuire anche `push/vendor`; non alterare vendor Google. Generare le chiavi VAPID una volta con `php -r "require 'push/vendor/autoload.php'; print_r(\\Minishlink\\WebPush\\VAPID::createVapidKeys());"`. Non pubblicare né inviare la chiave privata.
3. Nel file privato `config/turni_google.php` aggiungere `'bambini_push_enabled' => true` e `'bambini_push_vapid' => ['subject'=>'mailto:EMAIL_CONTATTO','publicKey'=>'CHIAVE_PUBBLICA','privateKey'=>'CHIAVE_PRIVATA']`. Verificare HTTPS e supporto Web Push del browser. In Bambini > Notifiche sul telefono premere Attiva su questo dispositivo e concedere il permesso. Ogni telefono si iscrive autonomamente; il pulsante Disattiva rimuove l'iscrizione dell'utente/famiglia attuale. Le notifiche sul blocco schermo sono generiche.
4. Collaudo produzione: verificare una variazione futura o una scopertura reale mediante il cron; verificare email e push in un dispositivo consenziente, poi ripetere il cron per confermare assenza di doppioni. Non cambiare i turni reali per il test senza autorizzazione. I canali sono disattivi finché non configurati.

## Coperture da rivedere dopo variazioni

Una variazione Google non letta che rende disponibile il genitore fuori turno in una fascia prima lavorativa produce un avviso consultivo in Home, nella pagina bambini e nelle letture REST/MCP (`avvisi_coperture_da_rivedere`) se vi sono assegnazioni o eccezioni di disponibilità di altri responsabili sovrapposte alle fasce di custodia. È distinto dalle scoperture e non rimuove accordi. La presa visione della variazione chiude il relativo avviso; i normali controlli di copertura restano attivi. Non aggiunge notifiche esterne.
