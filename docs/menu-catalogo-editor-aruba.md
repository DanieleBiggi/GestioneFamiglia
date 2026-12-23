# PR3 – Catalogo, ricettario, editor e API
Richiede PR1 e PR2, comprese le relative migrazioni. Nessuna nuova migrazione.
Pubblicare insieme i file PHP/JS modificati e nuovi, mantenendo i file di configurazione API e OAuth presenti su Aruba. Non sovrascrivere credenziali.
- Configurazione → Menù cene: Catalogo piatti, Ricettario, Menù Master.
- Inserimento multiplo per cena e contorni: digitare, usare Enter per il primo suggerimento, oppure scegliere «Usa testo libero». Il master crea le voci nuove nel catalogo; il settimanale mantiene testo libero senza ID.
- I piatti nel master attivo devono essere sostituiti prima di rinominarli/archiviarli. Le ricette archiviate non vengono esportate, ma i riferimenti non sono cancellati.
- GET api/v1/menu_catalogo.php: piatti e ricette, ID e stato.
- POST stesso endpoint: risorsa piatto/ricetta, azione crea/modifica/archivia/riattiva, id per elementi esistenti, campi nome/id_ricetta (piatto) o nome/istruzioni (ricetta).
- POST api/v1/spesa_modifica.php: azione modifica/elimina, id prodotto, campi nome/quantita/checked (booleano). Le note e associazioni storiche sono conservate in modifica; eliminando il prodotto si eliminano le associazioni. Per note/associazioni usare i servizi esistenti.
- Entrambi: dry_run:true per anteprima; ripetere il payload con expected_hash e X-GF-Request-Id unico per salvataggio.
- menu_cene_modifica.php accetta id_piatto opzionale in aggiungi/sostituisci, validato contro catalogo attivo.
- MCP: leggi_catalogo_piatti, anteprima_catalogo_menu, modifica_catalogo_menu, anteprima_modifica_spesa, modifica_prodotto_spesa. Le scritture richiedono consenso esplicito, confirm=true e request_id. Restano disponibili le funzioni preesistenti di master, menù, aggiunta spesa e associazioni. Aggiornare la connessione ChatGPT se non rileva i nuovi strumenti.
