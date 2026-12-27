-- Additiva, eseguire dopo backup e prima del deploy. Non modifica turni/eventi.
CREATE TABLE IF NOT EXISTS bambini_profili (
  id INT NOT NULL AUTO_INCREMENT,
  id_famiglia INT NOT NULL,
  nome VARCHAR(80) NOT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_bambino_nome (id_famiglia,nome),
  UNIQUE KEY uq_bambino_famiglia (id_famiglia,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bambini_periodi (
  id INT NOT NULL AUTO_INCREMENT,
  id_famiglia INT NOT NULL,
  id_bambino INT NOT NULL,
  titolo VARCHAR(100) NOT NULL,
  dal DATE NOT NULL, al DATE NOT NULL,
  minuto_inizio SMALLINT UNSIGNED NOT NULL,
  minuto_fine SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (id), KEY idx_periodo (id_famiglia,dal,al),
  CONSTRAINT fk_bambini_periodi_profilo FOREIGN KEY (id_famiglia,id_bambino) REFERENCES bambini_profili(id_famiglia,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bambini_assegnazioni (
  id INT NOT NULL AUTO_INCREMENT,
  id_famiglia INT NOT NULL,
  id_bambino INT NOT NULL,
  id_responsabile INT NOT NULL,
  giorno DATE NOT NULL,
  minuto_inizio SMALLINT UNSIGNED NOT NULL,
  minuto_fine SMALLINT UNSIGNED NOT NULL,
  stato ENUM('da_confermare','confermato') NOT NULL,
  note VARCHAR(500) NOT NULL DEFAULT '',
  PRIMARY KEY (id), KEY idx_bambini_giorno (id_famiglia,giorno,id_bambino),
  UNIQUE KEY uq_bambini_fascia (id_famiglia,id_bambino,giorno,minuto_inizio,minuto_fine),
  CONSTRAINT fk_bambini_assegnazioni_profilo FOREIGN KEY (id_famiglia,id_bambino) REFERENCES bambini_profili(id_famiglia,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
