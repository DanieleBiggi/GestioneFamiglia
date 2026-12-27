-- MySQL 5.6: additive, repeatable migration; existing meals are not changed.
SET @gf_add_menu_note = IF(
  EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='menu_cene_settimanale' AND COLUMN_NAME='note'),
  'SELECT 1',
  'ALTER TABLE menu_cene_settimanale ADD COLUMN note TEXT NULL AFTER piatto'
);
PREPARE gf_menu_note_stmt FROM @gf_add_menu_note;
EXECUTE gf_menu_note_stmt;
DEALLOCATE PREPARE gf_menu_note_stmt;
