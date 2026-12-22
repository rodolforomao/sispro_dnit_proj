<?php
// app/Controllers/ImportadorController.php

require_once APP_PATH . '/Services/SqlParser.php';
require_once APP_PATH . '/Services/SqlValidator.php';

class ImportadorController {
    private $pdo;
    private $usuario_id;
    private $usuario_nome;

    public function __construct($pdo) {
        $this->pdo = $pdo;
        $this->usuario_id = isset($_SESSION['usuario_id']) ? $_SESSION['usuario_id'] : 0;
        $this->usuario_nome = isset($_SESSION['usuario_nome']) ? $_SESSION['usuario_nome'] : 'Sistema';
    }

    private function checkPermission() {
        $nivel = isset($_SESSION['usuario_nivel']) ? $_SESSION['usuario_nivel'] : 'leitor';
        if (!in_array($nivel, array('desenvolvedor', 'admin'))) {
            header('Location: index');
            exit;
        }
    }

    private function getUploadDir() {
        $candidates = array(
            APP_PATH . '/backups/sql_imports',
            rtrim(sys_get_temp_dir(), '/\\') . '/sispro_sql_imports',
        );
        foreach ($candidates as $dir) {
            if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
            if (is_dir($dir) && is_writable($dir)) { return $dir; }
        }
        throw new Exception('Nenhum diretório gravável para upload. Peça ao admin para criar '
            . APP_PATH . '/backups/sql_imports com chown www-data.');
    }

