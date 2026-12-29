-- Additive migration, MySQL 5.6; run after backup, before deployment.
CREATE TABLE IF NOT EXISTS turni_google_variazioni (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_famiglia INT NOT NULL,
  giorno DATE NOT NULL,
  tipo_variazione VARCHAR(16) NOT NULL,
  dati_precedenti TEXT NOT NULL,
  dati_nuovi TEXT NOT NULL,
  rilevato_il DATETIME NOT NULL,
  letto_il DATETIME NULL,
  KEY family_day (id_famiglia,giorno,id),
  KEY family_unread (id_famiglia,letto_il,giorno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
