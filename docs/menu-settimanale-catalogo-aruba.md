# PR 2 · Collegamenti del menù settimanale

## Installazione su Aruba (dopo PR 1)
1. Verificare su staging PHP 8.3, MySQL 5.6 e il workflow Menù relazionale. Conservare un backup del database (incluso menu_cene_piatti e lista_spesa_associazioni), dei PHP/JS e dei JSON privati. Non eseguire sul sito in produzione durante il collaudo.
2. Verificare che sia stata applicata la migrazione della PR 1. In manutenzione applicare una volta `sql/migrations/20261223_menu_settimanale.sql`: estende solamente `menu_cene_piatti.nome` da 255 a 500 caratteri, per rispettare il limite del master. MySQL 5.6 effettua commit implicito per ALTER TABLE; verificare la colonna con SHOW CREATE TABLE.
3. Distribuire insieme i PHP e JS e aggiornare la cache del browser. Non occorre riscrivere le settimane storiche né ripetere la migrazione del master. Per le famiglie ancora sul JSON, le generazioni restano testuali finché non viene attivato il master: nessun ID inventato.
4. Collaudare generazione e giorno mancante, contorni multipli, selezione catalogo e testo libero, modifiche via REST/MCP ed esportazione. In particolare verificare il caso di una ricetta associata per ID con un nome differente dal testo del piatto.

## Comportamento
- Il testo della settimana resta lo snapshot visualizzato. I riferimenti sono separati (ID del piatto, nome dello snapshot, tipo, ordine). La generazione usa direttamente gli slot del master attivo.
- L'editor mantiene il textarea e permette di aggiungere/sostituire cena o contorno dal catalogo della famiglia. Nel testo libero, la prima riga rappresenta la cena e le righe successive i contorni, come nel precedente editor REST. Le occorrenze rimaste conservano il riferimento se riconoscibili; il testo nuovo non viene associato automaticamente. Il catalogo è consultabile soltanto in famiglia.
- Le modifiche REST/MCP mantengono lo schema esistente: le nuove descrizioni sono libere; gli scambi e i giorni materializzati conservano i riferimenti già noti. Le revisioni web e gli hash REST includono i collegamenti. Le importazioni da testo rimuovono i collegamenti del giorno importato.
- La ricerca per nome rimane per le occorrenze prive di ID; quelle collegate cercano esclusivamente la ricetta associata al piatto. Non si aggiungono ingredienti, quantità o voci della spesa. La rimozione di un riferimento rimuove le eventuali associazioni relazionali dipendenti come previsto dalla FK della PR 1; nessuna riga di lista_spesa viene cancellata.
- La scrittura di testo e riferimenti è atomica, serializzata per famiglia. Nessuna modifica al formato delle risposte REST/MCP; AJAX aggiunge catalogo, collegamenti e revisione.

## Rollback
Ripristinare PHP/JS della PR 1 in manutenzione, mantenendo la colonna allargata e le tabelle; non accorciare la colonna a 255 (i nomi lunghi verrebbero troncati). Non cancellare i dati settimanali. La PR 1 non aggiorna i riferimenti quando si modifica testo: se serve rimanere sulla PR 1, bloccare temporaneamente le modifiche della settimana oppure riallineare i riferimenti modificati prima della riattivazione della PR 2. Conservare gli export per verificare e ripristinare solo le associazioni effettivamente coinvolte.