    private function ensureLogTable() {
        try {
            $this->pdo->exec("
                CREATE TABLE IF NOT EXISTS importacoes_sql_log (
                  id int(11) NOT NULL AUTO_INCREMENT,
                  usuario_id int(11) DEFAULT NULL,
                  usuario_nome varchar(100) DEFAULT NULL,
                  nome_arquivo varchar(255) NOT NULL,
                  hash_arquivo char(64) NOT NULL,
                  total_statements int(11) DEFAULT 0,
                  statements_executados int(11) DEFAULT 0,
                  linhas_afetadas int(11) DEFAULT 0,
                  status varchar(20) DEFAULT 'iniciando',
                  erro text,
                  tabelas_afetadas text,
                  backups_criados text,
                  skipped text,
                  ip varchar(45) DEFAULT NULL,
                  iniciado_em timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  finalizado_em datetime DEFAULT NULL,
                  PRIMARY KEY (id),
                  KEY idx_usuario (usuario_id),
                  KEY idx_data (iniciado_em)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci
            ");
        } catch (Throwable $e) { /* silencioso */ }
    }

    public function index() {
        $this->checkPermission();
        $this->ensureLogTable();

        $historico = array();
        try {
            $stmt = $this->pdo->query("SELECT * FROM importacoes_sql_log ORDER BY id DESC LIMIT 30");
            $historico = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { $historico = array(); }

        $usuario_nome = $this->usuario_nome;
        $usuario_nivel = isset($_SESSION['usuario_nivel']) ? $_SESSION['usuario_nivel'] : 'leitor';
        require APP_PATH . '/Views/importador_sql.php';
    }

    public function preview() {
        header('Content-Type: application/json; charset=utf-8');
        $this->checkPermission();

        if (empty($_FILES['arquivo']) || $_FILES['arquivo']['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(array('ok' => false, 'erro' => 'Nenhum arquivo enviado ou erro no upload'));
            exit;
        }
        if (!is_uploaded_file($_FILES['arquivo']['tmp_name'])) {
            echo json_encode(array('ok' => false, 'erro' => 'Upload inválido'));
            exit;
        }
        if ($_FILES['arquivo']['size'] > 20 * 1024 * 1024) {
            echo json_encode(array('ok' => false, 'erro' => 'Arquivo muito grande (máx 20MB)'));
            exit;
        }

        $sql = file_get_contents($_FILES['arquivo']['tmp_name']);
        if ($sql === false) {
            echo json_encode(array('ok' => false, 'erro' => 'Não foi possível ler o arquivo'));
            exit;
        }

        $parser = new SqlParser($sql);
        $statements = $parser->parse();
        if (empty($statements)) {
            echo json_encode(array('ok' => false, 'erro' => 'Nenhum statement encontrado no arquivo'));
            exit;
        }

        $tablesToCreate = array();
        foreach ($statements as $s) {
            if (preg_match('/^\s*CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`?([a-zA-Z0-9_]+)`?/i', $s, $m)) {
                $tablesToCreate[] = strtolower($m[1]);
            }
        }

        $validator = new SqlValidator();
        $validator->setContext(array('tables_to_be_created' => $tablesToCreate));

        $validacoes = array();
        $tabelasAfetadas = array();
        $temErro = false;
        $contagem = array('criar' => 0, 'alterar' => 0, 'inserir' => 0, 'atualizar' => 0, 'apagar' => 0, 'outros' => 0);

        foreach ($statements as $idx => $stmt) {
            $v = $validator->validate($stmt);
            $v['index'] = $idx;
            $v['preview'] = mb_substr(preg_replace('/\s+/', ' ', $stmt), 0, 140);
            $validacoes[] = $v;
            if (!$v['ok']) { $temErro = true; }
            if (!empty($v['tabela'])) { $tabelasAfetadas[$v['tabela']] = true; }

            if ($v['tipo'] === 'CREATE TABLE') { $contagem['criar']++; }
            elseif (in_array($v['tipo'], array('ALTER TABLE', 'CREATE INDEX', 'CREATE UNIQUE INDEX'))) { $contagem['alterar']++; }
            elseif (in_array($v['tipo'], array('INSERT', 'REPLACE'))) { $contagem['inserir']++; }
            elseif ($v['tipo'] === 'UPDATE') { $contagem['atualizar']++; }
            elseif (in_array($v['tipo'], array('DELETE', 'DROP TABLE'))) { $contagem['apagar']++; }
            else { $contagem['outros']++; }
        }

        try {
            $uploadDir = $this->getUploadDir();
        } catch (Throwable $e) {
            echo json_encode(array('ok' => false, 'erro' => $e->getMessage()));
            exit;
        }

        $token = bin2hex(random_bytes(16));
        $dest = $uploadDir . '/pending_' . $token . '.sql';
        if (!@move_uploaded_file($_FILES['arquivo']['tmp_name'], $dest)) {
            echo json_encode(array('ok' => false, 'erro' => 'Falha ao salvar arquivo temporário'));
            exit;
        }
        $meta = array(
            'token' => $token,
            'arquivo' => $_FILES['arquivo']['name'],
            'hash' => hash('sha256', $sql),
            'tamanho' => filesize($dest),
            'tabelas' => array_keys($tabelasAfetadas),
            'total_statements' => count($statements),
            'created_at' => time(),
            'usuario_id' => $this->usuario_id,
        );
        file_put_contents($uploadDir . '/pending_' . $token . '.meta.json', json_encode($meta));

        echo json_encode(array(
            'ok' => !$temErro,
            'erro' => $temErro ? 'Arquivo contém comandos não permitidos — corrija e tente novamente' : null,
            'token' => $token,
            'arquivo' => $_FILES['arquivo']['name'],
            'tamanho' => filesize($dest),
            'hash' => hash('sha256', $sql),
            'total_statements' => count($statements),
            'contagem' => $contagem,
            'tabelas_afetadas' => array_keys($tabelasAfetadas),
            'validacoes' => $validacoes,
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    public function executar() {
        header('Content-Type: application/json; charset=utf-8');
        $this->checkPermission();

        $token = isset($_POST['token']) ? preg_replace('/[^a-f0-9]/', '', $_POST['token']) : '';
        if ($token === '') {
            echo json_encode(array('ok' => false, 'erro' => 'Token ausente'));
            exit;
        }

        try {
            $uploadDir = $this->getUploadDir();
        } catch (Throwable $e) {
            echo json_encode(array('ok' => false, 'erro' => $e->getMessage()));
            exit;
        }

        $file = $uploadDir . '/pending_' . $token . '.sql';
        $metaFile = $uploadDir . '/pending_' . $token . '.meta.json';
        if (!is_file($file) || !is_file($metaFile)) {
            echo json_encode(array('ok' => false, 'erro' => 'Arquivo pendente não encontrado (expirado ou já executado)'));
            exit;
        }
        $meta = json_decode(file_get_contents($metaFile), true);
        $sql = file_get_contents($file);
        if (hash('sha256', $sql) !== $meta['hash']) {
            echo json_encode(array('ok' => false, 'erro' => 'Arquivo foi alterado após o preview'));
            exit;
        }

        // Re-validar (defesa em profundidade)
        $parser = new SqlParser($sql);
        $statements = $parser->parse();
        $tablesToCreate = array();
        foreach ($statements as $s) {
            if (preg_match('/^\s*CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`?([a-zA-Z0-9_]+)`?/i', $s, $m)) {
                $tablesToCreate[] = strtolower($m[1]);
            }
        }
        $validator = new SqlValidator();
        $validator->setContext(array('tables_to_be_created' => $tablesToCreate));
        $tabelasAfetadas = array();
        foreach ($statements as $s) {
            $v = $validator->validate($s);
            if (!$v['ok']) {
                echo json_encode(array('ok' => false, 'erro' => 'Validação falhou: ' . $v['erro']));
                exit;
            }
            if (!empty($v['tabela'])) { $tabelasAfetadas[$v['tabela']] = true; }
        }

        // Log início
        $this->ensureLogTable();
        $logId = 0;
        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO importacoes_sql_log
                (usuario_id, usuario_nome, nome_arquivo, hash_arquivo, total_statements, status, ip)
                VALUES (?, ?, ?, ?, ?, 'executando', ?)
            ");
            $stmt->execute(array(
                $this->usuario_id, $this->usuario_nome,
                $meta['arquivo'], $meta['hash'], count($statements),
                isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : null,
            ));
            $logId = (int)$this->pdo->lastInsertId();
        } catch (Throwable $e) { /* silencioso */ }

        // Backup das tabelas existentes que serão tocadas
        $backups = array();
        try {
            $backups = $this->criarBackups(array_keys($tabelasAfetadas));
        } catch (Throwable $e) {
            $this->logEnd($logId, 0, 0, 'Backup falhou: ' . $e->getMessage(), array_keys($tabelasAfetadas), array(), array());
            echo json_encode(array('ok' => false, 'erro' => 'Backup falhou (nada foi executado): ' . $e->getMessage()));
            exit;
        }

        // Execução (stop on first error)
        $executados = 0;
        $linhasAfetadas = 0;
        $erro = null;
        $skipped = array();
        @set_time_limit(120);

        foreach ($statements as $idx => $stmt) {
            try {
                // ✅ Normalização 0: pular ALTER TABLE ADD ... quando o objeto já existe
                $motivoSkip = $this->shouldSkipStatement($stmt);
                if ($motivoSkip !== null) {
                    $executados++;
                    $skipped[] = array('index' => $idx, 'motivo' => $motivoSkip);
                    continue;
                }

                // ✅ Normalização 1: CREATE TABLE → CREATE TABLE IF NOT EXISTS
                $stmtExec = $stmt;
                if (preg_match('/^\s*CREATE\s+TABLE\s+/i', $stmt)) {
                    $stmtExec = $this->normalizarCreateTable($stmt);
                }

                // ✅ Normalização 2: INSERT INTO → REPLACE INTO
                if (preg_match('/^\s*INSERT\s+INTO\s+/i', $stmt)) {
                    $stmtExec = $this->normalizarInsert($stmt);
                }

                $affected = $this->pdo->exec($stmtExec);
                $executados++;
                if ($affected !== false && $affected > 0) { $linhasAfetadas += $affected; }
            } catch (Throwable $e) {
                $erro = 'Statement #' . ($idx + 1) . ' falhou: ' . $e->getMessage();
                break;
            }
        }

        $this->logEnd($logId, $executados, $linhasAfetadas, $erro, array_keys($tabelasAfetadas), $backups, $skipped);

        $appliedDir = $uploadDir . '/applied';
        if (!is_dir($appliedDir)) { @mkdir($appliedDir, 0775, true); }
        $appliedName = date('Ymd_His') . '_' . substr($meta['hash'], 0, 12) . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $meta['arquivo']);
        @rename($file, $appliedDir . '/' . $appliedName);
        @unlink($metaFile);

        echo json_encode(array(
            'ok' => $erro === null,
            'executados' => $executados,
            'total' => count($statements),
            'linhas_afetadas' => $linhasAfetadas,
            'erro' => $erro,
            'backups' => $backups,
            'log_id' => $logId,
            'skipped' => $skipped,
            'arquivo_aplicado' => 'applied/' . $appliedName,
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * ✅ Normalização 1: CREATE TABLE → CREATE TABLE IF NOT EXISTS
     */
    private function normalizarCreateTable($stmt) {
        if (preg_match('/^\s*CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+/i', $stmt)) {
            return $stmt;
        }
        return preg_replace(
            '/^(\s*CREATE\s+TABLE)\s+/i',
            '$1 IF NOT EXISTS ',
            $stmt,
            1
        );
    }

    /**
     * ✅ Normalização 2: INSERT INTO → REPLACE INTO
     *    REPLACE = delete + insert quando PK/UNIQUE já existe (upsert).
     *    Evita erro 1062 de PK duplicada ao re-rodar o mesmo arquivo.
     *    NÃO altera:
     *      - INSERT IGNORE INTO (já ignora duplicatas)
     *      - INSERT ... ON DUPLICATE KEY UPDATE (upsert customizado)
     *      - REPLACE INTO (já é REPLACE)
     */
    private function normalizarInsert($stmt) {
        if (preg_match('/^\s*REPLACE\s+INTO\s+/i', $stmt)) {
            return $stmt;
        }
        if (preg_match('/^\s*INSERT\s+IGNORE\s+INTO\s+/i', $stmt)) {
            return $stmt;
        }
        if (preg_match('/ON\s+DUPLICATE\s+KEY\s+UPDATE/i', $stmt)) {
            return $stmt;
        }
        return preg_replace(
            '/^(\s*)INSERT\s+INTO\s+/i',
            '$1REPLACE INTO ',
            $stmt,
            1
        );
    }

    /**
     * ✅ Normalização 0: pular ALTER TABLE ADD ... quando o objeto já existe.
     *    MySQL 5.5 não tem ADD INDEX/KEY IF NOT EXISTS (isso é MariaDB),
     *    então o pulo é feito no PHP via information_schema.
     */
    private function shouldSkipStatement($stmt) {
        $stmt = trim($stmt);

        // ALTER TABLE x ADD [CONSTRAINT nome] PRIMARY KEY (...)
        if (preg_match('/^\s*ALTER\s+TABLE\s+`?([a-zA-Z0-9_]+)`?\s+ADD\s+(?:CONSTRAINT\s+\S+\s+)?PRIMARY\s+KEY\b/i', $stmt, $m)) {
            if ($this->tableHasPrimaryKey($m[1])) {
                return 'PRIMARY KEY já existe em ' . $m[1];
            }
        }

        // ALTER TABLE x ADD CONSTRAINT nome FOREIGN KEY ...
        if (preg_match('/^\s*ALTER\s+TABLE\s+`?([a-zA-Z0-9_]+)`?\s+ADD\s+CONSTRAINT\s+`?([a-zA-Z0-9_]+)`?\s+FOREIGN\s+KEY/i', $stmt, $m)) {
            if ($this->tableHasConstraint($m[1], $m[2])) {
                return 'Constraint ' . $m[2] . ' já existe em ' . $m[1];
            }
        }

        // ALTER TABLE x ADD [UNIQUE] [KEY|INDEX] nome (...)
        if (preg_match('/^\s*ALTER\s+TABLE\s+`?([a-zA-Z0-9_]+)`?\s+ADD\s+(?:UNIQUE\s+)?(?:KEY|INDEX)\s+`?([a-zA-Z0-9_]+)`?/i', $stmt, $m)) {
            if ($this->tableHasIndex($m[1], $m[2])) {
                return 'Índice ' . $m[2] . ' já existe em ' . $m[1];
            }
        }

        return null;
    }

    private function tableHasPrimaryKey($tabela) {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY'"
            );
            $stmt->execute(array($tabela));
            return ((int)$stmt->fetchColumn()) > 0;
        } catch (Throwable $e) { return false; }
    }

    private function tableHasIndex($tabela, $indice) {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?"
            );
            $stmt->execute(array($tabela, $indice));
            return ((int)$stmt->fetchColumn()) > 0;
        } catch (Throwable $e) { return false; }
    }

    private function tableHasConstraint($tabela, $constraint) {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?"
            );
            $stmt->execute(array($tabela, $constraint));
            return ((int)$stmt->fetchColumn()) > 0;
        } catch (Throwable $e) { return false; }
    }

    private function criarBackups($tabelas) {
        $backups = array();
        foreach ($tabelas as $tabela) {
            try {
                $st = $this->pdo->query("SHOW TABLES LIKE " . $this->pdo->quote($tabela));
                if (!$st->fetchColumn()) { continue; }
            } catch (Throwable $e) { continue; }
            $backupName = 'backup_' . $tabela . '_' . date('Ymd_His') . '_' . substr(md5(uniqid('', true)), 0, 4);
            $backupName = preg_replace('/[^a-zA-Z0-9_]/', '_', $backupName);
            $this->pdo->exec("DROP TABLE IF EXISTS `$backupName`");
            $this->pdo->exec("CREATE TABLE `$backupName` AS SELECT * FROM `$tabela`");
            $backups[] = $backupName;

            // Limpa backups antigos DEPOIS do create (se create falhar, antigo fica)
            $this->limparBackupsAntigos($tabela, $backupName);
        }
        return $backups;
    }

    /**
     * Remove backups antigos de uma tabela, mantendo apenas o mais recente.
     * Só remove tabelas que sigam o padrão backup_<tabela>_YYYYMMDD_HHMMSS_XXXX.
     */
    private function limparBackupsAntigos($tabela, $backupAtual) {
        $padrao = '/^backup_' . preg_quote($tabela, '/') . '_\d{8}_\d{6}_[a-f0-9]{4}$/';
        try {
            $stmt = $this->pdo->query("SHOW TABLES");
            $todas = $stmt->fetchAll(PDO::FETCH_COLUMN);
            foreach ($todas as $t) {
                if ($t === $backupAtual) { continue; }
                if (!preg_match($padrao, $t)) { continue; }
                try {
                    $tSeguro = str_replace('`', '', $t);
                    $this->pdo->exec("DROP TABLE IF EXISTS `$tSeguro`");
                } catch (Throwable $e) { /* segue */ }
            }
        } catch (Throwable $e) { /* silencioso */ }
    }

    private function logEnd($logId, $executados, $linhasAfetadas, $erro, $tabelas, $backups, $skipped) {
        if (!$logId) { return; }
        try {
            $status = $erro === null ? 'sucesso' : 'erro';
            $stmt = $this->pdo->prepare("
                UPDATE importacoes_sql_log
                SET statements_executados = ?, linhas_afetadas = ?, status = ?,
                    erro = ?, tabelas_afetadas = ?, backups_criados = ?, skipped = ?, finalizado_em = NOW()
                WHERE id = ?
            ");
            $stmt->execute(array(
                $executados, $linhasAfetadas, $status, $erro,
                json_encode($tabelas), json_encode($backups), json_encode($skipped), $logId,
            ));
        } catch (Throwable $e) { /* silencioso */ }
    }
}