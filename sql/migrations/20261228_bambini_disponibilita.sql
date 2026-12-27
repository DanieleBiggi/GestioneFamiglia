-- Additiva: applicare dopo backup; nessuna modifica alle tabelle esistenti.
CREATE TABLE IF NOT EXISTS bambini_regole (
  id INT NOT NULL AUTO_INCREMENT,
  id_famiglia INT NOT NULL,
  id_responsabile INT NOT NULL,
  modalita ENUM('fissa','fuori_turno') NOT NULL,
  valida_dal DATE NOT NULL,
  giorni_mask TINYINT UNSIGNED NOT NULL,
  minuto_inizio SMALLINT UNSIGNED NOT NULL,
  minuto_fine SMALLINT UNSIGNED NOT NULL,
  tipi_lavoro VARCHAR(1000) NOT NULL DEFAULT '',
  tipi_riposo VARCHAR(1000) NOT NULL DEFAULT '',
  margine_prima SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  margine_dopo SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id), KEY idx_bambini_regole_famiglia (id_famiglia,id_responsabile)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS bambini_eccezioni (
  id INT NOT NULL AUTO_INCREMENT,
  id_famiglia INT NOT NULL,
  id_responsabile INT NOT NULL,
  dal DATE NOT NULL,
  al DATE NOT NULL,
  minuto_inizio SMALLINT UNSIGNED NOT NULL,
  minuto_fine SMALLINT UNSIGNED NOT NULL,
  disponibilita ENUM('disponibile','indisponibile') NOT NULL,
  note VARCHAR(500) NOT NULL DEFAULT '',
  PRIMARY KEY (id), KEY idx_bambini_eccezioni_famiglia (id_famiglia,dal,al)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
