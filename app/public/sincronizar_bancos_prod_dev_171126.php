<?php
// ============================================================
// sincronizar_bancos_prod_dev_171126.php — RODAR SOMENTE NO XAMPP (DEV)
// 1) Buscar prévia da produção (somente leitura)
// 2) Escolher quais tabelas SUBSTITUIR no DEV (opcional)
// 3) Comparar DEV x PRODUÇÃO
// 4) Dar carga na produção (simular → aplicar)
// ============================================================
require_once __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) session_start();

$ip = $_SERVER['REMOTE_ADDR'] ?? '';

$ipsPermitidos = [
    '127.0.0.1',
    '::1',
    '10.100.132.148',
];

if (!in_array($ip, $ipsPermitidos, true)) {
    http_response_code(403);
    exit('Acesso não permitido.');
}

// Configuração local (NÃO vai para o git): app/public/sync_local.php
if (!defined('SYNC_URL') && is_file(__DIR__ . '/sync_local.php')) require_once __DIR__ . '/sync_local.php';
if (!defined('SYNC_URL') || !defined('SYNC_TOKEN')) {
    exit('Crie app/public/sync_local.php com SYNC_URL e SYNC_TOKEN (veja as instruções).');
}
$WRITE_URL   = defined('SYNC_WRITE_URL') ? SYNC_WRITE_URL : dirname(SYNC_URL) . '/api_importar_banco_prod_171126.php';
$WRITE_TOKEN = defined('SYNC_WRITE_TOKEN') ? SYNC_WRITE_TOKEN : SYNC_TOKEN;   // mesmo token da leitura

$BACKUP_DIR   = __DIR__ . '/backups';
$PREVIEW_FILE = $BACKUP_DIR . '/sync_banco_preview.json';
$DELTA_FILE   = $BACKUP_DIR . '/sync_delta.json';
if (!is_dir($BACKUP_DIR)) @mkdir($BACKUP_DIR, 0755, true);

// Tabelas que podem receber carga na produção (o endpoint tem a mesma lista).
// chave: identifica a linha | ignorar: não conta como diferença
// excluir_envio: nunca vai | upsert: permite atualizar linhas diferentes
$CFG = [
    'usuarios' => [
        'chave' => ['email'],
        'ignorar' => ['id', 'created_at', 'updated_at', 'last_activity', 'reset_token', 'reset_expires'],
        'excluir_envio' => ['id', 'reset_token', 'reset_expires'],
        'upsert' => false,
    ],
    'contratos_rdci' => [
        'chave' => ['instrumento', 'subtrecho'],
        'ignorar' => ['id', 'created_at', 'updated_at'],
        'excluir_envio' => ['id'],
        'upsert' => true,
    ],
    // 3ª tabela: acrescente aqui E em api_importar_banco_prod_171126.php
];
$LOTE = 200;

// ============================================================
// FUNÇÕES
// ============================================================
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function fetchApi($url, $token)
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['X-Sync-Token: ' . $token, 'Accept: application/json'],
        CURLOPT_ENCODING       => '',            // aceita gzip e descomprime sozinho
        CURLOPT_TIMEOUT        => 600,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($resp === false) throw new Exception("Curl: $err");
    if ($code !== 200) throw new Exception("HTTP $code — " . substr((string)$resp, 0, 300));
    return $resp;
}

function postJson($url, $token, array $payload)
{
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($body === false) throw new Exception('Falha ao montar JSON (texto com encoding inválido).');
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Sync-Token: ' . $token],
        CURLOPT_TIMEOUT        => 180,
        CURLOPT_FOLLOWLOCATION => false,         // redirect viraria GET e perderia o corpo
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($resp === false) throw new Exception("Curl: $err");
    $j = json_decode($resp, true);
    if (!is_array($j)) throw new Exception("HTTP $code — resposta inválida: " . substr((string)$resp, 0, 300));
    if ($code !== 200 || empty($j['ok'])) {
        throw new Exception("HTTP $code — " . (isset($j['erro']) ? $j['erro'] : substr((string)$resp, 0, 300)));
    }
    return $j;
}

