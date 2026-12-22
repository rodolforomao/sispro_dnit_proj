<?php
// app/public/importar_siac_isabella.php
//
// Alterações desta versão:
//  - JOBS_DIR resolvido em runtime com fallback (env → app/public → /tmp)
//  - PHP bin resolvido via PHP_BINARY (validado por basename conter 'php')
//    → Linux paths → Windows paths → 'php' (PATH)
//  - exec() usa escapeshellarg() em ambos os paths (mais seguro no Windows)
//  - Log de debug (PHP_BINARY, phpBin escolhido, exit code) em ds38_ultimo_log.txt
//  - Ao acessar (acao=ambiente_check), atualiza antes o Dataset 38 (TTL).
//  - Nova ação atualizar_ds38 (manual / forçada).
//  - incluir_delegadas (checkbox, padrão DESMARCADO).

require_once __DIR__ . '/config.php';

if (session_status() === PHP_SESSION_NONE) session_start();
session_write_close();
header('Content-Type: application/json; charset=utf-8');

const SCRIPT_SIAC = __DIR__ . '/script_siac_isabella.php';
const T_JOBS      = 'siac_import_jobs';
const T_MED       = 'siac_medicoes';
const T_DS38      = 'supra_dataset_38_todos';
const EDGEDRIVER  = __DIR__ . '/msedgedriver.exe';

// >>> AJUSTAR: nome do arquivo do importador do Dataset 38 <<<
const SCRIPT_DS38 = __DIR__ . '/importar_supra_dataset_38.php';
const DS38_TTL    = 600;

// =============================================================
// HELPERS DE AMBIENTE
// =============================================================

function sispro_resolveJobsDir() {
    $cands = array();
    $env = getenv('SISPRO_JOBS_DIR');
    if ($env !== false && $env !== '') {
        $cands[] = rtrim($env, '/\\');
    }
    $cands[] = __DIR__ . '/importar_siac_jobs';
    $cands[] = rtrim(sys_get_temp_dir(), '/\\') . '/sispro_siac_jobs';
    foreach ($cands as $d) {
        if ($d === '') continue;
        if (!is_dir($d)) { @mkdir($d, 0775, true); }
        if (is_dir($d) && is_writable($d)) { return $d; }
    }
    return null;
}

/**
 * Resolve o binário PHP.
 *
 * IMPORTANTE: sob Apache mod_php no Windows, PHP_BINARY aponta para httpd.exe
 * (não php.exe). Por isso só aceitamos PHP_BINARY se o basename contém 'php'.
 */
function sispro_resolvePhpBin() {
    if (defined('PHP_BINARY') && PHP_BINARY && is_file(PHP_BINARY)) {
        $bn = strtolower(basename(PHP_BINARY));
        if (strpos($bn, 'php') !== false) {
            return PHP_BINARY;
        }
    }
    foreach (array(
        '/usr/bin/php7.0', '/usr/bin/php',
        '/usr/local/bin/php', '/usr/local/bin/php7.0',
        'C:\\xampp\\php\\php.exe', 'C:\\php\\php.exe'
    ) as $p) {
        if (is_file($p)) return $p;
    }
    return 'php';
}

$__jobsDir = sispro_resolveJobsDir();
if ($__jobsDir === null) {
    http_response_code(500);
    echo json_encode(array(
        'ok' => false,
        'erro' => 'Nenhum diretório gravável para jobs. Defina SISPRO_JOBS_DIR ou crie '
                . '/var/www/sispro/app/public/importar_siac_jobs com chown www-data.'
    ), JSON_UNESCAPED_UNICODE);
    exit;
}
define('JOBS_DIR', $__jobsDir);

// =============================================================
// ROTEAMENTO
// =============================================================

$acao = $_REQUEST['acao'] ?? '';
try {
    switch ($acao) {
        case 'ambiente_check':  ambienteCheck($pdo);  break;
        case 'atualizar_ds38':  atualizarDs38Acao();  break;
        case 'executar':        executar($pdo);       break;
        case 'status':          status($pdo);         break;
        case 'historico':       historico($pdo);      break;
        case 'cancelar':        cancelar($pdo);       break;
        case 'relatorio':       relatorio($pdo);      break;
        case 'ultima_extracao': ultimaExtracao($pdo); break;
        default:                falha(400, 'Ação inválida');
    }
} catch (Throwable $e) {
    falha(500, $e->getMessage());
}

