<?php
// app/Controllers/CompararBancosController.php
//
// Fluxo:
//   1) page load      → compara DEV x PROD (tabelas + contagem)
//   2) POST comparar  → para as tabelas marcadas, monta lista de "novos"
//                       e "diferentes" (usa $CFG ou fallback pela PK)
//   3) POST enviar    → envia só as linhas marcadas para PROD
//
// Usa os endpoints:
//   SYNC_URL        → api_exportar_banco_prod_171126.php (leitura)
//   SYNC_WRITE_URL  → api_importar_banco_prod_171126.php (escrita)

class CompararBancosController
{
    private $pdo;
    private $cfg;
    private $previewFile;
    private $deltaFile;
    private $backupDir;
    private $lote = 200;

    public function index()
    {
        if (session_status() === PHP_SESSION_NONE) session_start();
        require_once __DIR__ . '/../public/config.php';
        if (is_file(__DIR__ . '/../public/sync_local.php')) {
            require_once __DIR__ . '/../public/sync_local.php';
        }

        global $pdo;
        $this->pdo       = $pdo;
        $this->backupDir = __DIR__ . '/../backups';
        if (!is_dir($this->backupDir)) @mkdir($this->backupDir, 0755, true);
        $this->previewFile = $this->backupDir . '/sync_banco_preview.json';
        $this->deltaFile   = $this->backupDir . '/sync_delta.json';

        // -----------------------------------------------------------------
        // Configuração por tabela. MANTER EM SINCRONIA com $PERMITIDAS em
        // app/public/api_importar_banco_prod_171126.php e com $CFG em
        // app/public/api_exportar_banco_prod_171126.php.
        // -----------------------------------------------------------------
        $this->cfg = [
            'usuarios' => [
                'chave'         => ['email'],
                'ignorar'       => ['id','created_at','updated_at','last_activity','reset_token','reset_expires'],
                'excluir_envio' => ['id','reset_token','reset_expires'],
                'upsert'        => false,
            ],
            'contratos_rdci' => [
                'chave'         => ['instrumento','subtrecho'],
                'ignorar'       => ['id','created_at','updated_at'],
                'excluir_envio' => ['id'],
                'upsert'        => true,
            ],
            'tipos' => [
                'chave'         => ['nome'],
                'ignorar'       => ['id'],
                'excluir_envio' => ['id'],
                'upsert'        => true,
            ],
            'usuario_setor' => [
                'chave'         => ['usuario_id','setor_id'],
                'ignorar'       => [],
                'excluir_envio' => [],
                'upsert'        => false,
            ],
            'supra_dataset_16_base_controle_geo' => [
                'chave'         => ['fid'],
                'ignorar'       => ['id','criado_em'],
                'excluir_envio' => ['id','criado_em'],
                'upsert'        => false,
            ],
            'supra_dataset_36_todos' => [
                'chave'         => ['instrumento','lote'],
                'ignorar'       => ['id','atualizado_em'],
                'excluir_envio' => ['id','atualizado_em'],
                'upsert'        => true,
            ],
            'supra_dataset_38_todos' => [
                'chave'         => ['instrumento','lote'],
                'ignorar'       => ['id','created_at','updated_at'],
                'excluir_envio' => ['id','created_at','updated_at'],
                'upsert'        => true,
            ],
            'supra_dataset_39_meio' => [
                'chave'         => ['instrumento'],
                'ignorar'       => ['id','atualizado_em'],
                'excluir_envio' => ['id','atualizado_em'],
                'upsert'        => true,
            ],
            'supra_dataset_40_resumos' => [
                'chave'         => ['instrumento'],
                'ignorar'       => ['id','atualizado_em'],
                'excluir_envio' => ['id','atualizado_em'],
                'upsert'        => true,
            ],
            'supra_dataset_40_slides_atlas' => [
                'chave'         => ['instrumento','fid_geo'],
                'ignorar'       => ['id','criado_em'],
                'excluir_envio' => ['id','criado_em'],
                'upsert'        => true,
            ],
            'supra_log_importacao' => [
                'chave'         => ['id'],
                'ignorar'       => ['id'],
                'excluir_envio' => ['id'],
                'upsert'        => false,
            ],
            'analise_orc_estimativa' => [
                'chave'         => ['contrato','mes'],
                'ignorar'       => ['alterado_em'],
                'excluir_envio' => ['alterado_em'],
                'upsert'        => true,
            ],
            'analise_orc_planejado_analista' => [
                'chave'         => ['contrato','mes'],
                'ignorar'       => ['id','alterado_em'],
                'excluir_envio' => ['id','alterado_em'],
                'upsert'        => true,
            ],
            'analise_orc_preferencia' => [
                'chave'         => ['contrato'],
                'ignorar'       => ['alterado_em'],
                'excluir_envio' => ['alterado_em'],
                'upsert'        => true,
            ],
            'extracao_historico' => [
                'chave'         => ['id'],
                'ignorar'       => ['id'],
                'excluir_envio' => ['id'],
                'upsert'        => false,
            ],
            'siac_contratos_dados' => [
                'chave'         => ['contrato','importacao_id'],
                'ignorar'       => ['id','criado_em'],
                'excluir_envio' => ['id','criado_em'],
                'upsert'        => true,
            ],
            'siac_empenhos' => [
                'chave'         => ['contrato','numero_documento','importacao_id'],
                'ignorar'       => ['id','criado_em'],
                'excluir_envio' => ['id','criado_em'],
                'upsert'        => true,
            ],
            'siac_empenho_eventos' => [
                'chave'         => ['contrato','nota_empenho','data_evento','evento'],
                'ignorar'       => ['id','criado_em'],
                'excluir_envio' => ['id','criado_em'],
                'upsert'        => true,
            ],
            'siac_import_jobs' => [
                'chave'         => ['job_id'],
                'ignorar'       => ['atualizado_em','finalizado_em'],
                'excluir_envio' => ['atualizado_em','finalizado_em'],
                'upsert'        => true,
            ],
            'siac_medicoes' => [
                'chave'         => ['contrato','numero_medicao','importacao_id'],
                'ignorar'       => ['id','importado_em'],
                'excluir_envio' => ['id','importado_em'],
                'upsert'        => true,
            ],
            'supra_dataset_47_financeiro_orcamentario_atlas' => [
                'chave'         => ['contrato'],
                'ignorar'       => ['id','importado_em'],
                'excluir_envio' => ['id','importado_em'],
                'upsert'        => true,
            ],
            'supra_dataset_48_loa_janelas' => [
                'chave'         => ['uf','acao'],
                'ignorar'       => ['id','importado_em'],
                'excluir_envio' => ['id','importado_em'],
                'upsert'        => true,
            ],
            'rdci_notificacoes' => [
                'chave'         => ['contrato_id'],
                'ignorar'       => ['id'],
                'excluir_envio' => ['id'],
                'upsert'        => true,
            ],
        ];

        $acao     = $_POST['action'] ?? '';
        $msgs     = [];
        $resEnvio = null;

        try {
            switch ($acao) {
                case 'preview':
                    $this->fetchPreview();
                    @unlink($this->deltaFile);
                    $msgs[] = ['success', 'Prévia da produção atualizada.'];
                    break;

                case 'comparar':
                    $tabelas = $_POST['comparar'] ?? [];
                    $delta   = $this->montarDelta(is_array($tabelas) ? $tabelas : []);
                    file_put_contents($this->deltaFile, json_encode($delta, JSON_UNESCAPED_UNICODE));
                    if (empty($delta['tabelas'])) {
                        $msgs[] = ['warning', 'Nada pôde ser comparado. Verifique se as tabelas existem nos dois bancos e se têm chave (PK ou $CFG).'];
                    } else {
                        $msgs[] = ['success', 'Comparação pronta. Marque o que deseja enviar abaixo.'];
                    }
                    break;

                case 'enviar':
                    $resEnvio = $this->enviarSelecionados();
                    if (!empty($resEnvio['ok'])) {
                        @unlink($this->deltaFile);
                        $msgs[] = ['success', 'Envio concluído. Atualize a prévia para conferir.'];
                        try { $this->fetchPreview(); } catch (Exception $e) { /* ok */ }
                    } else {
                        $msgs[] = ['danger', 'Houve erro em pelo menos uma tabela. Veja detalhes.'];
                    }
                    break;

                case 'limpar':
                    @unlink($this->previewFile);
                    @unlink($this->deltaFile);
                    $msgs[] = ['info', 'Prévia e comparação removidas.'];
                    break;
            }
        } catch (Exception $e) {
            $msgs[] = ['danger', $e->getMessage()];
        }

        $preview    = $this->loadPreview();
        $comparacao = $this->buildComparison($preview);
        $delta      = $this->loadDelta();
        $cfg        = $this->cfg;

        require __DIR__ . '/../Views/comparar_bancos.php';
    }

