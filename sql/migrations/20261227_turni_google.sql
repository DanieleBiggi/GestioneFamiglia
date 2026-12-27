-- Backup and maintenance window required; MySQL 5.6 DDL commits implicitly.
-- Verify there are no duplicate non-empty Google IDs in this family/other families before rollout.
ALTER TABLE turni_calendario ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS turni_google_state (
  id_famiglia INT NOT NULL PRIMARY KEY,
  last_success_at DATETIME NOT NULL,
  period_from DATE NOT NULL,
  period_to DATE NOT NULL,
  source_hash CHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS turni_google_archive (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_famiglia INT NOT NULL,
  id_turno INT NOT NULL,
  archived_at DATETIME NOT NULL,
  payload MEDIUMTEXT NOT NULL,
  KEY family_turno (id_famiglia,id_turno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