function falha(int $code, string $msg)
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'erro' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

// =============================================================
// FILTRO DE TIPO DE CONTRATAÇÃO
// =============================================================
function incluirDelegadas(): bool
{
    return filter_var($_REQUEST['incluir_delegadas'] ?? false, FILTER_VALIDATE_BOOLEAN);
}

function tiposContratacao(): array
{
    return incluirDelegadas() ? ['direta', 'delegada'] : ['direta'];
}

function tiposSqlIn(): string
{
    return "'" . implode("','", tiposContratacao()) . "'";
}

function rotuloTipos(): string
{
    return implode('/', array_map('ucfirst', tiposContratacao()));
}

// =============================================================
// ATUALIZAÇÃO DO DATASET 38
// =============================================================
function garantirDs38(bool $forcar = false): array
{
    $marca = JOBS_DIR . '/ds38_ultima_atualizacao.txt';

    if (!$forcar && is_file($marca)) {
        $ultima = (int)@file_get_contents($marca);
        if ($ultima > 0 && (time() - $ultima) < DS38_TTL) {
            return [
                'ok'         => true,
                'atualizado' => false,
                'mensagem'   => 'Dataset 38 atualizado recentemente (' . date('d/m/Y H:i:s', $ultima) . ').',
            ];
        }
    }

    if (!is_file(SCRIPT_DS38)) {
        return ['ok' => false, 'atualizado' => false,
                'mensagem' => 'Importador do Dataset 38 não encontrado em ' . SCRIPT_DS38];
    }

    $phpBin = sispro_resolvePhpBin();

    @set_time_limit(0);
    // O script do DS38 faz require_once 'config.php' (caminho relativo): roda a partir da pasta dele
    $cwdAnterior = getcwd();
    @chdir(dirname(SCRIPT_DS38));

    $out = []; $exit = -1;
    // escapeshellarg em ambos: sempre quotes (safer no Windows que escapeshellcmd,
    // que só quota quando detecta chars especiais)
    exec(escapeshellarg($phpBin) . ' ' . escapeshellarg(SCRIPT_DS38) . ' 2>&1', $out, $exit);

    if ($cwdAnterior !== false) @chdir($cwdAnterior);

    // Grava log com info de debug para troubleshooting
    $debug = "[" . date('Y-m-d H:i:s') . "] PHP_BINARY=" . (defined('PHP_BINARY') ? PHP_BINARY : '(undef)') . "\n"
           . "[" . date('Y-m-d H:i:s') . "] phpBin usado=" . $phpBin . "\n"
           . "[" . date('Y-m-d H:i:s') . "] exit=" . $exit . "\n"
           . "[" . date('Y-m-d H:i:s') . "] --- output ---\n"
           . implode("\n", $out);
    @file_put_contents(JOBS_DIR . '/ds38_ultimo_log.txt', $debug);

    if ($exit !== 0) {
        $hint = '';
        $outStr = implode(' ', $out);
        if (strpos($outStr, 'mpm_winnt') !== false || strpos($outStr, 'httpd') !== false) {
            $hint = ' [DICA: PHP_BINARY apontou para o Apache — binário PHP incorreto]';
        }
        return [
            'ok'         => false,
            'atualizado' => false,
            'mensagem'   => 'Falha ao atualizar Dataset 38 (exit ' . $exit . '): '
                          . implode(' | ', array_slice($out, -3)) . $hint,
        ];
    }

    @file_put_contents($marca, (string)time());
    return [
        'ok'         => true,
        'atualizado' => true,
        'mensagem'   => 'Dataset 38 atualizado em ' . date('d/m/Y H:i:s') . '.',
    ];
}

function atualizarDs38Acao()
{
    $r = garantirDs38(!empty($_REQUEST['forcar']));
    if (!$r['ok']) {
        http_response_code(500);
        $r['erro'] = $r['mensagem'];
    }
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
}

