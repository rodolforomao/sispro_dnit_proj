<?php
// app/public/api_exportar_banco_prod_171126.php — PRODUÇÃO (somente leitura)
// Devolve, em JSON, todas as tabelas da lista branca com metadados e linhas.
// Autenticação: header X-Sync-Token = SYNC_TOKEN (config.local.php).
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

function sair($code, $arr)
{
    http_response_code($code);
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!defined('SYNC_TOKEN') || SYNC_TOKEN === '') {
    sair(503, ['success' => false, 'erro' => 'Export desabilitado.']);
}
if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'GET') {
    sair(405, ['success' => false, 'erro' => 'Use GET.']);
}
$token = isset($_SERVER['HTTP_X_SYNC_TOKEN']) ? $_SERVER['HTTP_X_SYNC_TOKEN'] : '';
if (!hash_equals(SYNC_TOKEN, (string)$token)) {
    sair(401, ['success' => false, 'erro' => 'Token inválido.']);
}

// Lista branca de tabelas exportáveis. TUDO o que o DEV pode ver está aqui.
// Para cada tabela, "chave" é usada pelo DEV para comparar. Nada é escrito.
$CFG = [
    'usuarios'                                       => ['chave' => ['email']],
    'contratos_rdci'                                 => ['chave' => ['instrumento','subtrecho']],
    'tipos'                                          => ['chave' => ['nome']],
    'usuario_setor'                                  => ['chave' => ['usuario_id','setor_id']],
    'supra_dataset_16_base_controle_geo'             => ['chave' => ['fid']],
    'supra_dataset_36_todos'                         => ['chave' => ['instrumento','lote']],
    'supra_dataset_38_todos'                         => ['chave' => ['instrumento','lote']],
    'supra_dataset_39_meio'                          => ['chave' => ['instrumento']],
    'supra_dataset_40_resumos'                       => ['chave' => ['instrumento']],
    'supra_dataset_40_slides_atlas'                  => ['chave' => ['instrumento','fid_geo']],
    'supra_log_importacao'                           => ['chave' => ['id']],
    'analise_orc_estimativa'                         => ['chave' => ['contrato','mes']],
    'analise_orc_planejado_analista'                 => ['chave' => ['contrato','mes']],
    'analise_orc_preferencia'                        => ['chave' => ['contrato']],
    'extracao_historico'                             => ['chave' => ['id']],
    'siac_contratos_dados'                           => ['chave' => ['contrato','importacao_id']],
    'siac_empenhos'                                  => ['chave' => ['contrato','numero_documento','importacao_id']],
    'siac_empenho_eventos'                           => ['chave' => ['contrato','nota_empenho','data_evento','evento']],
    'siac_import_jobs'                               => ['chave' => ['job_id']],
    'siac_medicoes'                                  => ['chave' => ['contrato','numero_medicao','importacao_id']],
    'supra_dataset_47_financeiro_orcamentario_atlas' => ['chave' => ['contrato']],
    'supra_dataset_48_loa_janelas'                   => ['chave' => ['uf','acao']],
    'rdci_notificacoes'                              => ['chave' => ['contrato_id']],
];

try {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);

    $out = [
        'success'       => true,
        'gerado_em'     => date('Y-m-d H:i:s'),
        'banco'         => $pdo->query('SELECT DATABASE()')->fetchColumn(),
        'mysql_version' => $pdo->query('SELECT VERSION()')->fetchColumn(),
        'tabelas'       => [],
    ];

    $temTabela = $pdo->prepare(
        "SELECT 1 FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1"
    );

    foreach ($CFG as $t => $info) {
        $temTabela->execute([$t]);
        if (!$temTabela->fetchColumn()) {
            continue; // tabela da lista branca que não existe em produção — ignora
        }

        // Metadados de colunas
        $cols = $pdo->query("SHOW FULL COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
        $colunasMeta = [];
        foreach ($cols as $c) {
            $colunasMeta[] = [
                'nome'  => $c['Field'],
                'tipo'  => $c['Type'],
                'null'  => $c['Null'],
                'chave' => $c['Key'],
            ];
        }

        // Linhas
        $rows = $pdo->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);

        // CREATE TABLE (usado pelo "DROP+CREATE" no DEV)
        $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_ASSOC);
        $createSql = isset($create['Create Table']) ? $create['Create Table'] : '';

        // AUTO_INCREMENT atual
        $stAi = $pdo->prepare(
            "SELECT AUTO_INCREMENT FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
        );
        $stAi->execute([$t]);
        $ai = $stAi->fetchColumn();

        $out['tabelas'][$t] = [
            'total'          => count($rows),
            'colunas'        => $colunasMeta,
            'linhas'         => $rows,
            'checksum'       => hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE)),
            'create_sql'     => $createSql,
            'auto_increment' => $ai !== false && $ai !== null ? (int)$ai : null,
        ];
    }

    echo json_encode($out, JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    sair(500, ['success' => false, 'erro' => $e->getMessage()]);
}