# Turni Google: attivazione su Aruba

Google Calendar è fonte dei turni, non dei dati organizzativi. Il processo automatico legge esclusivamente il calendario dedicato e non esegue scritture Google. Il vecchio endpoint GOOGLE sincronizza solo gli eventi familiari, mai i turni, anche in modalità manuale. Il nuovo pulsante richiama entrambe le procedure, anche se la lettura dei turni fallisce o richiede conferma. Il cron può sincronizzare anche gli eventi familiari, con procedura separata e attivazione esplicita nella configurazione privata.

## Prima della pubblicazione

1. Backup del database e dei file. Distribuire insieme tutti i PHP/JS della PR; nessuna attivazione del cron prima del collaudo.
2. Verificare su staging PHP 8.3/MySQL 5.6. Applicare una sola volta `sql/migrations/20261227_turni_google.sql` in manutenzione: ALTER converte la tabella turni da MyISAM a InnoDB; due nuove tabelle memorizzano stato e archivio di turni rimossi. Non eseguire DDL in una transazione. Verificare motori e conteggi.
3. Il service account già utilizzato per Calendar deve poter leggere **Turni neuro** (condivisione: visualizzare i dettagli). Preferibile ridurre il suo permesso su quel calendario a lettura, mantenendo separato il calendario Famiglia. Credenziali e configurazione non vanno pubblicate. La directory config è ignorata dal repository e protetta; verificare la protezione HTTP anche su Aruba.
4. Creare sul server `config/turni_google.php` (non caricare su GitHub). Esempio: sostituire i placeholder CON ID verificati in anagrafica, senza inventarli. Il calendario è quello già individuato, Turni neuro, verificare l'ID da impostazioni Google.
   
   ```php
   <?php
   return [
       'mode' => 'google',
       'family_id' => 0, // ID reale famiglia
       'calendar_id' => 'ID_CALENDARIO_TURNI_NEURO',
       'credentials' => __DIR__.'/service-account.json',
       'types' => [
           'Matt' => 0, // ID reale Mattina
           'Pome' => 0, // ID reale Pomeriggio
           // aggiungere riposo/ferie/notte solo dopo verifica
       ],
   ];
   ```
   I titoli sono confrontati senza distinzione di maiuscole e spazi ai bordi. Eventi non riconosciuti, ambigui o con durata non rappresentabile interrompono l'intero aggiornamento. Turni sovrapposti distinti vengono mantenuti. Gli eventi di giornata intera (es. Corso, Ferie o riposo) devono coprire un solo giorno e corrispondere a un tipo senza orario (NULL o 00:00–00:00). Il turno importato usa 00:00–00:00 come indicatore di orari non specificati; l'anagrafica non viene modificata. Un corso non è automaticamente riposo: le regole bambini distinguono solo i riposi esplicitamente configurati. Per la sola copertura bambini, una data senza turni è riposo se appartiene a un mese con almeno un turno ordinario importato (Matt/Mattina/Mattino, Pome/Pomeriggio, Notte) con orario valido, all'interno di una sincronizzazione valida; si assume che i turni siano pubblicati mensilmente e integralmente. Non si creano eventi di riposo.
5. Aprire Turni, premere l'icona delle frecce e verificare la prima anteprima (inserimenti, variazioni, archiviazioni). Il cron non applica la prima importazione senza questa conferma. La conferma è vincolata al riepilogo corrente tramite hash; se i dati cambiano occorre ripetere l'anteprima. Le corrispondenze per ID mantengono note e bambini. Per i turni preesistenti senza ID corrispondente si adotta la riga soltanto se coincide univocamente per data, tipo e orari. Le rimozioni locali sono archiviate, con metadati, nella tabella turni_google_archive; nessuna rimozione Google.
6. Verificare Home, calendario Turni, menu, organizzazione bambini e assegnazioni di custodia. Il periodo è mese attuale + due mesi successivi; storia e altri mesi non vengono riscritti. Se un ID ricompare fuori dal periodo o una cancellazione è massiva, il processo richiede una verifica o segnala il conflitto, anziché modificare automaticamente la storia.
7. Solo dopo l'importazione riuscita, in Aruba > Hosting Linux > Processi Cron > Aggiungi Cron, scegliere istruzione PHP e percorso `scripts/turni_google_cron.php` (percorso reale sotto Gestionale25); frequenza manuale `*/30 * * * *` (UTC). Verificare che il cron PHP effettivo usa CLI e supporta PHP 8.3; lo script è deliberatamente non raggiungibile via HTTP. Controllare almeno due esecuzioni e la data ultimo aggiornamento. Se il piano non supporta CLI, non pubblicare un endpoint senza autenticazione: verificare una soluzione alternativa protetta.

## Ripristino e sicurezza