// =============================================================
// AMBIENTE
// =============================================================
function ambienteCheck(PDO $pdo)
{
    // Atualiza o Dataset 38 ao acessar (use sem_atualizar=1 para só recontar)
    $ds38Atualizacao = null;
    if (empty($_REQUEST['sem_atualizar'])) {
        $ds38Atualizacao = garantirDs38(false);
    }

    $autoload  = __DIR__ . '/../vendor/autoload.php';
    $temParser = false;
    if (is_file($autoload)) {
        require_once $autoload;
        $temParser = class_exists('Smalot\\PdfParser\\Parser');
    }

    $tabelas = [];
    foreach ([T_MED, T_JOBS, T_DS38] as $t) {
        try { $tabelas[$t] = (bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn(); }
        catch (Throwable $e) { $tabelas[$t] = false; }
    }

    $totalContratos = 0;
    $porTipo        = [];
    if ($tabelas[T_DS38]) {
        try {
            $porTipo = $pdo->query("
                SELECT tipo_contratacao AS tipo, COUNT(DISTINCT instrumento) AS qtd
                  FROM `" . T_DS38 . "`
                 WHERE instrumento    IS NOT NULL AND instrumento    <> ''
                   AND unidade_manual IS NOT NULL AND unidade_manual <> ''
                 GROUP BY tipo_contratacao
                 ORDER BY qtd DESC
            ")->fetchAll(PDO::FETCH_KEY_PAIR);

            $in = tiposSqlIn();
            $totalContratos = (int)$pdo->query("
                SELECT COUNT(DISTINCT instrumento)
                  FROM `" . T_DS38 . "`
                 WHERE instrumento    IS NOT NULL AND instrumento    <> ''
                   AND unidade_manual IS NOT NULL AND unidade_manual <> ''
                   AND LOWER(TRIM(tipo_contratacao)) IN ($in)
            ")->fetchColumn();
        } catch (Throwable $e) {}
    }

    echo json_encode([
        'ok'                => $temParser && !in_array(false, $tabelas, true) && is_dir(JOBS_DIR) && is_file(EDGEDRIVER),
        'autoload'          => is_file($autoload),
        'pdf_parser'        => $temParser,
        'script_php'        => is_file(SCRIPT_SIAC),
        'edgedriver'        => is_file(EDGEDRIVER) ? EDGEDRIVER : 'AUSENTE — coloque msedgedriver.exe em app/public/',
        'pasta_jobs'        => is_dir(JOBS_DIR),
        'tabelas'           => $tabelas,
        'contratos_ds38'    => $totalContratos,
        'por_tipo'          => $porTipo,
        'tipos_usados'      => tiposContratacao(),
        'incluir_delegadas' => incluirDelegadas(),
        'ds38_atualizacao'  => $ds38Atualizacao,
        'os'                => PHP_OS,
    ], JSON_UNESCAPED_UNICODE);
}

// =============================================================
// EXECUTAR
// =============================================================
function executar(PDO $pdo)
{
    $usuario       = trim((string)($_POST['usuario'] ?? ''));
    $senha         = (string)($_POST['senha']   ?? '');
    $contratoUnico = trim((string)($_POST['contrato_unico'] ?? ''));

    if ($usuario === '' || $senha === '') {
        falha(422, 'Usuário e senha são obrigatórios');
    }
    if (!is_file(SCRIPT_SIAC)) {
        falha(500, 'script_siac_isabella.php não encontrado em ' . SCRIPT_SIAC);
    }
    if (!is_file(__DIR__ . '/../vendor/autoload.php')) {
        falha(500, 'vendor/autoload.php ausente. Instale smalot/pdfparser.');
    }
    if (!is_file(EDGEDRIVER)) {
        falha(500, 'msedgedriver.exe não encontrado em ' . EDGEDRIVER);
    }
    if (!is_dir(JOBS_DIR)) {
        falha(500, 'Pasta ' . JOBS_DIR . ' não existe e não pôde ser criada.');
    }

    $tipos  = tiposContratacao();
    $rotulo = rotuloTipos();

    try {
        $in  = tiposSqlIn();
        $sql = "
            SELECT instrumento AS Contrato, unidade_manual AS Estado
              FROM `" . T_DS38 . "`
             WHERE instrumento    IS NOT NULL AND instrumento    <> ''
               AND unidade_manual IS NOT NULL AND unidade_manual <> ''
               AND LOWER(TRIM(tipo_contratacao)) IN ($in)
        ";
        $params = [];
        if ($contratoUnico !== '') {
            $sql .= " AND instrumento = :contrato ";
            $params[':contrato'] = $contratoUnico;
        }
        $sql .= " GROUP BY instrumento, unidade_manual ORDER BY instrumento";

        $st = $pdo->prepare($sql);
        $st->execute($params);
        $contratos = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        falha(422, 'Falha ao ler Dataset 38: ' . $e->getMessage());
    }
    if (!$contratos) {
        if ($contratoUnico !== '') {
            falha(422, "Contrato \"{$contratoUnico}\" não encontrado com tipo {$rotulo} no Dataset 38.");
        }
        falha(422, "Nenhum contrato {$rotulo} no Dataset 38. Atualize-o primeiro.");
    }

    $jobId  = 'siac_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    $jobDir = JOBS_DIR . '/' . $jobId;

    if (!@mkdir($jobDir, 0775, true) || !is_dir($jobDir)) {
        falha(500, 'Não foi possível criar ' . $jobDir);
    }
    @mkdir($jobDir . '/saida', 0775, true);

    $contratosJson = $jobDir . '/contratos.json';
    file_put_contents($contratosJson, json_encode($contratos, JSON_UNESCAPED_UNICODE));

    try {
        $pdo->prepare("
            INSERT INTO `" . T_JOBS . "`
                (job_id, status, etapa, progresso, total, processados,
                 inseridos, contratos_afetados, iniciado_em, atualizado_em, usuario)
            VALUES (?, 'iniciando', 'spawn', 0, ?, 0, 0, 0, NOW(), NOW(), ?)
        ")->execute([$jobId, count($contratos), $usuario]);
    } catch (Throwable $e) {
        falha(500, 'Falha ao registrar job: ' . $e->getMessage());
    }

    $phpBin = sispro_resolvePhpBin();

    $cmd = '"' . $phpBin . '" "' . SCRIPT_SIAC . '"'
         . ' --contratos="'  . $contratosJson . '"'
         . ' --output-dir="' . $jobDir . '/saida"'
         . ' --job="'        . $jobId . '"'
         . ' --config="'     . __DIR__ . '/config.php"';

    $logFile = $jobDir . '/log.txt';

    @file_put_contents($logFile,
        "[" . date('Y-m-d H:i:s') . "] INICIANDO JOB $jobId\n" .
        "[modo] " . ($contratoUnico !== '' ? "TESTE (1 contrato: $contratoUnico)" : "COMPLETO (" . count($contratos) . " contratos)") . "\n" .
        "[filtro] tipos=" . implode(',', $tipos) . " (incluir_delegadas=" . (incluirDelegadas() ? 'SIM' : 'NAO') . ")\n" .
        "[cmd] $cmd\n" .
        "[" . date('Y-m-d H:i:s') . "] ----------------------------------------\n",
        FILE_APPEND
    );

    $env = [
        'SIAC_USER'    => $usuario,
        'SIAC_PASS'    => $senha,
        'EDGEDRIVER'   => EDGEDRIVER,
        'SYSTEMROOT'   => getenv('SYSTEMROOT')   ?: 'C:\\Windows',
        'WINDIR'       => getenv('WINDIR')       ?: 'C:\\Windows',
        'PATH'         => getenv('PATH')         ?: '',
        'TEMP'         => getenv('TEMP')         ?: sys_get_temp_dir(),
        'TMP'          => getenv('TMP')          ?: sys_get_temp_dir(),
        'USERPROFILE'  => getenv('USERPROFILE')  ?: '',
        'PROGRAMFILES' => getenv('PROGRAMFILES') ?: 'C:\\Program Files',
    ];

    $proc = @proc_open(
        $cmd,
        [0 => ['pipe','r'], 1 => ['file',$logFile,'a'], 2 => ['file',$logFile,'a']],
        $pipes,
        $jobDir,
        $env,
        ['bypass_shell' => true]
    );

    if (!is_resource($proc)) {
        $erroMsg = 'proc_open falhou. Verifique ' . $logFile;
        try {
            $pdo->prepare("UPDATE `" . T_JOBS . "` SET status='erro', erro=?, atualizado_em=NOW(), finalizado_em=NOW() WHERE job_id=?")
                ->execute([$erroMsg, $jobId]);
        } catch (Throwable $e) {}
        falha(500, $erroMsg);
    }
    fclose($pipes[0]);
    $pid = proc_get_status($proc)['pid'] ?? null;

    @file_put_contents($jobDir . '/meta.json', json_encode([
        'job_id' => $jobId, 'pid' => $pid, 'php' => $phpBin,
        'cmd'    => $cmd, 'usuario' => $usuario,
        'contrato_unico'    => $contratoUnico ?: null,
        'tipos_contratacao' => $tipos,
        'incluir_delegadas' => incluirDelegadas(),
        'iniciado_em' => date('Y-m-d H:i:s'),
        'total_contratos' => count($contratos),
    ], JSON_UNESCAPED_UNICODE));

    echo json_encode([
        'ok'    => true,
        'job'   => $jobId,
        'pid'   => $pid,
        'total' => count($contratos),
        'modo'  => $contratoUnico !== '' ? 'teste' : 'completo',
        'tipos' => $tipos,
        'log'   => 'app/public/importar_siac_jobs/' . $jobId . '/log.txt',
    ]);
}

// =============================================================
// STATUS
// =============================================================
function status(PDO $pdo)
{
    $job = preg_replace('/[^A-Za-z0-9_\-]/', '', $_GET['job'] ?? '');
    if ($job === '') falha(422, 'job obrigatório');

    $st = $pdo->prepare("
        SELECT *, TIMESTAMPDIFF(SECOND, atualizado_em, NOW()) AS parado_seg
          FROM `" . T_JOBS . "` WHERE job_id = ?
    ");
    $st->execute([$job]);
    $j = $st->fetch(PDO::FETCH_ASSOC);
    if (!$j) falha(404, 'job não encontrado');

    $parado = (int)$j['parado_seg'];
    $msg = null;
    if ($j['status'] === 'iniciando' && $parado > 180) {
        $msg = 'O scraper travou em "iniciando" há ' . round($parado/60) . ' min. '
             . 'Verifique app/public/importar_siac_jobs/' . $job . '/log.txt';
    } elseif ($j['status'] === 'rodando' && $parado > 1800) {
        $msg = 'O scraper parou de atualizar há ' . round($parado/60) . ' min.';
    }
    if ($msg) {
        $pdo->prepare("UPDATE `" . T_JOBS . "` SET status='erro', erro=?, atualizado_em=NOW(), finalizado_em=NOW() WHERE job_id=?")
            ->execute([$msg, $job]);
        $j['status'] = 'erro';
        $j['erro']   = $msg;
    }

    $ign = json_decode((string)($j['ignorados'] ?? ''), true);
    $ign = is_array($ign) ? $ign : [];

    $relFile = JOBS_DIR . '/' . $job . '/saida/relatorio.json';
    $relOk   = is_file($relFile);

    echo json_encode([
        'status'              => $j['status'],
        'etapa'               => $j['etapa'],
        'login_ok'            => $j['login_ok'] === null ? null : (int)$j['login_ok'],
        'progresso'           => (float)$j['progresso'],
        'total'               => (int)$j['total'],
        'processados'         => (int)$j['processados'],
        'contrato_atual'      => $j['contrato_atual'],
        'inseridos'           => (int)$j['inseridos'],
        'contratos_afetados'  => (int)$j['contratos_afetados'],
        'contratos_ignorados' => count($ign),
        'ignorados_detalhe'   => $ign,
        'erro'                => $j['erro'],
        'ok'                  => !in_array($j['status'], ['erro'], true),
        'parado_segundos'     => $parado,
        'relatorio_disponivel'=> $relOk,
    ], JSON_UNESCAPED_UNICODE);
}

// =============================================================
// HISTÓRICO
// =============================================================
function historico(PDO $pdo)
{
    try {
        $itens = $pdo->query("
            SELECT job_id, status, etapa, login_ok, total, processados, inseridos,
                   contratos_afetados, usuario, iniciado_em, finalizado_em, erro
              FROM `" . T_JOBS . "`
             ORDER BY iniciado_em DESC LIMIT 10
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $itens = []; }
    echo json_encode(['itens' => $itens], JSON_UNESCAPED_UNICODE);
}

// =============================================================
// CANCELAR
// =============================================================
function cancelar(PDO $pdo)
{
    $job = preg_replace('/[^A-Za-z0-9_\-]/', '', $_REQUEST['job'] ?? '');
    if ($job === '') falha(422, 'job obrigatório');

    $st = $pdo->prepare("SELECT status FROM `" . T_JOBS . "` WHERE job_id = ?");
    $st->execute([$job]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) falha(404, 'job não encontrado');

    if (!in_array($row['status'], ['iniciando', 'rodando'], true)) {
        echo json_encode([
            'ok'       => true,
            'job'      => $job,
            'mensagem' => 'Job já está finalizado (' . $row['status'] . ').',
            'status'   => $row['status'],
        ], JSON_UNESCAPED_UNICODE);
        return;
    }

    $jobDir   = JOBS_DIR . '/' . $job;
    $metaFile = $jobDir . '/meta.json';
    $pid = null;
    if (is_file($metaFile)) {
        $meta = json_decode((string)file_get_contents($metaFile), true);
        $pid  = isset($meta['pid']) ? (int)$meta['pid'] : null;
    }

    if (!$pid) {
        falha(500, 'PID do processo não encontrado em ' . $metaFile . '. Use o Gerenciador de Tarefas.');
    }

    $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
    $matou = false;
    $exit  = -1;
    $out   = [];
    if ($isWindows) {
        @exec('taskkill /F /T /PID ' . $pid . ' 2>&1', $out, $exit);
        $matou = in_array($exit, [0, 128], true);
    } else {
        @exec('kill -9 ' . $pid . ' 2>&1', $out, $exit);
        $matou = ($exit === 0);
    }

    if (!$matou) {
        echo json_encode([
            'ok'    => false,
            'erro'  => 'Não foi possível matar o processo (PID ' . $pid . ', exit ' . $exit . '). '
                     . 'Use o Gerenciador de Tarefas.',
            'saida' => $out,
        ], JSON_UNESCAPED_UNICODE);
        return;
    }

    $msg = 'Cancelado pelo usuário em ' . date('d/m/Y H:i:s');
    $pdo->prepare("
        UPDATE `" . T_JOBS . "`
           SET status='cancelado', etapa='cancelado', erro=?,
               atualizado_em=NOW(), finalizado_em=NOW()
         WHERE job_id=?
    ")->execute([$msg, $job]);

    @file_put_contents($jobDir . '/cancelado.flag', date('Y-m-d H:i:s'));

    echo json_encode([
        'ok'       => true,
        'job'      => $job,
        'pid'      => $pid,
        'mensagem' => 'Cancelamento solicitado. O processo foi interrompido.',
        'status'   => 'cancelado',
    ], JSON_UNESCAPED_UNICODE);
}

// =============================================================
// RELATÓRIO POR CONTRATO
// =============================================================
function relatorio(PDO $pdo)
{
    $job = preg_replace('/[^A-Za-z0-9_\-]/', '', $_GET['job'] ?? '');
    if ($job === '') falha(422, 'job obrigatório');

    $st = $pdo->prepare("
        SELECT status, total, processados, inseridos, iniciado_em, finalizado_em
          FROM `" . T_JOBS . "` WHERE job_id = ?
    ");
    $st->execute([$job]);
    $j = $st->fetch(PDO::FETCH_ASSOC);
    if (!$j) falha(404, 'job não encontrado');

    $relFile = JOBS_DIR . '/' . $job . '/saida/relatorio.json';
    $itens = [];
    if (is_file($relFile)) {
        $itens = json_decode((string)file_get_contents($relFile), true) ?: [];
    }

    $ok = 0; $ignorado = 0; $erro = 0; $totalMed = 0;
    foreach ($itens as $r) {
        $status = $r['status'] ?? 'IGNORADO';
        if ($status === 'OK') { $ok++; $totalMed += (int)($r['medicoes'] ?? 0); }
        elseif ($status === 'ERRO') $erro++;
        else $ignorado++;
    }

    echo json_encode([
        'ok'           => true,
        'job'          => $job,
        'status'       => $j['status'],
        'iniciado_em'  => $j['iniciado_em'],
        'finalizado_em'=> $j['finalizado_em'],
        'total'        => (int)$j['total'],
        'processados'  => (int)$j['processados'],
        'resumo' => [
            'ok'       => $ok,
            'ignorado' => $ignorado,
            'erro'     => $erro,
            'medicoes' => $totalMed,
        ],
        'itens' => $itens,
    ], JSON_UNESCAPED_UNICODE);
}

// =============================================================
// ÚLTIMA EXTRAÇÃO COMPLETA
// =============================================================
function ultimaExtracao(PDO $pdo)
{
    try {
        $st = $pdo->query("
            SELECT job_id, status, etapa, total, processados, inseridos,
                   contratos_afetados, iniciado_em, finalizado_em, usuario, erro
              FROM `" . T_JOBS . "`
             WHERE total > 1
             ORDER BY iniciado_em DESC
             LIMIT 1
        ");
        $j = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        echo json_encode(['ok' => true, 'job' => $j], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'erro' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
}