function backupTabelas(PDO $pdo, $dir, array $tabelas)
{
    $prefix = $dir . '/backup_banco_' . date('Y-m-d_His');
    @mkdir($prefix, 0755, true);
    $salvos = [];
    foreach ($tabelas as $t) {
        try {
            $rows = $pdo->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
            file_put_contents("$prefix/$t.json", json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $salvos[] = ['tabela' => $t, 'linhas' => count($rows)];
        } catch (Exception $e) {
            $salvos[] = ['tabela' => $t, 'erro' => $e->getMessage()];
        }
    }
    return [$prefix, $salvos];
}

function tabelaExiste(PDO $pdo, $t)
{
    $st = $pdo->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1");
    $st->execute([$t]);
    return (bool)$st->fetchColumn();
}

function importarTabela(PDO $pdo, $t, array $info, $recriarSchema)
{
    if ($recriarSchema) {
        if (empty($info['create_sql'])) throw new Exception("Tabela '$t' sem create_sql");
        $pdo->exec($info['create_sql']);
    }
    $linhas  = isset($info['linhas']) ? $info['linhas'] : [];
    if (empty($linhas)) return 0;
    $colunas = array_column(isset($info['colunas']) ? $info['colunas'] : [], 'nome');
    if (empty($colunas)) throw new Exception("Tabela '$t' sem metadados de colunas");

    $stmt = $pdo->prepare('INSERT INTO `' . $t . '` (`' . implode('`,`', $colunas) . '`) VALUES ('
        . implode(',', array_fill(0, count($colunas), '?')) . ')');
    $n = 0;
    foreach ($linhas as $row) {
        $vals = [];
        foreach ($colunas as $c) $vals[] = array_key_exists($c, $row) ? $row[$c] : null;
        $stmt->execute($vals);
        $n++;
    }
    if (!empty($info['auto_increment']) && (int)$info['auto_increment'] > 0) {
        $pdo->exec("ALTER TABLE `$t` AUTO_INCREMENT = " . (int)$info['auto_increment']);
    }
    return $n;
}

function checksumBate(PDO $pdo, $t, $esperado)
{
    try {
        $rows = $pdo->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
        return hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE)) === $esperado;
    } catch (Exception $e) { return null; }
}

