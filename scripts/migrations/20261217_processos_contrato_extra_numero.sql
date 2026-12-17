-- SISPRO — adiciona `processos.contrato_extra_numero`.
--
-- Introduzida no código em 07/12/2026 (commit 3685dcf, app/Models/ProcessoModel.php):
-- quando o processo usa um "contrato extra" (supra_dataset_36_todos, id com
-- OFFSET_EXTRA), o número do instrumento é gravado em `contrato_extra_numero`
-- e `contrato_id` fica NULL (protege a FK processos_ibfk_1). Essa migration
-- nunca foi criada junto — faltava em produção, causando
-- "column not found: contrato_extra_numero in field list" ao salvar/editar
-- processo com contrato extra.
--
-- Tipo espelha supra_dataset_36_todos.instrumento (varchar(255)).
-- Idempotente: não recria a coluna se já existir.

DROP PROCEDURE IF EXISTS sispro_add_col_20261217;
DELIMITER //
CREATE PROCEDURE sispro_add_col_20261217(IN tbl VARCHAR(64), IN col VARCHAR(64), IN def TEXT)
BEGIN
    IF NOT EXISTS (
      SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND COLUMN_NAME = col
    ) THEN
        SET @s = CONCAT('ALTER TABLE `', tbl, '` ADD COLUMN `', col, '` ', def);
        PREPARE stmt FROM @s;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END //
DELIMITER ;

CALL sispro_add_col_20261217('processos', 'contrato_extra_numero', 'VARCHAR(255) DEFAULT NULL AFTER contrato_id');

DROP PROCEDURE IF EXISTS sispro_add_col_20261217;