    // ============================================================
    // HTTP
    // ============================================================
    private function httpGet($url, $token)
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['X-Sync-Token: ' . $token, 'Accept: application/json'],
            CURLOPT_ENCODING       => '',
            CURLOPT_TIMEOUT        => 600,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($resp === false) throw new Exception("Curl: $err");
        if ($code !== 200)   throw new Exception("HTTP $code — " . substr((string)$resp, 0, 300));
        return $resp;
    }

    private function postJson($url, $token, array $payload)
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($body === false) throw new Exception('Falha ao montar JSON.');
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Sync-Token: ' . $token],
            CURLOPT_TIMEOUT        => 180,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($resp === false) throw new Exception("Curl: $err");
        $j = json_decode($resp, true);
        if (!is_array($j)) throw new Exception("HTTP $code — resposta inválida: " . substr((string)$resp, 0, 300));
        if ($code !== 200 || empty($j['ok'])) {
            throw new Exception("HTTP $code — " . ($j['erro'] ?? substr((string)$resp, 0, 300)));
        }
        return $j;
    }

    // ============================================================
    // Prévia / delta em disco
    // ============================================================
    private function fetchPreview()
    {
        if (!defined('SYNC_URL') || !defined('SYNC_TOKEN')) {
            throw new Exception('Defina SYNC_URL e SYNC_TOKEN em app/public/sync_local.php.');
        }
        $json = $this->httpGet(SYNC_URL, SYNC_TOKEN);
        $d    = json_decode($json, true);
        if (!is_array($d) || empty($d['success'])) {
            throw new Exception('Resposta inválida da produção: ' . substr($json, 0, 300));
        }
        file_put_contents($this->previewFile, json_encode($d, JSON_UNESCAPED_UNICODE));
        return $d;
    }

    private function loadPreview()
    {
        if (!is_file($this->previewFile)) return null;
        $d = json_decode(file_get_contents($this->previewFile), true);
        return (is_array($d) && !empty($d['success'])) ? $d : null;
    }

    private function loadDelta()
    {
        if (!is_file($this->deltaFile)) return null;
        $d = json_decode(file_get_contents($this->deltaFile), true);
        return (is_array($d) && isset($d['tabelas'])) ? $d : null;
    }

    // ============================================================
    // Fallback: tabela fora do $CFG → usa PRIMARY KEY
    // ============================================================
    private function cfgTabela($t)
    {
        if (isset($this->cfg[$t])) return $this->cfg[$t];

        try { $pk = $this->chavePk($t); } catch (Exception $e) { $pk = []; }

        if (!$pk) {
            throw new Exception(
                "Tabela '$t' não está em \$CFG e não tem PRIMARY KEY. " .
                "Adicione-a em \$CFG (controller) e em \$PERMITIDAS (endpoint de produção)."
            );
        }

        return [
            'chave'         => $pk,
            'ignorar'       => ['created_at', 'updated_at'],
            'excluir_envio' => ['created_at', 'updated_at'],
            'upsert'        => true,
        ];
    }

    // ============================================================
    // Comparação tabela a tabela (nomes + contagens)
    // ============================================================
    private function buildComparison($preview)
    {
        $devTables = $this->pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        $devCounts = [];
        foreach ($devTables as $t) {
            try { $devCounts[$t] = (int)$this->pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(); }
            catch (Exception $e) { $devCounts[$t] = null; }
        }

        $prodTables = $preview ? array_keys($preview['tabelas']) : [];
        $prodCounts = [];
        if ($preview) {
            foreach ($preview['tabelas'] as $t => $info) {
                $prodCounts[$t] = (int)($info['total'] ?? 0);
            }
        }

        $all = array_values(array_unique(array_merge($devTables, $prodTables)));
        sort($all);

        $out = [];
        foreach ($all as $t) {
            $emDev  = in_array($t, $devTables, true);
            $emProd = in_array($t, $prodTables, true);
            $out[]  = [
                'tabela'         => $t,
                'em_dev'         => $emDev,
                'em_prod'        => $emProd,
                'dev_registros'  => $devCounts[$t]  ?? null,
                'prod_registros' => $prodCounts[$t] ?? null,
                'diferenca'      => ($devCounts[$t] ?? 0) - ($prodCounts[$t] ?? 0),
                'configurada'    => isset($this->cfg[$t]),
                'pode_enviar'    => $emDev && $emProd,
            ];
        }
        return $out;
    }

    // ============================================================
    // Delta: novos / diferentes por tabela
    // ============================================================
    private function montarDelta(array $tabelas)
    {
        $preview = $this->loadPreview();
        if (!$preview) throw new Exception('Busque a prévia da produção primeiro.');

        $out = [
            'gerado_em'      => date('Y-m-d H:i:s'),
            'prev_gerada_em' => $preview['gerado_em'] ?? '',
            'tabelas'        => [],
        ];

        foreach ($tabelas as $t) {
            if (!isset($preview['tabelas'][$t])) continue;
            try {
                $out['tabelas'][$t] = $this->compararTabela($t, $preview['tabelas'][$t], $this->cfgTabela($t));
            } catch (Exception $e) {
                $out['tabelas'][$t] = ['erro' => $e->getMessage()];
            }
        }
        return $out;
    }

    private function compararTabela($t, array $info, array $cfg)
    {
        $colsProd = array_column($info['colunas'] ?? [], 'nome');
        $colsDev  = $this->pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN);
        $comuns   = array_values(array_intersect($colsDev, $colsProd));
        foreach ($comuns as $c) {
            if (!preg_match('/^\w+$/', $c)) throw new Exception("Nome de coluna inválido: $c");
        }

        $chave = $cfg['chave'] ?? $this->chavePk($t);
        if (!$chave) throw new Exception('Tabela sem chave (nem PRIMARY KEY).');
        foreach ($chave as $c) {
            if (!in_array($c, $comuns, true)) throw new Exception("Coluna de chave '$c' não existe nos dois bancos.");
        }
        $ignorar = $cfg['ignorar'] ?? [];
        $cmp     = array_values(array_diff($comuns, $ignorar));

        $prodIdx = [];
        $prodDup = 0;
        foreach ($info['linhas'] ?? [] as $r) {
            $k = $this->chaveDe($r, $chave);
            if (isset($prodIdx[$k])) $prodDup++;
            $prodIdx[$k] = $r;
        }

        $devRows  = $this->pdo->query('SELECT `' . implode('`,`', $comuns) . "` FROM `$t`")
                              ->fetchAll(PDO::FETCH_ASSOC);
        $novos = []; $difs = []; $iguais = 0; $semChave = 0; $devDup = 0; $vistos = [];

        foreach ($devRows as $r) {
            if ($this->chaveVazia($r, $chave)) { $semChave++; continue; }
            $k = $this->chaveDe($r, $chave);
            if (isset($vistos[$k])) { $devDup++; continue; }
            $vistos[$k] = true;

            $rotulo = implode(' | ', array_map(function ($c) use ($r) { return (string)($r[$c] ?? ''); }, $chave));

            if (!isset($prodIdx[$k])) {
                $novos[] = ['rotulo' => $rotulo, 'row' => $r];
                unset($prodIdx[$k]);
                continue;
            }
            $p = $prodIdx[$k];
            $colsDif = [];
            foreach ($cmp as $c) {
                if ($this->normVal($r[$c] ?? null) !== $this->normVal($p[$c] ?? null)) $colsDif[] = $c;
            }
            if ($colsDif) {
                $pv = [];
                foreach ($colsDif as $c) $pv[$c] = $p[$c] ?? null;
                $difs[] = ['rotulo' => $rotulo, 'dev' => $r, 'cols' => $colsDif, 'prod' => $pv];
            } else {
                $iguais++;
            }
            unset($prodIdx[$k]);
        }

        return [
            'chave'         => $chave,
            'comuns'        => $comuns,
            'novos'         => $novos,
            'diferentes'    => $difs,
            'iguais'        => $iguais,
            'so_prod'       => count($prodIdx),
            'sem_chave_dev' => $semChave,
            'dup_dev'       => $devDup,
            'dup_prod'      => $prodDup,
            'cols_so_dev'   => array_values(array_diff($colsDev, $colsProd)),
            'cols_so_prod'  => array_values(array_diff($colsProd, $colsDev)),
        ];
    }

    // ============================================================
    // Envio — só as linhas marcadas
    // ============================================================
    private function enviarSelecionados()
    {
        if (!defined('SYNC_WRITE_URL') || !defined('SYNC_WRITE_TOKEN')) {
            throw new Exception('SYNC_WRITE_URL / SYNC_WRITE_TOKEN ausentes em sync_local.php.');
        }
        $delta = $this->loadDelta();
        if (!$delta) throw new Exception('Faça a comparação antes de enviar.');

        $sel = $_POST['enviar'] ?? [];
        if (!is_array($sel) || !$sel) throw new Exception('Nada marcado para envio.');

        $res  = ['ok' => true, 'tabelas' => []];
        $lote = $this->lote;

        foreach ($sel as $t => $escolhas) {
            if (!isset($delta['tabelas'][$t])) continue;
            $r = $delta['tabelas'][$t];
            if (isset($r['erro'])) continue;

            try { $cfg = $this->cfgTabela($t); }
            catch (Exception $e) {
                $res['tabelas'][$t] = ['enviadas' => 0, 'erro' => $e->getMessage()];
                $res['ok'] = false;
                continue;
            }

            $cols   = array_values(array_diff($r['comuns'], $cfg['excluir_envio']));
            $linhas = [];

            foreach ((array)$escolhas as $marc) {
                if (strpos($marc, 'novo:') === 0) {
                    $i = (int)substr($marc, 5);
                    if (isset($r['novos'][$i]['row'])) {
                        $row = $r['novos'][$i]['row'];
                        $linhas[] = array_map(function ($c) use ($row) { return $row[$c] ?? null; }, $cols);
                    }
                } elseif (strpos($marc, 'dif:') === 0) {
                    $i = (int)substr($marc, 4);
                    if (isset($r['diferentes'][$i]['dev'])) {
                        $row = $r['diferentes'][$i]['dev'];
                        $linhas[] = array_map(function ($c) use ($row) { return $row[$c] ?? null; }, $cols);
                    }
                }
            }
            if (!$linhas) { $res['tabelas'][$t] = ['enviadas' => 0]; continue; }

            // Sanidade: emoji de 4 bytes não cabe em utf8
            $erroEncoding = null;
            foreach ($linhas as $li => $l) {
                foreach ($l as $ci => $v) {
                    if ($this->temQuatroBytes($v)) {
                        $erroEncoding = "Caractere de 4 bytes em {$cols[$ci]}, linha " . ($li + 1);
                        break 2;
                    }
                }
            }
            if ($erroEncoding !== null) {
                $res['tabelas'][$t] = ['enviadas' => 0, 'erro' => $erroEncoding];
                $res['ok'] = false;
                continue;
            }

            $modo = !empty($cfg['upsert']) ? 'upsert' : 'inserir';
            $tot  = ['enviadas' => 0, 'inseridos' => 0, 'atualizados' => 0, 'ignorados' => 0, 'erro' => null];

            try {
                foreach (array_chunk($linhas, $lote) as $chunk) {
                    $j = $this->postJson(SYNC_WRITE_URL, SYNC_WRITE_TOKEN, [
                        'tabela'  => $t,
                        'modo'    => $modo,
                        'dry_run' => false,
                        'colunas' => $cols,
                        'linhas'  => $chunk,
                    ]);
                    $tot['enviadas']    += count($chunk);
                    $tot['inseridos']   += (int)($j['inseridos']   ?? 0);
                    $tot['atualizados'] += (int)($j['atualizados'] ?? 0);
                    $tot['ignorados']   += (int)($j['ignorados']   ?? 0);
                }
            } catch (Exception $e) {
                $tot['erro'] = $e->getMessage();
                $res['ok']   = false;
            }
            $res['tabelas'][$t] = $tot;
        }

        return $res;
    }

    // ============================================================
    // Utilidades de comparação
    // ============================================================
    private function normChave($v)
    {
        $v = mb_strtolower(rtrim((string)$v, ' '), 'UTF-8');
        return strtr($v, [
            'á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a',
            'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
            'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i',
            'ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o',
            'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n',
        ]);
    }

    private function chaveDe(array $row, array $cols)
    {
        $p = [];
        foreach ($cols as $c) $p[] = $this->normChave($row[$c] ?? '');
        return implode("\x1f", $p);
    }

    private function chaveVazia(array $row, array $cols)
    {
        foreach ($cols as $c) {
            if (!isset($row[$c]) || trim((string)$row[$c]) === '') return true;
        }
        return false;
    }

    private function normVal($v)
    {
        if ($v === null) return null;
        $s = (string)$v;
        if (is_numeric($s) && strpos($s, '.') !== false) $s = rtrim(rtrim($s, '0'), '.');
        return $s;
    }

    private function chavePk($t)
    {
        $rows = $this->pdo->query("SHOW KEYS FROM `$t` WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
        usort($rows, function ($a, $b) { return (int)$a['Seq_in_index'] - (int)$b['Seq_in_index']; });
        return array_column($rows, 'Column_name');
    }

    private function temQuatroBytes($v)
    {
        return $v !== null && preg_match('/[\x{10000}-\x{10FFFF}]/u', (string)$v) === 1;
    }
}