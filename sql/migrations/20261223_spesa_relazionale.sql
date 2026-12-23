-- PR4: preserve the historical occurrence when a menu link is removed.
-- Apply once after 20261223_menu_settimanale.sql, after a database backup.
ALTER TABLE lista_spesa ADD COLUMN associazioni_esplicite TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE lista_spesa_associazioni
 ADD COLUMN week_start DATE DEFAULT NULL,
 ADD COLUMN giorno VARCHAR(20) DEFAULT NULL,
 ADD COLUMN tipo ENUM('principale','contorno','altro') DEFAULT NULL,
 ADD COLUMN ordine SMALLINT UNSIGNED DEFAULT NULL,
 ADD COLUMN nome_piatto VARCHAR(500) DEFAULT NULL,
 ADD COLUMN id_piatto_snapshot INT DEFAULT NULL,
 ADD COLUMN era_collegato TINYINT(1) NOT NULL DEFAULT 0,
 ADD KEY idx_spesa_assoc_week (id_lista_spesa,week_start);
UPDATE lista_spesa_associazioni a
 JOIN lista_spesa s ON s.id=a.id_lista_spesa
 JOIN menu_cene_piatti l ON l.id=a.id_menu_piatto
 JOIN menu_cene_settimanale m ON m.id=l.id_menu AND m.id_famiglia=s.id_famiglia
 JOIN piatti p ON p.id_piatto=l.id_piatto AND p.id_famiglia=s.id_famiglia
 SET a.week_start=m.week_start,a.giorno=m.giorno,a.tipo=l.tipo,a.ordine=l.ordine,
 a.nome_piatto=l.nome,a.id_piatto_snapshot=l.id_piatto,a.era_collegato=1,s.associazioni_esplicite=1;
ALTER TABLE lista_spesa_associazioni DROP FOREIGN KEY lista_spesa_associazioni_ibfk_2,
 MODIFY id_menu_piatto INT DEFAULT NULL,
 ADD CONSTRAINT fk_spesa_assoc_menu_piatto FOREIGN KEY (id_menu_piatto) REFERENCES menu_cene_piatti(id) ON DELETE SET NULL;
