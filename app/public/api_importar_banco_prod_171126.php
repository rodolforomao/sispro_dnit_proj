<?php
// app/public/api_importar_banco_prod_171126.php — PRODUÇÃO (escrita)
// Recebe linhas do DEV e grava SEM apagar nada:
//   modo 'inserir' → só insere se a chave ainda não existe
//   modo 'upsert'  → insere ou atualiza pela chave única
// dry_run=true executa dentro de uma transação e faz ROLLBACK.
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

function sair($code, $arr)
{
    http_response_code($code);
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!defined('SYNC_WRITE_TOKEN') || SYNC_WRITE_TOKEN === '') {
    sair(503, array('ok' => false, 'erro' => 'Escrita desabilitada.'));
}
if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    sair(405, array('ok' => false, 'erro' => 'Use POST.'));
}
$token = isset($_SERVER['HTTP_X_SYNC_TOKEN']) ? $_SERVER['HTTP_X_SYNC_TOKEN'] : '';
if (!hash_equals(SYNC_WRITE_TOKEN, (string)$token)) {
    sair(401, array('ok' => false, 'erro' => 'Token inválido.'));
}

// --------------------------------------------------------------------
// Tabelas liberadas para escrita. Manter em sincronia com:
//   - api_exportar_banco_prod_171126.php ($CFG)
//   - app/Controllers/CompararBancosController.php ($this->cfg)
// --------------------------------------------------------------------
$PERMITIDAS = array(

    // ---------- núcleo -------------------------------------------
    'usuarios' => array(
        'chave'         => array('email'),
        'modos'         => array('inserir'),
        'bloquear'      => array('id','reset_token','reset_expires'),
        'ref'           => array('equipe_id' => 'equipes'),
        'nao_atualizar' => array(),
    ),
    'contratos_rdci' => array(
        'chave'         => array('instrumento','subtrecho'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('created_at','updated_at'),
    ),
    'tipos' => array(
        'chave'         => array('nome'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array(),
    ),
    'usuario_setor' => array(
        'chave'         => array('usuario_id','setor_id'),
        'modos'         => array('inserir'),
        'bloquear'      => array(),
        'ref'           => array(),
        'nao_atualizar' => array(),
    ),

    // ---------- geodados / scrapper ------------------------------
    'supra_dataset_16_base_controle_geo' => array(
        'chave'         => array('fid'),
        'modos'         => array('inserir'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('criado_em'),
    ),
    'supra_dataset_36_todos' => array(
        'chave'         => array('instrumento','lote'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('atualizado_em'),
    ),
    'supra_dataset_38_todos' => array(
        'chave'         => array('instrumento','lote'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('created_at','updated_at'),
    ),
    'supra_dataset_39_meio' => array(
        'chave'         => array('instrumento'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('atualizado_em'),
    ),
    'supra_dataset_40_resumos' => array(
        'chave'         => array('instrumento'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('atualizado_em'),
    ),
    'supra_dataset_40_slides_atlas' => array(
        'chave'         => array('instrumento','fid_geo'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('criado_em'),
    ),
    'supra_log_importacao' => array(
        'chave'         => array('id'),
        'modos'         => array('inserir'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array(),
    ),

    // ---------- análise orçamentária -----------------------------
    'analise_orc_estimativa' => array(
        'chave'         => array('contrato','mes'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array(),
        'ref'           => array(),
        'nao_atualizar' => array('alterado_em'),
    ),
    'analise_orc_planejado_analista' => array(
        'chave'         => array('contrato','mes'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('alterado_em'),
    ),
    'analise_orc_preferencia' => array(
        'chave'         => array('contrato'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array(),
        'ref'           => array(),
        'nao_atualizar' => array('alterado_em'),
    ),
    'extracao_historico' => array(
        'chave'         => array('id'),
        'modos'         => array('inserir'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array(),
    ),

    // ---------- SIAC ---------------------------------------------
    'siac_contratos_dados' => array(
        'chave'         => array('contrato','importacao_id'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('criado_em'),
    ),
    'siac_empenhos' => array(
        'chave'         => array('contrato','numero_documento','importacao_id'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('criado_em'),
    ),
    'siac_empenho_eventos' => array(
        'chave'         => array('contrato','nota_empenho','data_evento','evento'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('criado_em'),
    ),
    'siac_import_jobs' => array(
        'chave'         => array('job_id'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array(),
        'ref'           => array(),
        'nao_atualizar' => array('atualizado_em','finalizado_em'),
    ),
    'siac_medicoes' => array(
        'chave'         => array('contrato','numero_medicao','importacao_id'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('importado_em'),
    ),

    // ---------- relatórios / notificações ------------------------
    'supra_dataset_47_financeiro_orcamentario_atlas' => array(
        'chave'         => array('contrato'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('importado_em'),
    ),
    'supra_dataset_48_loa_janelas' => array(
        'chave'         => array('uf','acao'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array('importado_em'),
    ),
    'rdci_notificacoes' => array(
        'chave'         => array('contrato_id'),
        'modos'         => array('inserir','upsert'),
        'bloquear'      => array('id'),
        'ref'           => array(),
        'nao_atualizar' => array(),
    ),
);
$MAX_LINHAS = 500;

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) sair(400, array('ok' => false, 'erro' => 'JSON inválido.'));

$tabela  = isset($in['tabela'])  ? (string)$in['tabela']  : '';
$modo    = isset($in['modo'])    ? (string)$in['modo']    : '';
$dry     = !isset($in['dry_run']) || $in['dry_run'] !== false; // padrão: simular
$colunas = isset($in['colunas']) && is_array($in['colunas']) ? $in['colunas'] : array();
$linhas  = isset($in['linhas'])  && is_array($in['linhas'])  ? $in['linhas']  : array();

if (!isset($PERMITIDAS[$tabela]))            sair(403, array('ok' => false, 'erro' => 'Tabela não liberada: ' . $tabela));
$cfg = $PERMITIDAS[$tabela];
if (!in_array($modo, $cfg['modos'], true))   sair(403, array('ok' => false, 'erro' => "Modo '$modo' não permitido para $tabela."));
if (!$colunas || !$linhas)                   sair(422, array('ok' => false, 'erro' => 'Sem colunas ou linhas.'));
if (count($linhas) > $MAX_LINHAS)            sair(413, array('ok' => false, 'erro' => 'Lote maior que ' . $MAX_LINHAS . ' linhas.'));

try {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    $pdo->exec('SET NAMES utf8');

    // colunas válidas
    $existentes = $pdo->query('SHOW COLUMNS FROM `' . $tabela . '`')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($colunas as $c) {
        if (!is_string($c) || !preg_match('/^[A-Za-z0-9_]+$/', $c))
            sair(422, array('ok' => false, 'erro' => 'Nome de coluna inválido.'));
        if (!in_array($c, $existentes, true))
            sair(422, array('ok' => false, 'erro' => "Coluna '$c' não existe em produção ($tabela). Ajuste o schema antes."));
        if (in_array($c, $cfg['bloquear'], true))
            sair(422, array('ok' => false, 'erro' => "Coluna '$c' é bloqueada."));
    }
    $idxChave = array();
    foreach ($cfg['chave'] as $k) {
        $pos = array_search($k, $colunas, true);
        if ($pos === false) sair(422, array('ok' => false, 'erro' => "Coluna de chave '$k' não enviada."));
        $idxChave[$k] = $pos;
    }

    // upsert exige índice ÚNICO exatamente sobre as colunas da chave
    if ($modo === 'upsert') {
        $st = $pdo->prepare(
            'SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0'
        );
        $st->execute(array($tabela));
        $grupos = array();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $grupos[$r['INDEX_NAME']][] = $r['COLUMN_NAME'];
        $achou = false;
        foreach ($grupos as $cols) {
            $a = $cols; $b = $cfg['chave']; sort($a); sort($b);
            if ($a === $b) { $achou = true; break; }
        }
        if (!$achou)
            sair(422, array('ok' => false, 'erro' => 'Produção não tem índice único em (' . implode(',', $cfg['chave']) . '). Upsert recusado.'));
    }

    $q         = function ($c) { return '`' . $c . '`'; };
    $listaCols = implode(', ', array_map($q, $colunas));

    if ($modo === 'inserir') {
        $sel = array();
        foreach ($colunas as $c) {
            $sel[] = isset($cfg['ref'][$c])
                ? '(SELECT id FROM ' . $q($cfg['ref'][$c]) . ' WHERE id = ?)'
                : '?';
        }
        $cond = array();
        foreach ($cfg['chave'] as $k) $cond[] = $q($k) . ' = ?';
        $sql = 'INSERT INTO ' . $q($tabela) . ' (' . $listaCols . ') SELECT ' . implode(', ', $sel)
             . ' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM ' . $q($tabela)
             . ' WHERE ' . implode(' AND ', $cond) . ')';
    } else {
        $upd = array();
        foreach ($colunas as $c) {
            if (in_array($c, $cfg['chave'], true))         continue;
            if (in_array($c, $cfg['nao_atualizar'], true)) continue;
            $upd[] = $q($c) . ' = VALUES(' . $q($c) . ')';
        }
        if (!$upd) { $k0 = $cfg['chave'][0]; $upd[] = $q($k0) . ' = ' . $q($k0); }
        $sql = 'INSERT INTO ' . $q($tabela) . ' (' . $listaCols . ') VALUES ('
             . implode(', ', array_fill(0, count($colunas), '?'))
             . ') ON DUPLICATE KEY UPDATE ' . implode(', ', $upd);
    }

    $stmt = $pdo->prepare($sql);
    $ins = 0; $atu = 0; $ign = 0;

    $pdo->beginTransaction();
    try {
        foreach ($linhas as $l) {
            if (!is_array($l) || count($l) !== count($colunas))
                throw new Exception('Linha com número de colunas diferente do cabeçalho.');
            $vazia = false;
            foreach ($idxChave as $pos) {
                if ($l[$pos] === null || trim((string)$l[$pos]) === '') { $vazia = true; }
            }
            if ($vazia) { $ign++; continue; }

            $params = array_values($l);
            if ($modo === 'inserir') foreach ($idxChave as $pos) $params[] = $l[$pos];
            $stmt->execute($params);
            $n = $stmt->rowCount();
            if ($modo === 'inserir')   { if ($n > 0) $ins++; else $ign++; }
            else                        { if ($n === 1) $ins++; elseif ($n >= 2) $atu++; else $ign++; }
        }
        if ($dry) $pdo->rollBack(); else $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    error_log('[sync_delta] ' . $tabela . ' modo=' . $modo . ' dry=' . ($dry ? '1' : '0') . " ins=$ins atu=$atu ign=$ign");
    sair(200, array(
        'ok'          => true,
        'dry_run'     => $dry,
        'tabela'      => $tabela,
        'modo'        => $modo,
        'inseridos'   => $ins,
        'atualizados' => $atu,
        'ignorados'   => $ign,
    ));
} catch (Exception $e) {
    sair(500, array('ok' => false, 'erro' => $e->getMessage()));
}