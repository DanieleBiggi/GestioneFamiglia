-- Additiva, nessun invio o iscrizione automatica.
CREATE TABLE IF NOT EXISTS bambini_push_iscrizioni (
 id INT NOT NULL AUTO_INCREMENT,
 id_famiglia INT NOT NULL,
 id_utente INT NOT NULL,
 endpoint_hash CHAR(64) CHARACTER SET ascii NOT NULL,
 iscrizione TEXT NOT NULL,
 PRIMARY KEY (id), UNIQUE KEY uq_push_endpoint (endpoint_hash),
 KEY idx_push_famiglia (id_famiglia,id_utente)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS bambini_notifiche_inviate (
 id_famiglia INT NOT NULL,
 destinatario CHAR(64) CHARACTER SET ascii NOT NULL,
 chiave CHAR(64) CHARACTER SET ascii NOT NULL,
 tipo ENUM('copertura','turno') NOT NULL,
 giorno DATE NOT NULL,
 inviato_il DATETIME NOT NULL,
 PRIMARY KEY (id_famiglia,destinatario,chiave),
 KEY idx_notifiche_giorno (id_famiglia,giorno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