// --- comparação -------------------------------------------------
// Imita utf8_general_ci: sem acento, sem caixa, sem espaço no fim.
function normChave($v)
{
    $v = mb_strtolower(rtrim((string)$v, " "), 'UTF-8');
    return strtr($v, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
        'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o',
        'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n']);
}
function chaveDe(array $row, array $cols)
{
    $p = [];
    foreach ($cols as $c) $p[] = normChave(isset($row[$c]) ? $row[$c] : '');
    return implode("\x1f", $p);
}
function chaveVazia(array $row, array $cols)
{
    foreach ($cols as $c) { if (!isset($row[$c]) || trim((string)$row[$c]) === '') return true; }
    return false;
}
function normVal($v)
{
    if ($v === null) return null;
    $s = (string)$v;
    if (is_numeric($s) && strpos($s, '.') !== false) $s = rtrim(rtrim($s, '0'), '.');
    return $s;
}
function chavePk(PDO $pdo, $t)
{
    $rows = $pdo->query("SHOW KEYS FROM `$t` WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
    usort($rows, function ($a, $b) { return (int)$a['Seq_in_index'] - (int)$b['Seq_in_index']; });
    return array_column($rows, 'Column_name');
}

function compararTabela(PDO $pdo, $t, array $info, array $cfg)
{
    $colsProd = array_column(isset($info['colunas']) ? $info['colunas'] : [], 'nome');
    $colsDev  = $pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN);
    $comuns   = array_values(array_intersect($colsDev, $colsProd));
    foreach ($comuns as $c) { if (!preg_match('/^\w+$/', $c)) throw new Exception("Nome de coluna inválido: $c"); }

    $chave = isset($cfg['chave']) ? $cfg['chave'] : chavePk($pdo, $t);
    if (!$chave) throw new Exception('Tabela sem chave (nem PRIMARY KEY).');
    foreach ($chave as $c) {
        if (!in_array($c, $comuns, true)) throw new Exception("Coluna de chave '$c' não existe nos dois bancos.");
    }
    $ignorar = isset($cfg['ignorar']) ? $cfg['ignorar'] : [];
    $cmp = array_values(array_diff($comuns, $ignorar));

    $prodIdx = [];
    $prodDup = 0;
    foreach (isset($info['linhas']) ? $info['linhas'] : [] as $r) {
        $k = chaveDe($r, $chave);
        if (isset($prodIdx[$k])) $prodDup++;
        $prodIdx[$k] = $r;
    }

    $devRows = $pdo->query('SELECT `' . implode('`,`', $comuns) . "` FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
    $novos = []; $difs = []; $iguais = 0; $semChave = 0; $devDup = 0; $vistos = [];

    foreach ($devRows as $r) {
        if (chaveVazia($r, $chave)) { $semChave++; continue; }
        $k = chaveDe($r, $chave);
        if (isset($vistos[$k])) { $devDup++; continue; }
        $vistos[$k] = true;

        $rotulo = implode(' | ', array_map(function ($c) use ($r) { return (string)$r[$c]; }, $chave));
        if (!isset($prodIdx[$k])) { $novos[] = $r; unset($prodIdx[$k]); continue; }

        $p = $prodIdx[$k];
        $cols = [];
        foreach ($cmp as $c) {
            if (normVal(isset($r[$c]) ? $r[$c] : null) !== normVal(isset($p[$c]) ? $p[$c] : null)) $cols[] = $c;
        }
        if ($cols) {
            $pv = [];
            foreach ($cols as $c) $pv[$c] = isset($p[$c]) ? $p[$c] : null;
            $difs[] = ['rotulo' => $rotulo, 'dev' => $r, 'cols' => $cols, 'prod' => $pv];
        } else {
            $iguais++;
        }
        unset($prodIdx[$k]);
    }

    return [
        'chave' => $chave, 'comuns' => $comuns,
        'novos' => $novos, 'diferentes' => $difs, 'iguais' => $iguais,
        'so_prod' => count($prodIdx), 'sem_chave_dev' => $semChave,
        'dup_dev' => $devDup, 'dup_prod' => $prodDup,
        'cols_so_dev' => array_values(array_diff($colsDev, $colsProd)),
        'cols_so_prod' => array_values(array_diff($colsProd, $colsDev)),
    ];
}

function temQuatroBytes($v)
{
    return $v !== null && preg_match('/[\x{10000}-\x{10FFFF}]/u', (string)$v) === 1;
}

// ============================================================
// AÇÕES
// ============================================================
$acao = isset($_POST['action']) ? $_POST['action'] : '';
$msgs = [];                 // [tipo, texto]
$resImport = null; $resEnvio = null;

$dados = null;
if (is_file($PREVIEW_FILE)) {
    $d = json_decode(file_get_contents($PREVIEW_FILE), true);
    if (is_array($d) && !empty($d['success'])) $dados = $d;
}
$delta = null;
if (is_file($DELTA_FILE)) {
    $d = json_decode(file_get_contents($DELTA_FILE), true);
    if (is_array($d) && isset($d['tabelas'])) $delta = $d;
}

try {
    // ---------- 1) PREVIEW ----------
    if ($acao === 'preview') {
        $json = fetchApi(SYNC_URL, SYNC_TOKEN);
        $d = json_decode($json, true);
        if (!is_array($d) || empty($d['success'])) throw new Exception('Resposta inválida: ' . substr($json, 0, 400));
        file_put_contents($PREVIEW_FILE, json_encode($d, JSON_UNESCAPED_UNICODE));
        $dados = $d;
        @unlink($DELTA_FILE); $delta = null;           // delta antigo não vale mais
        $msgs[] = ['success', sprintf('Prévia carregada: %d tabelas, %.2f MB. Nada foi alterado no DEV nem na produção.',
            count($d['tabelas']), strlen($json) / 1048576)];
    }

    // ---------- 2) SUBSTITUIR NO DEV (só as marcadas) ----------
    if ($acao === 'import_dev') {
        if (!$dados) throw new Exception('Faça a busca da prévia primeiro.');
        $sel = isset($_POST['substituir']) && is_array($_POST['substituir']) ? $_POST['substituir'] : [];
        $sel = array_values(array_filter($sel, function ($t) use ($dados) { return isset($dados['tabelas'][$t]); }));
        if (!$sel) throw new Exception('Nenhuma tabela marcada.');
        $modo = (isset($_POST['modo']) && $_POST['modo'] === 'truncate') ? 'truncate' : 'drop_create';

        $backupDir = null; $backupInfo = [];
        if (!empty($_POST['fazer_backup'])) {
            $existentes = array_values(array_filter($sel, function ($t) use ($pdo) { return tabelaExiste($pdo, $t); }));
            list($backupDir, $backupInfo) = backupTabelas($pdo, $BACKUP_DIR, $existentes);
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $stats = [];
        foreach ($sel as $t) {
            try {
                $info = $dados['tabelas'][$t];
                if ($modo === 'truncate') {
                    if (!tabelaExiste($pdo, $t)) throw new Exception("Não existe no DEV (use DROP + CREATE).");
                    $pdo->exec("TRUNCATE TABLE `$t`");
                    $n = importarTabela($pdo, $t, $info, false);
                } else {
                    $pdo->exec("DROP TABLE IF EXISTS `$t`");
                    $n = importarTabela($pdo, $t, $info, true);
                }
                $stats[$t] = ['ok' => true, 'linhas' => $n,
                              'chk' => checksumBate($pdo, $t, (string)(isset($info['checksum']) ? $info['checksum'] : ''))];
            } catch (Exception $e) {
                $stats[$t] = ['ok' => false, 'erro' => $e->getMessage()];
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        $resImport = ['modo' => $modo, 'backup' => $backupDir ? basename($backupDir) : null, 'stats' => $stats];
        @unlink($DELTA_FILE); $delta = null;
        $msgs[] = ['info', 'Substituição concluída. Refaça a comparação (etapa 3).'];
    }

    // ---------- 3) COMPARAR ----------
    if ($acao === 'comparar') {
        if (!$dados) throw new Exception('Faça a busca da prévia primeiro.');
        $sel = isset($_POST['comparar']) && is_array($_POST['comparar']) ? $_POST['comparar'] : [];
        $sel = array_values(array_filter($sel, function ($t) use ($dados, $pdo) {
            return isset($dados['tabelas'][$t]) && tabelaExiste($pdo, $t);
        }));
        if (!$sel) throw new Exception('Nenhuma tabela válida marcada para comparar.');
        $out = ['gerado_em' => date('Y-m-d H:i:s'), 'prev_gerada_em' => isset($dados['gerado_em']) ? $dados['gerado_em'] : '', 'tabelas' => []];
        foreach ($sel as $t) {
            try {
                $cfg = isset($CFG[$t]) ? $CFG[$t] : [];
                $out['tabelas'][$t] = compararTabela($pdo, $t, $dados['tabelas'][$t], $cfg);
            } catch (Exception $e) {
                $out['tabelas'][$t] = ['erro' => $e->getMessage()];
            }
        }
        file_put_contents($DELTA_FILE, json_encode($out, JSON_UNESCAPED_UNICODE));
        $delta = $out;
        $msgs[] = ['success', 'Comparação concluída (nada foi gravado em lugar nenhum).'];
    }

    // ---------- 4) CARGA NA PRODUÇÃO ----------
    if ($acao === 'enviar_prod') {
        if (!$delta) throw new Exception('Faça a comparação primeiro.');
        if ($WRITE_TOKEN === '') throw new Exception('Token de escrita ausente (sync_local.php).');
        $sel = isset($_POST['enviar']) && is_array($_POST['enviar']) ? $_POST['enviar'] : [];
        $sel = array_values(array_filter($sel, function ($t) use ($delta, $CFG) {
            return isset($CFG[$t]) && isset($delta['tabelas'][$t]) && !isset($delta['tabelas'][$t]['erro']);
        }));
        if (!$sel) throw new Exception('Nenhuma tabela marcada para enviar.');
        sort($sel);
        $upd = isset($_POST['upd']) && is_array($_POST['upd']) ? $_POST['upd'] : [];
        $updSel = [];
        foreach ($sel as $t) { $updSel[$t] = (!empty($upd[$t]) && !empty($CFG[$t]['upsert'])) ? 1 : 0; }
        $assin = md5(json_encode([$sel, $updSel, $delta['gerado_em']]));
        $aplicar = (isset($_POST['modo_envio']) && $_POST['modo_envio'] === 'aplicar');

        if ($aplicar) {
            if (empty($delta['simulado']) || $delta['simulado'] !== $assin) {
                throw new Exception('Rode a SIMULAÇÃO com exatamente esta seleção antes de aplicar.');
            }
            if (empty($_POST['backup_ok'])) throw new Exception('Confirme que há backup das tabelas em produção.');
        }

        $resEnvio = ['aplicar' => $aplicar, 'tabelas' => []];
        $todosOk = true;
        foreach ($sel as $t) {
            $r = $delta['tabelas'][$t];
            $cols = array_values(array_diff($r['comuns'], $CFG[$t]['excluir_envio']));
            $linhas = [];
            foreach ($r['novos'] as $row) {
                $l = []; foreach ($cols as $c) $l[] = isset($row[$c]) ? $row[$c] : null;
                $linhas[] = $l;
            }
            if ($updSel[$t]) {
                foreach ($r['diferentes'] as $dif) {
                    $l = []; foreach ($cols as $c) $l[] = isset($dif['dev'][$c]) ? $dif['dev'][$c] : null;
                    $linhas[] = $l;
                }
            }
            $tot = ['inseridos' => 0, 'atualizados' => 0, 'ignorados' => 0, 'enviadas' => count($linhas), 'erro' => null];
            foreach ($linhas as $i => $l) {
                foreach ($l as $j => $v) {
                    if (temQuatroBytes($v)) { $tot['erro'] = "Caractere de 4 bytes (emoji) em {$cols[$j]}, linha " . ($i + 1) . ' — não cabe em utf8.'; break 2; }
                }
            }
            if ($tot['erro'] === null && $linhas) {
                try {
                    foreach (array_chunk($linhas, $LOTE) as $lote) {
                        $j = postJson($WRITE_URL, $WRITE_TOKEN, [
                            'tabela' => $t, 'modo' => $updSel[$t] ? 'upsert' : 'inserir',
                            'dry_run' => !$aplicar, 'colunas' => $cols, 'linhas' => $lote,
                        ]);
                        $tot['inseridos']   += (int)$j['inseridos'];
                        $tot['atualizados'] += (int)$j['atualizados'];
                        $tot['ignorados']   += (int)$j['ignorados'];
                    }
                } catch (Exception $e) { $tot['erro'] = $e->getMessage(); }
            }
            if ($tot['erro'] !== null) $todosOk = false;
            $resEnvio['tabelas'][$t] = $tot;
        }
        if (!$aplicar && $todosOk) {
            $delta['simulado'] = $assin;
            file_put_contents($DELTA_FILE, json_encode($delta, JSON_UNESCAPED_UNICODE));
            $msgs[] = ['success', 'Simulação OK (nada foi gravado em produção). Agora é possível aplicar.'];
        } elseif ($aplicar && $todosOk) {
            unset($delta['simulado']);
            file_put_contents($DELTA_FILE, json_encode($delta, JSON_UNESCAPED_UNICODE));
            $msgs[] = ['success', 'Carga aplicada na produção. Rode a etapa 1 e 3 de novo para conferir.'];
        } else {
            $msgs[] = ['danger', 'Houve erro em pelo menos uma tabela. Veja abaixo (a simulação não foi liberada).'];
        }
    }

    if ($acao === 'limpar') {
        @unlink($PREVIEW_FILE); @unlink($DELTA_FILE); $dados = null; $delta = null;
        $msgs[] = ['info', 'Prévia e comparação removidas.'];
    }
} catch (Exception $e) {
    try { $pdo->exec('SET FOREIGN_KEY_CHECKS = 1'); } catch (Exception $e2) {}
    $msgs[] = ['danger', $e->getMessage()];
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<title>Sincronizar Banco — DEV</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
  body { background:#f8f9fc; padding:30px 15px; }
  .container { max-width:1150px; }
  .card { border:none; border-radius:14px; box-shadow:0 6px 24px rgba(0,0,0,.07); padding:24px; margin-bottom:20px; }
  .passo { font-weight:700; color:#0d3b66; }
  details summary { cursor:pointer; }
  .tbl-scroll { max-height:340px; overflow:auto; }
</style>
</head>
<body>
<div class="container">
<h4 class="mb-3">Sincronizar banco — DEV ↔ Produção</h4>
<?php foreach ($msgs as $m): ?><div class="alert alert-<?= h($m[0]) ?>"><?= h($m[1]) ?></div><?php endforeach; ?>

<!-- ETAPA 1 -->
<div class="card">
  <div class="passo mb-2">1. Buscar prévia da produção <span class="badge bg-success">somente leitura</span></div>
  <form method="post" class="d-flex gap-2 align-items-center">
    <input type="hidden" name="action" value="preview">
    <button class="btn btn-primary">Buscar prévia</button>
    <?php if ($dados): ?>
      <span class="small text-muted">Prévia de <?= h(isset($dados['gerado_em']) ? $dados['gerado_em'] : '?') ?>
        (banco <?= h(isset($dados['banco']) ? $dados['banco'] : '?') ?>, MySQL <?= h(isset($dados['mysql_version']) ? $dados['mysql_version'] : '?') ?>)</span>
      <button name="action" value="limpar" class="btn btn-sm btn-outline-secondary ms-auto">Descartar</button>
    <?php endif; ?>
  </form>
</div>

<?php if ($dados): ?>
<!-- ETAPA 2 -->
<div class="card">
  <div class="passo mb-1">2. Substituir tabelas do DEV pelas da produção <span class="badge bg-secondary">opcional</span></div>
  <div class="alert alert-warning small">Tudo vem <b>desmarcado</b>. Marcar uma tabela <b>apaga a versão do DEV</b> e coloca a da produção.
    Não marque as que têm dados novos seus (ex.: <code>contratos_rdci</code>, <code>usuarios</code>).</div>
  <form method="post" onsubmit="return confirm('Vai SUBSTITUIR no DEV as tabelas marcadas pelas de produção. Continuar?')">
    <input type="hidden" name="action" value="import_dev">
    <div class="tbl-scroll mb-3">
    <table class="table table-sm table-hover align-middle">
      <thead><tr><th></th><th>Tabela</th><th class="text-end">Linhas PROD</th><th class="text-end">Linhas DEV</th><th>Situação</th></tr></thead>
      <tbody>
      <?php foreach ($dados['tabelas'] as $t => $info):
          $existe = tabelaExiste($pdo, $t);
          $nDev = '—';
          if ($existe) { try { $nDev = (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(); } catch (Exception $e) { $nDev = '?'; } }
          $nProd = (int)(isset($info['total']) ? $info['total'] : 0);
      ?>
        <tr>
          <td><input type="checkbox" class="form-check-input" name="substituir[]" value="<?= h($t) ?>"></td>
          <td><code><?= h($t) ?></code></td>
          <td class="text-end"><?= $nProd ?></td>
          <td class="text-end"><?= h($nDev) ?></td>
          <td class="small">
            <?php if (!$existe): ?><span class="text-muted">não existe no DEV</span>
            <?php elseif (is_int($nDev) && $nDev > $nProd): ?><span class="text-warning">DEV tem mais linhas</span>
            <?php elseif ($nDev === $nProd): ?><span class="text-muted">mesma contagem</span>
            <?php else: ?><span class="text-muted">PROD tem mais linhas</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <div class="row g-3 align-items-center">
      <div class="col-auto"><select name="modo" class="form-select form-select-sm">
        <option value="drop_create">DROP + CREATE + INSERT (espelho do schema)</option>
        <option value="truncate">TRUNCATE + INSERT (mantém schema do DEV)</option></select></div>
      <div class="col-auto form-check"><input class="form-check-input" type="checkbox" name="fazer_backup" value="1" id="bk" checked>
        <label class="form-check-label" for="bk">Backup em <code>backups/</code> antes</label></div>
      <div class="col-auto"><button class="btn btn-danger btn-sm">Substituir marcadas no DEV</button></div>
    </div>
  </form>
  <?php if ($resImport): ?>
    <hr><div class="small mb-1">Modo <code><?= h($resImport['modo']) ?></code><?= $resImport['backup'] ? ' · backup em <code>backups/' . h($resImport['backup']) . '/</code>' : '' ?></div>
    <table class="table table-sm"><tbody>
    <?php foreach ($resImport['stats'] as $t => $s): ?>
      <tr class="<?= !empty($s['ok']) ? '' : 'table-danger' ?>"><td><code><?= h($t) ?></code></td>
        <td><?= !empty($s['ok']) ? ((int)$s['linhas'] . ' linha(s) · checksum ' . ($s['chk'] === true ? 'OK' : ($s['chk'] === false ? 'divergente' : 'n/a'))) : h($s['erro']) ?></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>

<!-- ETAPA 3 -->
<div class="card">
  <div class="passo mb-1">3. Comparar DEV × Produção <span class="badge bg-success">somente leitura</span></div>
  <form method="post">
    <input type="hidden" name="action" value="comparar">
    <div class="mb-2 small text-muted">Marque as tabelas a comparar. Só as configuradas em <code>$CFG</code> podem receber carga na etapa 4.</div>
    <div class="row mb-2">
    <?php foreach ($dados['tabelas'] as $t => $info): if (!tabelaExiste($pdo, $t)) continue; ?>
      <div class="col-md-3"><label class="small"><input type="checkbox" class="form-check-input" name="comparar[]" value="<?= h($t) ?>"
        <?= isset($CFG[$t]) ? 'checked' : '' ?>> <code><?= h($t) ?></code></label></div>
    <?php endforeach; ?>
    </div>
    <button class="btn btn-primary btn-sm">Comparar</button>
  </form>
</div>
<?php endif; ?>

<?php if ($delta): ?>
<!-- ETAPA 4 -->
<div class="card">
  <div class="passo mb-1">4. Resultado e carga na produção</div>
  <div class="small text-muted mb-2">Comparação de <?= h($delta['gerado_em']) ?> (prévia de <?= h($delta['prev_gerada_em']) ?>).
    Se a produção mudou desde então, refaça as etapas 1 e 3.</div>
  <form method="post" id="form-envio">
    <input type="hidden" name="action" value="enviar_prod">
    <table class="table table-sm align-middle">
      <thead><tr><th>Enviar</th><th>Tabela</th><th class="text-end">Só no DEV<br><small>(novos)</small></th><th class="text-end">Diferentes</th>
        <th class="text-end">Iguais</th><th class="text-end">Só na PROD</th><th>Atualizar<br>diferentes?</th></tr></thead>
      <tbody>
      <?php foreach ($delta['tabelas'] as $t => $r): ?>
        <?php if (isset($r['erro'])): ?>
          <tr class="table-danger"><td></td><td><code><?= h($t) ?></code></td><td colspan="5"><?= h($r['erro']) ?></td></tr>
          <?php continue; endif; ?>
        <tr>
          <td><?php if (isset($CFG[$t])): ?><input type="checkbox" class="form-check-input" name="enviar[]" value="<?= h($t) ?>"><?php else: ?><span class="text-muted small">—</span><?php endif; ?></td>
          <td><code><?= h($t) ?></code><div class="small text-muted">chave: <?= h(implode(' + ', $r['chave'])) ?></div></td>
          <td class="text-end"><b><?= count($r['novos']) ?></b></td>
          <td class="text-end"><?= count($r['diferentes']) ?></td>
          <td class="text-end"><?= (int)$r['iguais'] ?></td>
          <td class="text-end"><?= (int)$r['so_prod'] ?></td>
          <td><?php if (!empty($CFG[$t]['upsert'])): ?><input type="checkbox" class="form-check-input" name="upd[<?= h($t) ?>]" value="1">
              <?php else: ?><span class="text-muted small">só inserir</span><?php endif; ?></td>
        </tr>
        <tr><td></td><td colspan="6" class="small">
          <?php if ($r['cols_so_dev']): ?><div class="text-danger">Colunas só no DEV (não serão enviadas; produção precisa delas): <code><?= h(implode(', ', $r['cols_so_dev'])) ?></code></div><?php endif; ?>
          <?php if ($r['cols_so_prod']): ?><div class="text-warning">Colunas só na PROD: <code><?= h(implode(', ', $r['cols_so_prod'])) ?></code></div><?php endif; ?>
          <?php if ($r['sem_chave_dev'] || $r['dup_dev'] || $r['dup_prod']): ?><div class="text-warning">Sem chave no DEV: <?= (int)$r['sem_chave_dev'] ?> · chave repetida no DEV: <?= (int)$r['dup_dev'] ?> · na PROD: <?= (int)$r['dup_prod'] ?></div><?php endif; ?>
          <?php if ($r['novos']): ?><details><summary>Ver novos (até 30)</summary><ul class="mb-1">
            <?php foreach (array_slice($r['novos'], 0, 30) as $n): ?><li><?= h(implode(' | ', array_map(function ($c) use ($n) { return isset($n[$c]) ? $n[$c] : ''; }, $r['chave']))) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
          <?php if ($r['diferentes']): ?><details><summary>Ver diferentes (até 30)</summary><ul class="mb-1">
            <?php foreach (array_slice($r['diferentes'], 0, 30) as $d): ?><li><b><?= h($d['rotulo']) ?></b> — <?php
               $p = [];
               foreach (array_slice($d['cols'], 0, 6) as $c) {
                   $dv = isset($d['dev'][$c]) ? mb_substr((string)$d['dev'][$c], 0, 40) : 'NULL';
                   $pv = isset($d['prod'][$c]) ? mb_substr((string)$d['prod'][$c], 0, 40) : 'NULL';
                   $p[] = $c . ': PROD «' . $pv . '» → DEV «' . $dv . '»';
               }
               echo h(implode(' ; ', $p)) . (count($d['cols']) > 6 ? ' …(+' . (count($d['cols']) - 6) . ')' : ''); ?></li><?php endforeach; ?></ul></details><?php endif; ?>
        </td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <?php if ($WRITE_TOKEN === ''): ?>
      <div class="alert alert-warning small">Token de escrita ausente em <code>sync_local.php</code>.</div>
    <?php else: ?>
    <div class="d-flex flex-wrap gap-3 align-items-center">
      <button name="modo_envio" value="simular" class="btn btn-outline-primary">4a. Simular (não grava)</button>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="backup_ok" value="1" id="bkp">
        <label class="form-check-label small" for="bkp">Há backup das tabelas em produção</label></div>
      <button name="modo_envio" value="aplicar" class="btn btn-danger"
        onclick="return confirm('Gravar de verdade na PRODUÇÃO?')">4b. Aplicar na produção</button>
    </div>
    <div class="small text-muted mt-2">“Aplicar” só funciona depois de uma simulação bem-sucedida com <b>exatamente a mesma seleção</b>.</div>
    <?php endif; ?>
  </form>

  <?php if ($resEnvio): ?>
    <hr><h6><?= $resEnvio['aplicar'] ? 'Resultado (APLICADO)' : 'Resultado da SIMULAÇÃO (nada foi gravado)' ?></h6>
    <table class="table table-sm"><thead><tr><th>Tabela</th><th class="text-end">Enviadas</th><th class="text-end">Inseridas</th>
      <th class="text-end">Atualizadas</th><th class="text-end">Já existiam</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($resEnvio['tabelas'] as $t => $s): ?>
      <tr class="<?= $s['erro'] ? 'table-danger' : '' ?>"><td><code><?= h($t) ?></code></td><td class="text-end"><?= (int)$s['enviadas'] ?></td>
        <td class="text-end"><?= (int)$s['inseridos'] ?></td><td class="text-end"><?= (int)$s['atualizados'] ?></td>
        <td class="text-end"><?= (int)$s['ignorados'] ?></td><td><?= $s['erro'] ? h($s['erro']) : 'OK' ?></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>
<?php endif; ?>
</div>
</body>
</html>