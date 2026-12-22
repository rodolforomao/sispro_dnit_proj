<?php
// app/Services/SqlValidator.php
// Valida cada statement contra whitelist. Retorna ['ok'=>bool, 'erro'=>null|string, 'tipo'=>string, 'tabela'=>null|string, 'risco'=>string]

class SqlValidator {
    private $context = array();

    public function __construct() {}

    public function setContext($context) {
        $this->context = $context;
    }

    public function validate($stmt) {
        $clean = $this->stripLeadingComments($stmt);
        $clean = trim($clean);
        if ($clean === '') {
            return array('ok' => false, 'erro' => 'Statement vazio', 'tipo' => 'EMPTY', 'tabela' => null, 'risco' => 'baixo');
        }
        $upper = strtoupper($clean);
        $tipo = $this->identifyCommand($upper);

        // Comandos sempre bloqueados
        $blocked = array(
            'DROP DATABASE', 'CREATE PROCEDURE', 'CREATE FUNCTION', 'CREATE TRIGGER',
            'CREATE VIEW', 'CREATE EVENT', 'CREATE USER', 'DROP PROCEDURE', 'DROP FUNCTION',
            'DROP TRIGGER', 'DROP VIEW', 'DROP EVENT', 'DROP USER', 'TRUNCATE', 'GRANT',
            'REVOKE', 'SET PASSWORD', 'FLUSH', 'DELIMITER'
        );
        foreach ($blocked as $b) {
            if ($tipo === $b || stripos($clean, $b) === 0) {
                return array('ok' => false, 'erro' => "Comando bloqueado: $b", 'tipo' => $tipo, 'tabela' => null, 'risco' => 'alto');
            }
        }

        $tabela = $this->extractTable($clean, $tipo);

        // Regras especiais por tipo
        if ($tipo === 'DROP TABLE') {
            if (stripos($clean, 'DROP TABLE IF EXISTS') !== 0) {
                return array('ok' => false, 'erro' => 'DROP TABLE sem IF EXISTS é bloqueado. Use DROP TABLE IF EXISTS (e recreate a tabela no mesmo arquivo).', 'tipo' => $tipo, 'tabela' => $tabela, 'risco' => 'alto');
            }
            $criadas = isset($this->context['tables_to_be_created']) ? $this->context['tables_to_be_created'] : array();
            if ($tabela === null || !in_array(strtolower($tabela), $criadas)) {
                return array('ok' => false, 'erro' => "DROP TABLE IF EXISTS $tabela sem CREATE TABLE correspondente no mesmo arquivo.", 'tipo' => $tipo, 'tabela' => $tabela, 'risco' => 'alto');
            }
        }

        if ($tipo === 'UPDATE' || $tipo === 'DELETE') {
            if (stripos($clean, ' WHERE ') === false) {
                return array('ok' => false, 'erro' => "$tipo sem WHERE é bloqueado (evita apagar/alterar tabela inteira).", 'tipo' => $tipo, 'tabela' => $tabela, 'risco' => 'alto');
            }
        }

        if ($tipo === 'ALTER TABLE') {
            if (preg_match('/\bDROP\s+(COLUMN|CONSTRAINT|INDEX|KEY|PRIMARY\s+KEY)\b/i', $clean)) {
                return array('ok' => false, 'erro' => 'ALTER TABLE DROP COLUMN/CONSTRAINT/INDEX é bloqueado.', 'tipo' => $tipo, 'tabela' => $tabela, 'risco' => 'alto');
            }
        }

        // Whitelist
        $whitelist = array(
            'CREATE TABLE', 'CREATE INDEX', 'CREATE UNIQUE INDEX', 'ALTER TABLE',
            'INSERT', 'REPLACE', 'UPDATE', 'DELETE', 'DROP TABLE',
            'SET', 'LOCK TABLES', 'UNLOCK TABLES',
            'START TRANSACTION', 'BEGIN', 'COMMIT', 'ROLLBACK'
        );
        $isWhitelisted = false;
        foreach ($whitelist as $w) {
            if ($tipo === $w) { $isWhitelisted = true; break; }
        }
        if (!$isWhitelisted) {
            return array('ok' => false, 'erro' => "Comando não reconhecido/permitido: $tipo", 'tipo' => $tipo, 'tabela' => $tabela, 'risco' => 'alto');
        }

        $risco = 'baixo';
        if (in_array($tipo, array('UPDATE', 'DELETE', 'DROP TABLE', 'ALTER TABLE'))) {
            $risco = 'medio';
        }
        return array('ok' => true, 'erro' => null, 'tipo' => $tipo, 'tabela' => $tabela, 'risco' => $risco);
    }

