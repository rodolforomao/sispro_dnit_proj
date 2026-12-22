<?php
// app/Controllers/BancoController.php
// Páginas A (estrutura) e B (criar tabela) — admin-only, read-only em A.

require_once APP_PATH . '/Services/SqlParser.php';

class BancoController {
    private $pdo;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    private function checkPermission() {
        $nivel = isset($_SESSION['usuario_nivel']) ? $_SESSION['usuario_nivel'] : 'leitor';
        if (!in_array($nivel, array('desenvolvedor', 'admin'))) {
            header('Location: index');
            exit;
        }
        if (empty($_SESSION['banco_csrf'])) {
            $_SESSION['banco_csrf'] = bin2hex(random_bytes(16));
        }
    }

    private function verifyCsrf() {
        if (empty($_POST['csrf']) || $_POST['csrf'] !== (isset($_SESSION['banco_csrf']) ? $_SESSION['banco_csrf'] : '')) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('ok' => false, 'erro' => 'CSRF inválido'));
            exit;
        }
    }

    private function isTableNameValid($name) {
        return (bool)preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', $name);
    }

    // ============================================================
    // A) LISTA DE TABELAS
    // ============================================================
    public function index() {
        $this->checkPermission();

        $tabelas = array();
        try {
            $stmt = $this->pdo->query("
                SELECT TABLE_NAME AS tabela,
                       ENGINE AS engine,
                       TABLE_ROWS AS linhas,
                       DATA_LENGTH AS data_length,
                       INDEX_LENGTH AS index_length,
                       TABLE_COLLATION AS collation
                FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_TYPE = 'BASE TABLE'
                ORDER BY TABLE_NAME
            ");
            $tabelas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { $tabelas = array(); }

        $totalTabelas = count($tabelas);
        $totalLinhas = 0;
        $totalBytes = 0;
        foreach ($tabelas as $t) {
            $totalLinhas += (int)$t['linhas'];
            $totalBytes += (int)$t['data_length'] + (int)$t['index_length'];
        }

        $csrf = $_SESSION['banco_csrf'];
        $usuario_nome = isset($_SESSION['usuario_nome']) ? $_SESSION['usuario_nome'] : 'Usuário';
        $usuario_nivel = isset($_SESSION['usuario_nivel']) ? $_SESSION['usuario_nivel'] : 'usuario';
        require APP_PATH . '/Views/banco_estrutura.php';
    }

    // ============================================================
    // A2) VER TABELA (estrutura + amostra)
    // ============================================================
    public function verTabela() {
        $this->checkPermission();

        $tabela = isset($_GET['tabela']) ? $_GET['tabela'] : '';
        if (!$this->isTableNameValid($tabela)) {
            header('Location: banco.php');
            exit;
        }

        $exists = false;
        try {
            $stmt = $this->pdo->prepare("SHOW TABLES LIKE ?");
            $stmt->execute(array($tabela));
            $exists = (bool)$stmt->fetchColumn();
        } catch (Throwable $e) { $exists = false; }

        if (!$exists) {
            header('Location: banco.php');
            exit;
        }

        $createSql = '';
        try {
            $stmt = $this->pdo->query("SHOW CREATE TABLE `$tabela`");
            $row = $stmt->fetch(PDO::FETCH_NUM);
            $createSql = isset($row[1]) ? $row[1] : '';
        } catch (Throwable $e) {
            $createSql = '-- Erro: ' . $e->getMessage();
        }

        $colunas = array();
        try {
            $stmt = $this->pdo->prepare("
                SELECT COLUMN_NAME AS coluna,
                       COLUMN_TYPE AS tipo,
                       IS_NULLABLE AS nullable,
                       COLUMN_DEFAULT AS default_valor,
                       COLUMN_KEY AS chave,
                       EXTRA AS extra,
                       COLUMN_COMMENT AS comentario
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                ORDER BY ORDINAL_POSITION
            ");
            $stmt->execute(array($tabela));
            $colunas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { $colunas = array(); }

        $info = array();
        try {
            $stmt = $this->pdo->prepare("
                SELECT ENGINE AS engine,
                       TABLE_ROWS AS linhas,
                       DATA_LENGTH AS data_length,
                       INDEX_LENGTH AS index_length,
                       TABLE_COLLATION AS collation,
                       CREATE_TIME AS create_time,
                       UPDATE_TIME AS update_time
                FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
            ");
            $stmt->execute(array($tabela));
            $info = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$info) { $info = array(); }
        } catch (Throwable $e) { $info = array(); }

        // Amostra (com máscara em colunas sensíveis)
        $amostra = array();
        $colunasOcultas = array();
        $erroAmostra = null;
        try {
            $stmt = $this->pdo->query("SELECT * FROM `$tabela` LIMIT 20");
            $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $sensCols = array();
            foreach ($colunas as $c) {
                $nameLower = strtolower($c['coluna']);
                foreach (array('senha', 'password', 'token', 'secret', 'pass') as $pat) {
                    if (strpos($nameLower, $pat) !== false) {
                        $sensCols[$c['coluna']] = true;
                        break;
                    }
                }
            }
            foreach ($rawRows as $r) {
                foreach ($r as $k => $v) {
                    if (isset($sensCols[$k]) && $v !== null && $v !== '') {
                        $r[$k] = '***';
                    }
                }
                $amostra[] = $r;
            }
            $colunasOcultas = array_keys($sensCols);
        } catch (Throwable $e) {
            $erroAmostra = $e->getMessage();
        }

        $colunasNaAmostra = array();
        if (!empty($amostra)) {
            $colunasNaAmostra = array_slice(array_keys($amostra[0]), 0, 30);
        }

        $csrf = $_SESSION['banco_csrf'];
        $usuario_nome = isset($_SESSION['usuario_nome']) ? $_SESSION['usuario_nome'] : 'Usuário';
        $usuario_nivel = isset($_SESSION['usuario_nivel']) ? $_SESSION['usuario_nivel'] : 'usuario';
        require APP_PATH . '/Views/banco_estrutura_ver.php';
    }

    // ============================================================
    // A3) EXPORTAR ESTRUTURA EM .sql
    // ============================================================
    public function exportar() {
        $this->checkPermission();

        $tabelas = array();
        try {
            $stmt = $this->pdo->query("SHOW TABLES");
            $tabelas = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Erro: ' . $e->getMessage();
            exit;
        }

        $dbName = $this->pdo->query("SELECT DATABASE()")->fetchColumn();

        $output  = "-- SISPRO - Export de estrutura\n";
        $output .= "-- Database: $dbName\n";
        $output .= "-- Data: " . date('Y-m-d H:i:s') . "\n";
        $output .= "-- Tabelas: " . count($tabelas) . "\n\n";

        foreach ($tabelas as $t) {
            $output .= "-- -----------------------------------------------------\n";
            $output .= "-- Tabela: $t\n";
            $output .= "-- -----------------------------------------------------\n";
            try {
                $stmt = $this->pdo->query("SHOW CREATE TABLE `$t`");
                $row = $stmt->fetch(PDO::FETCH_NUM);
                $output .= (isset($row[1]) ? $row[1] : '') . ";\n\n";
            } catch (Throwable $e) {
                $output .= "-- ERRO ao exportar $t: " . $e->getMessage() . "\n\n";
            }
        }

        $filename = 'estrutura_' . $dbName . '_' . date('Ymd_His') . '.sql';
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($output));
        echo $output;
        exit;
    }

    // ============================================================
    // A4) DIFF (upload .sql do dev → compara com prod)
    // ============================================================
    public function diff() {
        header('Content-Type: application/json; charset=utf-8');
        $this->checkPermission();
        $this->verifyCsrf();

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

        $estadoDev = $this->parseEstrutura($sql);
        $estadoProd = $this->getEstadoAtual();
        $diff = $this->calcularDiff($estadoDev, $estadoProd);

        echo json_encode(array(
            'ok' => true,
            'resumo' => $diff['resumo'],
            'diferencas' => $diff['diferencas'],
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function parseEstrutura($sql) {
        $parser = new SqlParser($sql);
        $statements = $parser->parse();

        $tabelas = array();
        foreach ($statements as $stmt) {
            if (!preg_match('/^\s*CREATE\s+TABLE/i', $stmt)) { continue; }
            if (!preg_match('/CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`?([a-zA-Z0-9_]+)`?/i', $stmt, $m)) { continue; }
            $tabela = $m[1];

            $openParen = strpos($stmt, '(');
            $closeParen = strrpos($stmt, ')');
            if ($openParen === false || $closeParen === false) { continue; }

            $body = substr($stmt, $openParen + 1, $closeParen - $openParen - 1);
            $lines = $this->splitTopLevel($body);

            $colunas = array();
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '') { continue; }
                if (preg_match('/^(PRIMARY\s+KEY|UNIQUE\s+KEY|UNIQUE\s+INDEX|KEY|INDEX|CONSTRAINT|FULLTEXT|SPATIAL)\b/i', $line)) { continue; }
                if (preg_match('/^`?([a-zA-Z0-9_]+)`?\s+/', $line, $cm)) {
                    $colunas[$cm[1]] = true;
                }
            }

            $tabelas[$tabela] = array('colunas' => array_keys($colunas));
        }

        return $tabelas;
    }

    private function splitTopLevel($body) {
        $result = array();
        $current = '';
        $depth = 0;
        $inString = null;
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($inString !== null) {
                $current .= $ch;
                if ($ch === $inString && ($i === 0 || $body[$i - 1] !== '\\')) { $inString = null; }
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $inString = $ch;
                $current .= $ch;
                continue;
            }
            if ($ch === '(') { $depth++; $current .= $ch; continue; }
            if ($ch === ')') { $depth--; $current .= $ch; continue; }
            if ($ch === ',' && $depth === 0) {
                $result[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        if (trim($current) !== '') { $result[] = $current; }
        return $result;
    }

    private function getEstadoAtual() {
        $tabelas = array();
        try {
            $stmt = $this->pdo->query("SHOW TABLES");
            $lista = $stmt->fetchAll(PDO::FETCH_COLUMN);
            foreach ($lista as $t) { $tabelas[$t] = array('colunas' => array()); }

            $stmt = $this->pdo->query("
                SELECT TABLE_NAME AS tabela, COLUMN_NAME AS coluna
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                ORDER BY TABLE_NAME, ORDINAL_POSITION
            ");
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (isset($tabelas[$r['tabela']])) {
                    $tabelas[$r['tabela']]['colunas'][] = $r['coluna'];
                }
            }
        } catch (Throwable $e) { /* silencioso */ }
        return $tabelas;
    }

    private function calcularDiff($dev, $prod) {
        $tabelas_so_em_dev = array();
        $tabelas_so_em_prod = array();
        $colunas_so_em_dev = array();
        $colunas_so_em_prod = array();
        $tabelas_iguais = 0;

        foreach ($dev as $t => $info) {
            if (!isset($prod[$t])) {
                $tabelas_so_em_dev[] = $t;
                continue;
            }
            $colsDev = $info['colunas'];
            $colsProd = $prod[$t]['colunas'];

            $faltandoEmProd = array_values(array_diff($colsDev, $colsProd));
            $faltandoEmDev = array_values(array_diff($colsProd, $colsDev));

            if (!empty($faltandoEmProd)) { $colunas_so_em_dev[$t] = $faltandoEmProd; }
            if (!empty($faltandoEmDev)) { $colunas_so_em_prod[$t] = $faltandoEmDev; }
            if (empty($faltandoEmProd) && empty($faltandoEmDev)) { $tabelas_iguais++; }
        }

        foreach ($prod as $t => $info) {
            if (!isset($dev[$t])) { $tabelas_so_em_prod[] = $t; }
        }

        $sumColsDev = 0;
        foreach ($colunas_so_em_dev as $arr) { $sumColsDev += count($arr); }
        $sumColsProd = 0;
        foreach ($colunas_so_em_prod as $arr) { $sumColsProd += count($arr); }

        return array(
            'resumo' => array(
                'tabelas_dev' => count($dev),
                'tabelas_prod' => count($prod),
                'tabelas_so_em_dev' => count($tabelas_so_em_dev),
                'tabelas_so_em_prod' => count($tabelas_so_em_prod),
                'colunas_so_em_dev' => $sumColsDev,
                'colunas_so_em_prod' => $sumColsProd,
                'tabelas_iguais' => $tabelas_iguais,
            ),
            'diferencas' => array(
                'tabelas_so_em_dev' => $tabelas_so_em_dev,
                'tabelas_so_em_prod' => $tabelas_so_em_prod,
                'colunas_so_em_dev' => $colunas_so_em_dev,
                'colunas_so_em_prod' => $colunas_so_em_prod,
            ),
        );
    }

    // ============================================================
    // B) CRIAR TABELA
    // ============================================================
    public function criar() {
        $this->checkPermission();

        $csrf = $_SESSION['banco_csrf'];
        $usuario_nome = isset($_SESSION['usuario_nome']) ? $_SESSION['usuario_nome'] : 'Usuário';
        $usuario_nivel = isset($_SESSION['usuario_nivel']) ? $_SESSION['usuario_nivel'] : 'usuario';
        require APP_PATH . '/Views/banco_criar_tabela.php';
    }

    public function previewDdl() {
        header('Content-Type: application/json; charset=utf-8');
        $this->checkPermission();
        $this->verifyCsrf();

        $payload = isset($_POST['data']) ? json_decode($_POST['data'], true) : null;
        if (!is_array($payload)) {
            echo json_encode(array('ok' => false, 'erro' => 'Payload inválido'));
            exit;
        }

        $resultado = $this->buildDdl($payload);
        if (!$resultado['ok']) {
            echo json_encode(array('ok' => false, 'erro' => $resultado['erro']));
            exit;
        }

        echo json_encode(array(
            'ok' => true,
            'ddl' => $resultado['ddl'],
            'avisos' => $resultado['avisos'],
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    public function criarExecutar() {
        header('Content-Type: application/json; charset=utf-8');
        $this->checkPermission();
        $this->verifyCsrf();

        $payload = isset($_POST['data']) ? json_decode($_POST['data'], true) : null;
        if (!is_array($payload)) {
            echo json_encode(array('ok' => false, 'erro' => 'Payload inválido'));
            exit;
        }

        $resultado = $this->buildDdl($payload);
        if (!$resultado['ok']) {
            echo json_encode(array('ok' => false, 'erro' => $resultado['erro']));
            exit;
        }

        $tableName = $resultado['table'];
        try {
            $stmt = $this->pdo->prepare("SHOW TABLES LIKE ?");
            $stmt->execute(array($tableName));
            if ($stmt->fetchColumn()) {
                echo json_encode(array('ok' => false, 'erro' => "Tabela '$tableName' já existe em produção"));
                exit;
            }
        } catch (Throwable $e) {
            echo json_encode(array('ok' => false, 'erro' => 'Erro ao verificar tabela: ' . $e->getMessage()));
            exit;
        }

        try {
            $this->pdo->exec($resultado['ddl']);

            // Auditoria
            try {
                if (!class_exists('LogModel') && is_file(APP_PATH . '/Models/ProcessoModel.php')) {
                    require_once APP_PATH . '/Models/ProcessoModel.php';
                }
                if (class_exists('LogModel')) {
                    $log = new LogModel($this->pdo);
                    $log->registrar(
                        isset($_SESSION['usuario_id']) ? $_SESSION['usuario_id'] : null,
                        isset($_SESSION['usuario_nome']) ? $_SESSION['usuario_nome'] : 'Sistema',
                        'criar_tabela',
                        'banco_dados',
                        null, null,
                        array('tabela' => $tableName, 'ddl' => $resultado['ddl'])
                    );
                }
            } catch (Throwable $e) { /* silencioso */ }

            echo json_encode(array(
                'ok' => true,
                'table' => $tableName,
                'ddl' => $resultado['ddl'],
                'avisos' => $resultado['avisos'],
            ), JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            echo json_encode(array(
                'ok' => false,
                'erro' => 'Erro ao criar tabela: ' . $e->getMessage(),
                'ddl' => $resultado['ddl'],
            ), JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    private function buildDdl($payload) {
        $avisos = array();

        $tableName = isset($payload['table_name']) ? trim($payload['table_name']) : '';
        if (!$this->isTableNameValid($tableName)) {
            return array('ok' => false, 'erro' => "Nome de tabela inválido: '$tableName'");
        }

        $engine = isset($payload['engine']) ? strtoupper(trim($payload['engine'])) : 'INNODB';
        if (!in_array($engine, array('INNODB', 'MYISAM'))) {
            return array('ok' => false, 'erro' => "Engine inválido: $engine");
        }

        $charset = isset($payload['charset']) ? strtolower(trim($payload['charset'])) : 'utf8';
        if (!in_array($charset, array('utf8', 'latin1', 'ascii'))) {
            return array('ok' => false, 'erro' => "Charset inválido: $charset");
        }

        $columns = isset($payload['columns']) && is_array($payload['columns']) ? $payload['columns'] : array();
        if (empty($columns)) {
            return array('ok' => false, 'erro' => 'Pelo menos uma coluna é necessária');
        }
        if (count($columns) > 100) {
            return array('ok' => false, 'erro' => 'Máximo 100 colunas por tabela');
        }

        $colDdls = array();
        $pkCols = array();
        $autoIncCount = 0;
        $colNames = array();

        foreach ($columns as $idx => $col) {
            $colName = trim(isset($col['name']) ? $col['name'] : '');
            if (!$this->isTableNameValid($colName)) {
                return array('ok' => false, 'erro' => "Coluna #" . ($idx + 1) . ": nome inválido ('$colName')");
            }
            if (isset($colNames[$colName])) {
                return array('ok' => false, 'erro' => "Coluna duplicada: '$colName'");
            }
            $colNames[$colName] = true;

            $r = $this->buildColumnDdl($col, $colName);
            if (!$r['ok']) {
                return array('ok' => false, 'erro' => $r['erro']);
            }
            $colDdls[] = $r['ddl'];
            if (!empty($col['pk'])) { $pkCols[] = $colName; }
            if (!empty($col['auto_increment'])) { $autoIncCount++; }
        }

        if ($autoIncCount > 1) {
            return array('ok' => false, 'erro' => 'Apenas 1 coluna pode ter AUTO_INCREMENT');
        }
        if ($autoIncCount === 1 && empty($pkCols)) {
            return array('ok' => false, 'erro' => 'Coluna AUTO_INCREMENT precisa ser PRIMARY KEY');
        }

        $indexDdls = array();
        $indexes = isset($payload['indexes']) && is_array($payload['indexes']) ? $payload['indexes'] : array();
        $indexNames = array();

        foreach ($indexes as $idx => $ix) {
            $ixName = trim(isset($ix['name']) ? $ix['name'] : '');
            if (!$this->isTableNameValid($ixName)) {
                return array('ok' => false, 'erro' => "Índice #" . ($idx + 1) . ": nome inválido ('$ixName')");
            }
            if (isset($indexNames[$ixName])) {
                return array('ok' => false, 'erro' => "Índice duplicado: '$ixName'");
            }
            $indexNames[$ixName] = true;

            $ixColsStr = trim(isset($ix['columns']) ? $ix['columns'] : '');
            if ($ixColsStr === '') {
                return array('ok' => false, 'erro' => "Índice '$ixName': colunas obrigatórias");
            }
            $ixCols = array_map('trim', explode(',', $ixColsStr));
            foreach ($ixCols as $c) {
                if (!isset($colNames[$c])) {
                    return array('ok' => false, 'erro' => "Índice '$ixName': coluna '$c' não existe na tabela");
                }
            }

            $unique = !empty($ix['unique']);
            $colsEscaped = array();
            foreach ($ixCols as $c) { $colsEscaped[] = '`' . $c . '`'; }
            $indexDdls[] = ($unique ? 'UNIQUE KEY ' : 'KEY ') . '`' . $ixName . '` (' . implode(',', $colsEscaped) . ')';
        }

        if (!empty($pkCols)) {
            $pkEscaped = array();
            foreach ($pkCols as $c) { $pkEscaped[] = '`' . $c . '`'; }
            $indexDdls[] = 'PRIMARY KEY (' . implode(',', $pkEscaped) . ')';
        }

        $allLines = array_merge($colDdls, $indexDdls);

        $ddl  = "CREATE TABLE IF NOT EXISTS `$tableName` (\n  ";
        $ddl .= implode(",\n  ", $allLines);
        $ddl .= "\n) ENGINE=$engine DEFAULT CHARSET=$charset COLLATE={$charset}_general_ci";

        return array(
            'ok' => true,
            'ddl' => $ddl,
            'table' => $tableName,
            'avisos' => $avisos,
        );
    }

    private function buildColumnDdl($col, $name) {
        $type = strtolower(trim(isset($col['type']) ? $col['type'] : ''));
        $size = isset($col['size']) ? trim((string)$col['size']) : '';
        $size2 = isset($col['size2']) ? trim((string)$col['size2']) : '';
        $nullable = !empty($col['nullable']);
        $default = isset($col['default']) ? (string)$col['default'] : '';
        $autoInc = !empty($col['auto_increment']);
        $isPk = !empty($col['pk']);
        $enumValues = isset($col['enum_values']) ? $col['enum_values'] : '';

        $allowedTypes = array('int','bigint','smallint','tinyint','mediumint',
            'varchar','char','text','mediumtext','longtext',
            'date','datetime','timestamp','decimal','float','double','enum');

        if (!in_array($type, $allowedTypes)) {
            return array('ok' => false, 'erro' => "Coluna '$name': tipo '$type' não suportado");
        }

        $typeDdl = '';
        if (in_array($type, array('int','bigint','smallint','tinyint','mediumint'))) {
            $max = array('tinyint'=>4,'smallint'=>6,'mediumint'=>9,'int'=>11,'bigint'=>20);
            if ($size === '') { $size = (string)$max[$type]; }
            if (!ctype_digit($size) || (int)$size < 1 || (int)$size > $max[$type]) {
                return array('ok' => false, 'erro' => "Coluna '$name': tamanho inválido para $type");
            }
            $typeDdl = strtoupper($type) . '(' . $size . ')';
        } elseif ($type === 'varchar') {
            if ($size === '') { $size = '255'; }
            if (!ctype_digit($size) || (int)$size < 1 || (int)$size > 1000) {
                return array('ok' => false, 'erro' => "Coluna '$name': VARCHAR tamanho 1-1000");
            }
            $typeDdl = 'VARCHAR(' . $size . ')';
        } elseif ($type === 'char') {
            if ($size === '') { $size = '1'; }
            if (!ctype_digit($size) || (int)$size < 1 || (int)$size > 255) {
                return array('ok' => false, 'erro' => "Coluna '$name': CHAR tamanho 1-255");
            }
            $typeDdl = 'CHAR(' . $size . ')';
        } elseif ($type === 'decimal') {
            if ($size === '') { $size = '15'; }
            if ($size2 === '') { $size2 = '2'; }
            if (!ctype_digit($size) || !ctype_digit($size2)) {
                return array('ok' => false, 'erro' => "Coluna '$name': DECIMAL precisa de precisão e escala numéricas");
            }
            $p = (int)$size; $s = (int)$size2;
            if ($p < 1 || $p > 65) {
                return array('ok' => false, 'erro' => "Coluna '$name': precisão DECIMAL 1-65");
            }
            if ($s < 0 || $s > 30 || $s > $p) {
                return array('ok' => false, 'erro' => "Coluna '$name': escala DECIMAL inválida");
            }
            $typeDdl = 'DECIMAL(' . $p . ',' . $s . ')';
        } elseif ($type === 'enum') {
            if (is_array($enumValues)) { $enumValues = implode(',', $enumValues); }
            $enumValues = trim((string)$enumValues);
            if ($enumValues === '') {
                return array('ok' => false, 'erro' => "Coluna '$name': ENUM precisa de valores");
            }
            $parts = array_map('trim', explode(',', $enumValues));
            $parts = array_filter($parts, function($v) { return $v !== ''; });
            if (empty($parts)) {
                return array('ok' => false, 'erro' => "Coluna '$name': ENUM sem valores válidos");
            }
            $escaped = array();
            foreach ($parts as $p) {
                $escaped[] = "'" . str_replace("'", "''", $p) . "'";
            }
            $typeDdl = 'ENUM(' . implode(',', $escaped) . ')';
        } else {
            $typeDdl = strtoupper($type);
        }

        if ($autoInc) {
            if (!in_array($type, array('int','bigint','smallint','tinyint','mediumint'))) {
                return array('ok' => false, 'erro' => "Coluna '$name': AUTO_INCREMENT só em tipos inteiros");
            }
            if (!$isPk) {
                return array('ok' => false, 'erro' => "Coluna '$name': AUTO_INCREMENT precisa ser PRIMARY KEY");
            }
            $nullable = false;
        }
        if ($isPk) { $nullable = false; }

        $parts = array("`$name` $typeDdl");
        $parts[] = $nullable ? 'NULL' : 'NOT NULL';

        if ($default !== '' && $default !== null) {
            $upper = strtoupper($default);
            if ($upper === 'CURRENT_TIMESTAMP' || $upper === 'NOW()') {
                if (!in_array($type, array('timestamp','datetime'))) {
                    return array('ok' => false, 'erro' => "Coluna '$name': CURRENT_TIMESTAMP só em TIMESTAMP/DATETIME");
                }
                $parts[] = 'DEFAULT CURRENT_TIMESTAMP';
            } elseif ($upper === 'NULL') {
                if (!$nullable) {
                    return array('ok' => false, 'erro' => "Coluna '$name': DEFAULT NULL em coluna NOT NULL");
                }
                $parts[] = 'DEFAULT NULL';
            } else {
                if (in_array($type, array('int','bigint','smallint','tinyint','mediumint','decimal','float','double'))) {
                    if (!is_numeric($default)) {
                        return array('ok' => false, 'erro' => "Coluna '$name': default numérico inválido ('$default')");
                    }
                    $parts[] = 'DEFAULT ' . $default;
                } elseif (in_array($type, array('date','datetime','timestamp'))) {
                    $ts = strtotime($default);
                    if ($ts === false) {
                        return array('ok' => false, 'erro' => "Coluna '$name': data inválida ('$default')");
                    }
                    $parts[] = 'DEFAULT ' . $this->pdo->quote(date('Y-m-d H:i:s', $ts));
                } else {
                    $parts[] = 'DEFAULT ' . $this->pdo->quote($default);
                }
            }
        }

        if ($autoInc) { $parts[] = 'AUTO_INCREMENT'; }

        return array('ok' => true, 'ddl' => implode(' ', $parts));
    }
}