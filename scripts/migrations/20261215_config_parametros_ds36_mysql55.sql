-- SISPRO 15/12/2026 — MySQL 5.5.49 / controle_processos
-- Tabela nova usada pelo tema e pela análise orçamentária,
-- e colunas novas de supra_dataset_36_todos exigidas pelo
-- importador e por Notificações de Obras.
-- Idempotente: não recria coluna que já existe.

CREATE TABLE IF NOT EXISTS `config_parametros` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `chave` varchar(100) NOT NULL,
  `valor` text,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_config_parametros_chave` (`chave`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci;

DROP PROCEDURE IF EXISTS sispro_add_col_20261215;
DELIMITER //
CREATE PROCEDURE sispro_add_col_20261215(IN tbl VARCHAR(64), IN col VARCHAR(64), IN def TEXT)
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

CALL sispro_add_col_20261215('supra_dataset_36_todos', 'situacao_supervisao', 'VARCHAR(150) DEFAULT NULL');
CALL sispro_add_col_20261215('supra_dataset_36_todos', 'empresa_supervisora_atlas', 'VARCHAR(500) DEFAULT NULL');
CALL sispro_add_col_20261215('supra_dataset_36_todos', 'numero_sei_cronograma_vigente', 'VARCHAR(150) DEFAULT NULL');
CALL sispro_add_col_20261215('supra_dataset_36_todos', 'numero_sei_aprovacao_cronograma', 'VARCHAR(150) DEFAULT NULL');
CALL sispro_add_col_20261215('supra_dataset_36_todos', 'data_termino_servicos', 'DATE DEFAULT NULL');
CALL sispro_add_col_20261215('supra_dataset_36_todos', 'numero_sei_cronograma_vigente_atualizado', 'VARCHAR(150) DEFAULT NULL');
CALL sispro_add_col_20261215('supra_dataset_36_todos', 'data_termino_cronograma_obra_atualizado', 'DATE DEFAULT NULL');
CALL sispro_add_col_20261215('supra_dataset_36_todos', 'valor_previsto', 'DECIMAL(15,2) DEFAULT NULL');
CALL sispro_add_col_20261215('supra_dataset_36_todos', 'valor_executado', 'DECIMAL(15,2) DEFAULT NULL');

DROP PROCEDURE IF EXISTS sispro_add_col_20261215;

-- O importador insere sem informar id. Sem AUTO_INCREMENT o MySQL 5.5
-- grava 0 e a segunda linha quebra a PRIMARY (1062).
ALTER TABLE `supra_dataset_36_todos`
  MODIFY COLUMN `id` int(11) NOT NULL AUTO_INCREMENT;
