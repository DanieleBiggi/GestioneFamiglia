-- Master facoltativo delle colazioni, separato da quello delle cene (MySQL 5.6).
CREATE TABLE IF NOT EXISTS menu_colazioni_master (
 id_famiglia INT NOT NULL,
 stagioni_json MEDIUMTEXT NOT NULL,
 PRIMARY KEY (id_famiglia),
 FOREIGN KEY (id_famiglia) REFERENCES famiglie(id_famiglia)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
