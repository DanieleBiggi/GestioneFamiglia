CREATE TABLE IF NOT EXISTS turni_google_avvisi_sync (
    id_famiglia INT NOT NULL,
    motivo VARCHAR(255) NOT NULL,
    primo_errore DATETIME NOT NULL,
    ultimo_errore DATETIME NOT NULL,
    ultimo_invio DATETIME DEFAULT NULL,
    ultimo_tentativo DATETIME DEFAULT NULL,
    PRIMARY KEY (id_famiglia)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
