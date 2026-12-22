<?php
// app/Services/SqlParser.php
// Quebra um arquivo .sql em statements individuais.
// Ignora strings, comentários (--, #, /* */) e comentários condicionais MySQL (/*!...*/).

class SqlParser {
    private $sql;
    private $len;

    public function __construct($sql) {
        // Remove BOM UTF-8 se existir
        if (substr($sql, 0, 3) === "\xEF\xBB\xBF") {
            $sql = substr($sql, 3);
        }
        $this->sql = $sql;
        $this->len = strlen($sql);
    }

    public function parse() {
        $statements = array();
        $current = '';
        $inString = null;       // null, "'", '"', '`'
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $this->len; $i++) {
            $ch = $this->sql[$i];
            $next = ($i + 1 < $this->len) ? $this->sql[$i + 1] : '';

            // Detecta início de comentários (só fora de string)
            if ($inString === null && !$inBlockComment && !$inLineComment) {
                if ($ch === '-' && $next === '-' && ($i + 2 >= $this->len || $this->sql[$i + 2] === ' ' || $this->sql[$i + 2] === "\t" || $this->sql[$i + 2] === "\n")) {
                    $inLineComment = true;
                    continue;
                }
                if ($ch === '#') {
                    $inLineComment = true;
                    continue;
                }
                if ($ch === '/' && $next === '*') {
                    // /*!...*/ → comentário condicional MySQL: pula inteiro
                    if ($i + 2 < $this->len && $this->sql[$i + 2] === '!') {
                        $end = strpos($this->sql, '*/', $i);
                        if ($end !== false) {
                            $i = $end + 1;
                            continue;
                        }
                    }
                    $inBlockComment = true;
                    continue;
                }
            }

            if ($inLineComment && $ch === "\n") {
                $inLineComment = false;
                continue;
            }

            if ($inBlockComment && $ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
                continue;
            }

            if ($inLineComment || $inBlockComment) {
                continue;
            }

            // Strings
            if ($inString === null) {
                if ($ch === "'" || $ch === '"' || $ch === '`') {
                    $inString = $ch;
                    $current .= $ch;
                    continue;
                }
            } else {
                if ($ch === '\\' && $inString !== '`') {
                    $current .= $ch . $next;
                    $i++;
                    continue;
                }
                if ($ch === $inString) {
                    if ($next === $inString && $inString !== '`') {
                        $current .= $ch . $next;
                        $i++;
                        continue;
                    }
                    $inString = null;
                    $current .= $ch;
                    continue;
                }
                $current .= $ch;
                continue;
            }

            if ($ch === ';') {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $current = '';
            } else {
                $current .= $ch;
            }
        }

        $trimmed = trim($current);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }
}