    private function stripLeadingComments($sql) {
        $sql = trim($sql);
        while (true) {
            if (strpos($sql, '--') === 0) {
                $nl = strpos($sql, "\n");
                $sql = ($nl !== false) ? trim(substr($sql, $nl + 1)) : '';
            } elseif (strpos($sql, '#') === 0) {
                $nl = strpos($sql, "\n");
                $sql = ($nl !== false) ? trim(substr($sql, $nl + 1)) : '';
            } elseif (strpos($sql, '/*') === 0) {
                $end = strpos($sql, '*/', 2);
                $sql = ($end !== false) ? trim(substr($sql, $end + 2)) : '';
            } else {
                break;
            }
        }
        return $sql;
    }

    private function identifyCommand($upper) {
        $multi = array(
            'CREATE TABLE', 'CREATE INDEX', 'CREATE UNIQUE INDEX', 'CREATE PROCEDURE',
            'CREATE FUNCTION', 'CREATE TRIGGER', 'CREATE VIEW', 'CREATE EVENT', 'CREATE USER',
            'ALTER TABLE', 'DROP TABLE', 'DROP DATABASE', 'DROP PROCEDURE', 'DROP FUNCTION',
            'DROP TRIGGER', 'DROP VIEW', 'DROP EVENT', 'DROP USER',
            'START TRANSACTION', 'SET PASSWORD', 'LOCK TABLES', 'UNLOCK TABLES'
        );
        foreach ($multi as $m) {
            if (strpos($upper, $m . ' ') === 0 || $upper === $m) return $m;
        }
        $single = array('INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'TRUNCATE', 'SET', 'COMMIT', 'BEGIN', 'ROLLBACK', 'GRANT', 'REVOKE', 'FLUSH', 'DELIMITER');
        foreach ($single as $s) {
            if (strpos($upper, $s . ' ') === 0 || $upper === $s) return $s;
        }
        return 'UNKNOWN';
    }

    private function extractTable($sql, $tipo) {
        $patterns = array(
            'CREATE TABLE' => '/CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`?([a-zA-Z0-9_]+)`?/i',
            'ALTER TABLE'  => '/ALTER\s+TABLE\s+`?([a-zA-Z0-9_]+)`?/i',
            'DROP TABLE'   => '/DROP\s+TABLE(?:\s+IF\s+EXISTS)?\s+`?([a-zA-Z0-9_]+)`?/i',
            'INSERT'       => '/INSERT\s+INTO\s+`?([a-zA-Z0-9_]+)`?/i',
            'REPLACE'      => '/REPLACE\s+INTO\s+`?([a-zA-Z0-9_]+)`?/i',
            'UPDATE'       => '/UPDATE\s+`?([a-zA-Z0-9_]+)`?/i',
            'DELETE'       => '/DELETE\s+FROM\s+`?([a-zA-Z0-9_]+)`?/i',
            'CREATE INDEX' => '/CREATE\s+(?:UNIQUE\s+)?INDEX\s+`?[a-zA-Z0-9_]+`?\s+ON\s+`?([a-zA-Z0-9_]+)`?/i',
        );
        if (isset($patterns[$tipo])) {
            if (preg_match($patterns[$tipo], $sql, $m)) return $m[1];
        }
        return null;
    }
}