-- PR 2: the master already accepts up to 500 characters per dish.
-- No data backfill: saved text without a link remains valid historical data.
ALTER TABLE menu_cene_piatti MODIFY nome VARCHAR(500) NOT NULL;
