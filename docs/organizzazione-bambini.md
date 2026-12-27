# Organizzazione bambini

Indipendente da turni/eventi; nessuna modifica al calendario Google, alle configurazioni di produzione o al campo storico id_utenti_bambini. I turni importati sono letti come contesto, mai come prova che un genitore sia disponibile. Le assegnazioni restano valide quando si reimportano/cambiano/cancellano turni. I dati storico-turno non sono migrati automaticamente: verificare gli accordi a mano prima di dismettere il campo.

## Attivazione dopo approvazione

1. Backup del database e verifica struttura effettiva. Eseguire `sql/migrations/20261227_organizzazione_bambini.sql` (additiva, tre tabelle InnoDB).
2. Deploy della PR. La Home resta funzionante se le nuove tabelle non sono ancora presenti; la vista Bambini richiede la migrazione.
3. Turni → Bambini → Aggiungi alla pianificazione → Configura nuovo bambino. Creare i profili dei figli (solo nome, senza obbligo di account).
4. Nell'anagrafica utenti attivare Disponibile per bambini per genitori e adulti autorizzati; la lista è circoscritta alla famiglia. I permessi riusano vista turni e modifica turni; la pagina verifica anche l'appartenenza effettiva alla famiglia.
5. Creare un periodo da coprire per ogni figlio, con fascia giornaliera desiderata. Le lacune sono calcolate solo nei periodi configurati e solo rispetto agli accordi confermati; assenza di periodo non significa copertura.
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
