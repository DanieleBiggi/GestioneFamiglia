-- Additiva, MySQL 5.6. Non inserisce orari di default.
CREATE TABLE IF NOT EXISTS bambini_orari_scuola (
 id INT NOT NULL AUTO_INCREMENT,
 id_famiglia INT NOT NULL,
 id_bambino INT NOT NULL,
 dal DATE NOT NULL, al DATE NOT NULL,
 giorni_mask TINYINT UNSIGNED NOT NULL,
 minuto_inizio SMALLINT UNSIGNED NOT NULL,
 minuto_fine SMALLINT UNSIGNED NOT NULL,
 custodia_inizio SMALLINT UNSIGNED NOT NULL,
 custodia_fine SMALLINT UNSIGNED NOT NULL,
 PRIMARY KEY (id), KEY idx_scuola_famiglia (id_famiglia,id_bambino,dal,al)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