Disattivare prima il cron, impostare `mode => 'manual'` nel file privato. Riappaiono i pulsanti Singola, Multipla, Importa; il pulsante Eventi Google mantiene la funzione eventi. Non viene riattivato l'export distruttivo dei turni. Per ripristinare dati archiviati usare il backup o verificare manualmente il JSON dell'archivio. Non cambiare modalità mentre la sincronizzazione è in corso.

Le scritture sono transazionali e serialize tra cron e pulsante. Se Google non risponde, o non è possibile leggere tutte le pagine, i dati precedenti e l'ultimo timestamp non sono modificati. Dopo un'ora senza successo, l'UI segnala dati obsoleti; le regole automatiche fuori turno non deducono disponibilità da turni non aggiornati o fuori finestra, ma conservano gli impedimenti già noti. Le assegnazioni manuali non vengono toccate.


## Avvisi variazioni (2026-12-29)

Applicare la migrazione additiva `sql/migrations/20261229_turni_google_variazioni.sql` prima del deploy. La sincronizzazione confronta gli insiemi giornalieri di tipo/orario durante la finestra già importata, anche se Google ricrea gli eventi con altri ID. Non registra variazioni sulla prima importazione, sui mesi appena entrati nella finestra o sui mesi senza turni ordinari validi nella precedente versione locale (per esempio con soli corsi). La prima pubblicazione mensile stabilisce il riferimento; dalle modifiche successive gli avvisi riprendono normalmente, anche per inserimenti, rimozioni e modifiche ai corsi. Se tutti i turni ordinari vengono rimossi, l'ultima rimozione è segnalata ma il mese ritorna da verificare. Una variazione e l'aggiornamento dei turni sono salvati nella stessa transazione. La presa visione è condivisa nella famiglia, idempotente e non modifica gli accordi. Prima della migrazione i turni continuano a funzionare ma lo storico non è disponibile.

Verificare su Aruba che la modalità Google e il cron siano attivi; verificare data ultimo successo, anteprima in sospeso e mapping reale dei titoli (ad esempio "Mattina", "Pomeriggio", non soltanto "Matt", "Pome"). Dopo la prima importazione verificare il 30 dicembre rispetto all'orario Google (07:00–13:45, non 12:30–19:42). Non sostituire gli orari Google con quelli anagrafici: sono ammessi turni personalizzati. In modalità manuale, cambiando tipo si propongono gli orari anagrafici; se un vecchio client invia entrambi gli orari precedenti identici, il server ripristina i default del nuovo tipo.

## Avvisi errori di sincronizzazione

Applicare `sql/migrations/20261230_turni_google_avvisi_sync.sql` prima del deploy. Per attivare l'email aggiungere nel file privato `config/turni_google.php` la chiave `'alert_email' => 'INDIRIZZO_PERSONALE'`. Il cron usa le credenziali SMTP private già configurate per le email di Gestione Famiglia, con verifica TLS attiva. Senza indirizzo, rimane l'avviso nella Home e in Turni. Non pubblicare credenziali o indirizzo su GitHub.

Un errore di sincronizzazione o una conferma necessaria genera un avviso per la famiglia; il cron invia una sola email per incidente, con promemoria dopo 24 ore se persiste. In caso di errore SMTP, riprova dopo almeno un'ora. Il motivo si aggiorna se cambia; il limite resta valido fino alla prima importazione riuscita. Le informazioni tecniche sensibili restano nei log del server. I tentativi manuali aggiornano l'avviso senza inviare email; il cron successivo invia se il problema persiste. Il successo reale (non l'anteprima) cancella l'avviso. Il timestamp del precedente successo e i turni rimangono invariati in caso di errore.

## Cron eventi Famiglia

Dopo aver distribuito i file, aggiungere `'family_events_auto' => true` a `config/turni_google.php` per attivare il calendario Famiglia nella stessa schedulazione (non occorre un secondo cron). Il calendario Famiglia è quello preesistente; è separato da Turni neuro e richiede i permessi di lettura e scrittura del service account già utilizzato. La famiglia destinataria è quella configurata in `family_id`. Il cron importa eventi del mese corrente e dei due successivi, esporta gli eventi locali senza ID Google e mantiene le regole già esistenti di tipologia e invitati. Non propaga cancellazioni o modifiche locali di eventi già associati, come nella sincronizzazione precedente. L'endpoint manuale elabora il mese mostrato e richiede sessione, appartenenza alla famiglia, permesso e token CSRF. Un errore o un'anteprima turni non impedisce il tentativo eventi; l'esito di ciascuna procedura è distinto nei log del cron. L'ultimo successo turni e le relative email non dipendono dagli eventi. Gli eventi invariati non generano una nuova riga di log di successo ogni mezz'ora. Prima dell'attivazione verificare con un aggiornamento manuale lo stato degli eventi, poi controllare due esecuzioni del cron.
