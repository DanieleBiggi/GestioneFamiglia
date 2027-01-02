-- Phase 1: meals on seven days. Backup first; run once before deploy.
-- Existing identifiers and links are retained. The master stays dinner-only.
ALTER TABLE menu_cene_settimanale
 ADD COLUMN pasto ENUM('colazione','pranzo','cena') NOT NULL DEFAULT 'cena' AFTER giorno,
 DROP INDEX uk_menu_settimana_giorno_famiglia,
 ADD UNIQUE KEY uk_menu_settimana_giorno_pasto_famiglia (id_famiglia,week_start,giorno,pasto);
ALTER TABLE lista_spesa_associazioni
 ADD COLUMN pasto ENUM('colazione','pranzo','cena') NOT NULL DEFAULT 'cena' AFTER giorno;
