<?php
// app/Models/ProcessoModel.php
// Compatível: PHP 7.0.32 / MySQL 5.5.49 (produção SISPRO)

// 🔥 Definição da classe LogModel diretamente neste arquivo
class LogModel {
    private $pdo;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    public function registrar($usuario_id, $usuario_nome, $acao, $tabela, $registro_id = null, $dados_anteriores = null, $dados_novos = null) {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $sql = "INSERT INTO logs_auditoria (usuario_id, usuario_nome, acao, tabela, registro_id, dados_anteriores, dados_novos, ip, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute([
            $usuario_id,
            $usuario_nome,
            $acao,
            $tabela,
            $registro_id,
            $dados_anteriores ? json_encode($dados_anteriores) : null,
            $dados_novos ? json_encode($dados_novos) : null,
            $ip,
            $user_agent
        ]);
    }
}

class ProcessoModel {
    private $pdo;
    private $logModel;

    // ✅ Constantes para contratos extras
    // PHP 7.0: sem `private const`, só `const` no nível da classe.
    const OFFSET_EXTRA  = 99000000;
    const TABELA_EXTRAS = 'supra_dataset_36_todos';

    public function __construct($pdo) {
        $this->pdo = $pdo;
        $this->logModel = new LogModel($pdo);
    }

    // ====================================================================
    // ✅ Métodos auxiliares de contratos extras
    // ====================================================================

    private function isContratoExtra($id) {
        return is_numeric($id) && (int)$id >= self::OFFSET_EXTRA;
    }

    private function getContratosExtras() {
        static $cache = null;
        if ($cache !== null) return $cache;
        try {
            $stmt = $this->pdo->query("
                SELECT id, instrumento AS numero, uf, br, nome_usual
                FROM " . self::TABELA_EXTRAS . "
                WHERE instrumento IS NOT NULL AND instrumento != ''
                ORDER BY instrumento
            ");
            $rows = $stmt->fetchAll() ?: [];

            $numerosRdci = $this->pdo->query("
                SELECT DISTINCT instrumento
                FROM contratos_rdci
                WHERE instrumento IS NOT NULL AND instrumento != ''
            ")->fetchAll(PDO::FETCH_COLUMN);

            $lookupRdci = [];
            foreach ($numerosRdci as $n) {
                $lookupRdci[strtoupper(trim($n))] = true;
            }

            $rows = array_filter($rows, function($r) use ($lookupRdci) {
                $key = strtoupper(trim($r['numero']));
                return !isset($lookupRdci[$key]);
            });
            $rows = array_values($rows);

            foreach ($rows as &$r) {
                $r['id'] = (int)$r['id'] + self::OFFSET_EXTRA;
            }
            unset($r);

            $cache = $rows;
        } catch (Exception $e) {
            $cache = [];
        }
        return $cache;
    }

    private function getNumeroContratoExtra($contrato_id) {
        if (empty($contrato_id) || !$this->isContratoExtra($contrato_id)) return null;
        foreach ($this->getContratosExtras() as $c) {
            if ((int)$c['id'] === (int)$contrato_id) return $c['numero'];
        }
        return null;
    }

    private function resolverInstrumentoPorContratoId($contratoId) {
        if (empty($contratoId)) return null;

        if ($this->isContratoExtra($contratoId)) {
            $idReal = (int)$contratoId - self::OFFSET_EXTRA;
            try {
                $stmt = $this->pdo->prepare("SELECT instrumento FROM " . self::TABELA_EXTRAS . " WHERE id = ?");
                $stmt->execute([$idReal]);
                $inst = $stmt->fetchColumn();
                return $inst !== false ? $inst : null;
            } catch (Exception $e) {
                return null;
            }
        }

        $stmt = $this->pdo->prepare("SELECT instrumento FROM contratos_rdci WHERE id = ?");
        $stmt->execute([$contratoId]);
        $inst = $stmt->fetchColumn();
        return $inst !== false ? $inst : null;
    }

    // ====================================================================
    // FIM dos métodos auxiliares
    // ====================================================================

    private function getNomeStatus($status_id) {
        if (empty($status_id)) return '';
        $stmt = $this->pdo->prepare("SELECT nome FROM status_processo WHERE id = ?");
        $stmt->execute([$status_id]);
        $nome = $stmt->fetchColumn();
        return $nome ? strtoupper(trim($nome)) : '';
    }

    private function normalizarDatasCondicionais(&$dados) {
        $statusNome = $this->getNomeStatus($dados['status_id'] ?? null);
        if ($statusNome !== 'REVISADO')  { $dados['data_revisao']    = null; }
        if ($statusNome !== 'ASSINADO')  { $dados['data_assinatura'] = null; }
    }

    private function hojeZerado() {
        $d = new DateTime();
        $d->setTime(0, 0, 0);
        return $d;
    }

    private function dataZerada($data) {
        $d = new DateTime($data);
        $d->setTime(0, 0, 0);
        return $d;
    }

    /**
     * Busca processos com paginação e filtros
     *
     * ✅ Correções acumuladas:
     *  1) Sentinela "-1" (equipe/responsavel) → força filtro vazio
     *  2) Filtro `contrato` por instrumento (RDCI) e por ID exato (extras)
     *  3) Filtro `status` independe de `assunto`
     *  4) Filtro `providencia` aplicado
     *  5) ✅ NOVO: `contrato_num` prioriza `contrato_extra_numero` (coluna nova),
     *     com fallback legado via offset — e o filtro de contrato extra cobre
     *     tanto a coluna nova quanto o offset antigo.
     */
    public function getDadosHome($filtros, $pagina = 1, $porPagina = 20) {
        $offset = ($pagina - 1) * $porPagina;

        // ✅ Sentinela "-1" = usuário removeu o default
        foreach (['equipe', 'responsavel'] as $k) {
            if (isset($_GET[$k]) && (string)$_GET[$k] === '-1') {
                $filtros[$k] = '';
            }
            if (isset($filtros[$k]) && (string)$filtros[$k] === '-1') {
                $filtros[$k] = '';
            }
        }

        $where = "WHERE 1=1";
        $params = [];

        if (!empty($filtros['equipe']) && (string)$filtros['equipe'] !== '-1') {
            $where .= " AND e.id = ?";
            $params[] = $filtros['equipe'];
        }
        if (!empty($filtros['responsavel']) && (string)$filtros['responsavel'] !== '-1') {
            $where .= " AND rp.id = ?";
            $params[] = $filtros['responsavel'];
        }

        // ============================================================
        // ✅ Filtro contrato: por instrumento (RDCI) e por ID exato (extras)
        //    Extras agora podem chegar como:
        //      - ID offsetado legado (p.contrato_id = id + 99000000), OU
        //      - contrato_extra_numero = instrumento (novo padrão)
        // ============================================================
        if (!empty($filtros['contrato']) && (string)$filtros['contrato'] !== '-1') {
            $contratoFiltroId = (int)$filtros['contrato'];
            $instrumento = $this->resolverInstrumentoPorContratoId($contratoFiltroId);

            if ($instrumento !== null && $instrumento !== '') {
                if ($this->isContratoExtra($contratoFiltroId)) {
                    $where .= " AND (
                        p.contrato_extra_numero = ?
                        OR p.contrato_id IN (
                            SELECT id + " . self::OFFSET_EXTRA . "
                            FROM " . self::TABELA_EXTRAS . "
                            WHERE instrumento = ?
                        )
                    )";
                    $params[] = $instrumento;
                    $params[] = $instrumento;
                } else {
                    $where .= " AND r.instrumento = ?";
                    $params[] = $instrumento;
                }
            } else {
                $where .= " AND 1=0";
            }
        }

        if (!empty($filtros['tipo']) && (string)$filtros['tipo'] !== '-1') {
            $where .= " AND t.id = ?";
            $params[] = $filtros['tipo'];
        }
        if (!empty($filtros['uf']) && $filtros['uf'] !== '-') {
            if ($filtros['uf'] === 'GO/DF') {
                $where .= " AND p.uf IN ('GO','DF')";
            } else {
                $where .= " AND p.uf = ?";
                $params[] = $filtros['uf'];
            }
        }
        if (!empty($filtros['br'])) {
            $where .= " AND p.br = ?";
            $params[] = $filtros['br'];
        }
        if (!empty($filtros['processo'])) {
            $where .= " AND p.numero_processo LIKE ?";
            $params[] = "%" . $filtros['processo'] . "%";
        }

        if (!empty($filtros['assunto'])) {
            $where .= " AND p.assunto LIKE ?";
            $params[] = "%" . $filtros['assunto'] . "%";
        }

        if (!empty($filtros['status']) && (string)$filtros['status'] !== '-1') {
            $where .= " AND s.id = ?";
            $params[] = $filtros['status'];
        } elseif (empty($filtros['assunto'])) {
            $where .= " AND (s.nome NOT IN ('Assinado', 'Concluído') OR s.nome IS NULL)";
        }

        if (!empty($filtros['providencia'])) {
            $where .= " AND p.providencia LIKE ?";
            $params[] = "%" . $filtros['providencia'] . "%";
        }

        $ordem = "p.prazo ASC";
        if (!empty($filtros['status']) && (string)$filtros['status'] !== '-1') {
            $stmtStatus = $this->pdo->prepare("SELECT nome FROM status_processo WHERE id = ?");
            $stmtStatus->execute([$filtros['status']]);
            $nomeStatus = $stmtStatus->fetchColumn();
            if (in_array($nomeStatus, ['Assinado', 'Concluído'])) {
                $ordem = "p.prazo DESC";
            }
        }
        $ordem = "CASE WHEN p.prazo IS NULL THEN 1 ELSE 0 END, " . $ordem;

        $sql = "SELECT p.*, 
                       r.instrumento AS contrato_num,
                       e.nome AS equipe_nome,
                       rp.nome AS responsavel_nome,
                       s.nome AS status_nome,
                       t.nome AS tipo_nome,
                       p.sei_criado_1
                FROM processos p
                LEFT JOIN contratos_rdci r ON p.contrato_id = r.id
                LEFT JOIN equipes e ON p.equipe_id = e.id
                LEFT JOIN responsaveis rp ON p.responsavel_id = rp.id
                LEFT JOIN status_processo s ON p.status_id = s.id
                LEFT JOIN tipos t ON p.tipo_id = t.id
                $where
                ORDER BY $ordem
                LIMIT " . intval($porPagina) . " OFFSET " . intval($offset);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $processos = $stmt->fetchAll();

        $sqlCount = "SELECT COUNT(*) 
                     FROM processos p
                     LEFT JOIN contratos_rdci r ON p.contrato_id = r.id
                     LEFT JOIN equipes e ON p.equipe_id = e.id
                     LEFT JOIN responsaveis rp ON p.responsavel_id = rp.id
                     LEFT JOIN status_processo s ON p.status_id = s.id
                     LEFT JOIN tipos t ON p.tipo_id = t.id
                     $where";
        $stmtCount = $this->pdo->prepare($sqlCount);
        $stmtCount->execute($params);
        $totalRegistros = (int) $stmtCount->fetchColumn();

        foreach ($processos as &$p) {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM comentarios WHERE processo_id = ?");
            $stmt->execute([$p['id']]);
            $p['total_comentarios'] = (int) $stmt->fetchColumn();

            // ✅ Preenche contrato_num a partir da coluna nova (extras),
            //    com fallback legado via offset em contrato_id.
            if (empty($p['contrato_num']) && !empty($p['contrato_extra_numero'])) {
                $p['contrato_num'] = $p['contrato_extra_numero'];
            }
            if (empty($p['contrato_num']) && !empty($p['contrato_id'])) {
                $extra = $this->getNumeroContratoExtra($p['contrato_id']);
                if ($extra) $p['contrato_num'] = $extra;
            }
        }
        unset($p);

        $totalProcessos  = count($processos);
        $contarFazer     = 0;
        $contarAtrasados = 0;

        $hoje = $this->hojeZerado();

        foreach ($processos as $p) {
            if (($p['status_nome'] ?? '') == 'Em elaboração') {
                $contarFazer++;
            }
            if (!empty($p['prazo']) && ($p['status_nome'] ?? '') != 'Assinado') {
                $prazo = $this->dataZerada($p['prazo']);
                if ($prazo < $hoje) {
                    $contarAtrasados++;
                }
            }
        }

        $equipes = $this->pdo->query("SELECT id, nome FROM equipes ORDER BY nome")->fetchAll();
        $responsaveis = $this->pdo->query("SELECT id, nome FROM responsaveis ORDER BY nome")->fetchAll();
        $statuses = $this->pdo->query("SELECT id, nome FROM status_processo ORDER BY nome")->fetchAll();

        $contratos = $this->pdo->query("
            SELECT MIN(id) AS id, instrumento AS numero 
            FROM contratos_rdci 
            WHERE instrumento IS NOT NULL AND instrumento != '' 
            GROUP BY instrumento 
            ORDER BY instrumento
        ")->fetchAll();

        $vistos = [];
        foreach ($contratos as $c) {
            $vistos[strtoupper(trim($c['numero']))] = true;
        }
        foreach ($this->getContratosExtras() as $e) {
            $key = strtoupper(trim($e['numero']));
            if (!isset($vistos[$key])) {
                $contratos[] = ['id' => $e['id'], 'numero' => $e['numero']];
                $vistos[$key] = true;
            }
        }

        $tipos = $this->pdo->query("SELECT id, nome FROM tipos ORDER BY nome")->fetchAll();
        $ufs = $this->pdo->query("SELECT DISTINCT uf FROM processos ORDER BY uf")->fetchAll(PDO::FETCH_COLUMN);
        $brs = $this->pdo->query("SELECT DISTINCT br FROM processos ORDER BY br")->fetchAll(PDO::FETCH_COLUMN);

        return [
            'processos'       => $processos,
            'equipes'         => $equipes,
            'responsaveis'    => $responsaveis,
            'statuses'        => $statuses,
            'contratos'       => $contratos,
            'tipos'           => $tipos,
            'ufs'             => $ufs,
            'brs'             => $brs,
            'totalProcessos'  => $totalRegistros,
            'contarFazer'     => $contarFazer,
            'contarAtrasados' => $contarAtrasados,
            'pagina'          => $pagina,
            'porPagina'       => $porPagina,
            'totalRegistros'  => $totalRegistros
        ];
    }

    public function getTodosContratos() {
        $sql = "SELECT MIN(id)              AS id,
                       instrumento          AS numero,
                       MAX(uf)              AS uf,
                       MAX(br)              AS br,
                       MAX(nome_usual)      AS nome_usual
                FROM contratos_rdci
                WHERE instrumento IS NOT NULL
                  AND instrumento != ''
                GROUP BY instrumento
                ORDER BY instrumento";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();
        $contratos = $stmt->fetchAll();

        return array_merge($contratos, $this->getContratosExtras());
    }

    private function getTodasBRs() {
        return [
            'BR-010', 'BR-020', 'BR-030', 'BR-040', 'BR-050', 'BR-060', 'BR-070', 'BR-080',
            'BR-101', 'BR-104', 'BR-110', 'BR-116', 'BR-120', 'BR-122', 'BR-135', 'BR-146',
            'BR-153', 'BR-154', 'BR-155', 'BR-156', 'BR-158', 'BR-163', 'BR-164', 'BR-174',
            'BR-210', 'BR-222', 'BR-226', 'BR-230', 'BR-232', 'BR-235', 'BR-242', 'BR-251',
            'BR-259', 'BR-262', 'BR-267', 'BR-272', 'BR-277', 'BR-280', 'BR-282', 'BR-285',
            'BR-290',
            'BR-304', 'BR-307', 'BR-316', 'BR-317', 'BR-319', 'BR-320', 'BR-324', 'BR-330',
            'BR-343', 'BR-349', 'BR-354', 'BR-356', 'BR-359', 'BR-364', 'BR-365', 'BR-367',
            'BR-369', 'BR-373', 'BR-376', 'BR-381', 'BR-383', 'BR-386', 'BR-392', 'BR-393',
            'BR-401', 'BR-402', 'BR-403', 'BR-404', 'BR-405', 'BR-406', 'BR-407', 'BR-408',
            'BR-409', 'BR-410', 'BR-411', 'BR-412', 'BR-413', 'BR-414', 'BR-415', 'BR-416',
            'BR-417', 'BR-418', 'BR-419', 'BR-420', 'BR-421', 'BR-422', 'BR-423', 'BR-424',
            'BR-425', 'BR-426', 'BR-427', 'BR-428', 'BR-429', 'BR-430', 'BR-431', 'BR-432',
            'BR-433', 'BR-434', 'BR-435', 'BR-436', 'BR-437', 'BR-438', 'BR-439', 'BR-440',
            'BR-441', 'BR-442', 'BR-443', 'BR-444', 'BR-445', 'BR-446', 'BR-447', 'BR-448',
            'BR-449', 'BR-450', 'BR-451', 'BR-452', 'BR-453', 'BR-454', 'BR-455', 'BR-456',
            'BR-457', 'BR-458', 'BR-459', 'BR-460', 'BR-461', 'BR-462', 'BR-463', 'BR-464',
            'BR-465', 'BR-466', 'BR-467', 'BR-468', 'BR-469', 'BR-470', 'BR-471', 'BR-472',
            'BR-473', 'BR-474', 'BR-475', 'BR-476', 'BR-477', 'BR-478', 'BR-479', 'BR-480',
            'BR-481', 'BR-482', 'BR-483', 'BR-484', 'BR-485', 'BR-486', 'BR-487', 'BR-488',
            'BR-489', 'BR-490', 'BR-491', 'BR-492', 'BR-493', 'BR-494', 'BR-495', 'BR-496',
            'BR-497', 'BR-498', 'BR-499'
        ];
    }

    public function getContratosPorUF($uf) {
        $where = '';
        $params = [];
        if (!empty($uf) && $uf !== '-') {
            // GO, DF e GO/DF são tratados como o mesmo grupo (o banco guarda GO e DF
            if ($uf === 'GO/DF' || $uf === 'GO' || $uf === 'DF') {
                $where = "AND uf IN ('GO','DF')";
            } else {
                $where = "AND uf = ?";
                $params[] = $uf;
            }
        }

        $sql = "SELECT MIN(id)              AS id,
                       instrumento          AS numero,
                       MAX(uf)              AS uf,
                       MAX(br)              AS br,
                       MAX(nome_usual)      AS nome_usual
                FROM contratos_rdci
                WHERE instrumento IS NOT NULL
                  AND instrumento != ''
                  $where
                GROUP BY instrumento
                ORDER BY instrumento";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $contratos = $stmt->fetchAll();

        $extras = $this->getContratosExtras();
        if (!empty($uf) && $uf !== '-') {
            if ($uf === 'GO/DF') {
                $extras = array_filter($extras, function ($c) {
                    return in_array($c['uf'], ['GO', 'DF']);
                });
            } else {
                $extras = array_filter($extras, function ($c) use ($uf) {
                    return $c['uf'] === $uf;
                });
            }
        }
        $contratos = array_merge($contratos, array_values($extras));

        $brs = $this->getTodasBRs();

        return ['contratos' => $contratos, 'brs' => $brs];
    }

    public function getDadosFormulario() {
        $equipes = $this->pdo->query("SELECT id, nome FROM equipes ORDER BY nome")->fetchAll();
        usort($equipes, function($a, $b) {
            $ordem = ['PROJETO', 'ASSESSORIA COAC', 'ASSESSORIA CGCONT'];
            $posA = array_search($a['nome'], $ordem);
            $posB = array_search($b['nome'], $ordem);
            if ($posA === false) $posA = 999;
            if ($posB === false) $posB = 999;
            return $posA - $posB;
        });

        $responsaveis = $this->pdo->query("SELECT id, nome FROM responsaveis WHERE nome NOT LIKE '%Thânia%'")->fetchAll();
        $ordemResp = ['Bruno', 'Gabrielle', 'Maria Júlia', 'Rafaela', 'Rebeca'];
        usort($responsaveis, function($a, $b) use ($ordemResp) {
            $posA = array_search($a['nome'], $ordemResp);
            $posB = array_search($b['nome'], $ordemResp);
            if ($posA === false) $posA = 999;
            if ($posB === false) $posB = 999;
            return $posA - $posB;
        });

        $tipos = $this->pdo->query("SELECT id, nome FROM tipos ORDER BY id")->fetchAll();
        $statuses = $this->pdo->query("SELECT id, nome FROM status_processo ORDER BY id")->fetchAll();

        $uf_lista = [
            '-', 'AC','AL','AM','AP','BA','CE','ES','GO/DF',
            'MA','MG','MS','MT','PA','PB','PE','PI',
            'PR','RJ','RN','RO','RR','RS','SC','SE','SP','TO'
        ];

        return [
            'equipes' => $equipes,
            'responsaveis' => $responsaveis,
            'tipos' => $tipos,
            'statuses' => $statuses,
            'uf_lista' => $uf_lista
        ];
    }

    private function calcularPrazo($tipo_id, $data_entrada) {
        if (empty($data_entrada)) {
            return null;
        }

        $stmt = $this->pdo->prepare("SELECT nome FROM tipos WHERE id = ?");
        $stmt->execute([$tipo_id]);
        $tipoNome = $stmt->fetchColumn();

        $dias = 8;
        if (strtoupper($tipoNome) === 'PAAR') {
            $dias = 30;
        }

        $data = new DateTime($data_entrada);
        $data->modify("+$dias days");
        return $data->format('Y-m-d');
    }

    /**
     * Salva um novo processo.
     * ✅ Contratos extras são gravados em `contrato_extra_numero` (string) e
     *    `contrato_id` fica NULL (protege a FK processos_ibfk_1).
     */
    public function salvarProcesso($dados) {
        $numero_processo = trim($dados['numero_processo'] ?? '');
        if (empty($numero_processo)) {
            throw new Exception("Número do processo é obrigatório.");
        }

        $this->normalizarDatasCondicionais($dados);

        $prazo = !empty($dados['prazo']) ? $dados['prazo'] : $this->calcularPrazo($dados['tipo_id'] ?? null, $dados['data_entrada'] ?? null);

        $contrato_id = $dados['contrato_id'] ?? '';
        $uf = $dados['uf'] ?? '';
        $br = $dados['br'] ?? '';
        $contrato_id_db = ($contrato_id === '-' || $contrato_id === '') ? null : $contrato_id;
        $contrato_extra_numero = null;

        if (!empty($contrato_id_db)) {
            if ($this->isContratoExtra($contrato_id_db)) {
                // Extra: grava número na coluna dedicada e zera contrato_id
                $idReal = (int)$contrato_id_db - self::OFFSET_EXTRA;
                $stmt = $this->pdo->prepare("SELECT uf, br, instrumento FROM " . self::TABELA_EXTRAS . " WHERE id = ?");
                $stmt->execute([$idReal]);
                $contrato = $stmt->fetch();
                if ($contrato) {
                    if (!empty($contrato['uf'])) {
                        $uf = $contrato['uf'];
                        $br = $contrato['br'];
                    }
                    $contrato_extra_numero = $contrato['instrumento'];
                }
                $contrato_id_db = null; // protege a FK
            } else {
                // RDCI normal
                $stmt = $this->pdo->prepare("SELECT uf, br FROM contratos_rdci WHERE id = ?");
                $stmt->execute([$contrato_id_db]);
                $contrato = $stmt->fetch();
                if ($contrato && !empty($contrato['uf'])) {
                $ufContrato = $contrato['uf'];
                // GO e DF são guardados individualmente em contratos_rdci.uf,
                // mas o processo guarda o agrupamento 'GO/DF' (que é o valor da UI).
                if ($ufContrato === 'GO' || $ufContrato === 'DF') $ufContrato = 'GO/DF';
                $uf = $ufContrato;
                $br = $contrato['br'];
            }
            }
        }

        $cadastrado_sima = isset($dados['cadastrado_sima']) && $dados['cadastrado_sima'] == 1 ? 1 : 0;

        $usuario_id = $_SESSION['usuario_id'] ?? null;
        $usuario_nome = $_SESSION['usuario_nome'] ?? 'Sistema';
        if ($usuario_id) {
            $logDados = [
                'numero_processo'        => $numero_processo,
                'assunto'                => $dados['assunto'] ?? '',
                'equipe_id'              => $dados['equipe_id'] ?? null,
                'responsavel_id'         => $dados['responsavel_id'] ?? null,
                'status_id'              => $dados['status_id'] ?? null,
                'tipo_id'                => $dados['tipo_id'] ?? null,
                'data_entrada'           => $dados['data_entrada'] ?? null,
                'prazo'                  => $prazo,
                'contrato_id'            => $contrato_id_db,
                'contrato_extra_numero'  => $contrato_extra_numero,
                'uf'                     => $uf,
                'br'                     => $br,
                'cadastrado_sima'        => $cadastrado_sima,
                'providencia'            => $dados['providencia'] ?? '',
                'observacoes'            => $dados['observacoes'] ?? '',
                'sei_recebido'           => $dados['sei_recebido'] ?? '',
                'sei_criado_1'           => $dados['sei_criado_1'] ?? '',
                'sei_criado_2'           => $dados['sei_criado_2'] ?? '',
                'sei_criado_3'           => $dados['sei_criado_3'] ?? '',
                'tem_prazo'              => isset($dados['tem_prazo']) ? 1 : 0,
                'data_revisao'           => $dados['data_revisao'] ?? null,
                'data_assinatura'        => $dados['data_assinatura'] ?? null,
            ];
            $this->logModel->registrar(
                $usuario_id,
                $usuario_nome,
                'inserir',
                'processos',
                null,
                null,
                $logDados
            );
        }

        $sql = "INSERT INTO processos (contrato_id, contrato_extra_numero, numero_processo, assunto, equipe_id, responsavel_id, status_id, tipo_id, data_entrada, prazo, data_revisao, data_assinatura, sei_recebido, sei_criado_1, sei_criado_2, sei_criado_3, tem_prazo, cadastrado_sima, providencia, observacoes, uf, br, criado_por) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $contrato_id_db,
            $contrato_extra_numero,
            $numero_processo,
            $dados['assunto'] ?? '',
            $dados['equipe_id'] ?: null,
            $dados['responsavel_id'] ?: null,
            $dados['status_id'] ?: null,
            $dados['tipo_id'] ?: null,
            $dados['data_entrada'],
            $prazo,
            $dados['data_revisao'] ?: null,
            $dados['data_assinatura'] ?: null,
            $dados['sei_recebido'] ?? '',
            $dados['sei_criado_1'] ?? '',
            $dados['sei_criado_2'] ?? '',
            $dados['sei_criado_3'] ?? '',
            isset($dados['tem_prazo']) ? 1 : 0,
            $cadastrado_sima,
            $dados['providencia'] ?? '',
            $dados['observacoes'] ?? '',
            $uf,
            $br,
            $_SESSION['usuario_id']
        ]);
    }

    /**
     * Atualiza processo existente.
     * ✅ Mesmo tratamento de extras do salvarProcesso().
     */
    public function atualizarProcesso($id, $dados) {
        $numero_processo = trim($dados['numero_processo'] ?? '');
        if (empty($numero_processo)) {
            throw new Exception("Número do processo é obrigatório.");
        }

        $dadosAntigos = $this->getProcessoPorId($id);
        if (!$dadosAntigos) {
            throw new Exception("Processo não encontrado.");
        }

        $this->normalizarDatasCondicionais($dados);

        $prazo = !empty($dados['prazo']) ? $dados['prazo'] : $this->calcularPrazo($dados['tipo_id'] ?? null, $dados['data_entrada'] ?? null);

        $contrato_id = $dados['contrato_id'] ?? '';
        $uf = $dados['uf'] ?? '';
        $br = $dados['br'] ?? '';
        $contrato_id_db = ($contrato_id === '-' || $contrato_id === '') ? null : $contrato_id;
        $contrato_extra_numero = null;

        if (!empty($contrato_id_db)) {
            if ($this->isContratoExtra($contrato_id_db)) {
                $idReal = (int)$contrato_id_db - self::OFFSET_EXTRA;
                $stmt = $this->pdo->prepare("SELECT uf, br, instrumento FROM " . self::TABELA_EXTRAS . " WHERE id = ?");
                $stmt->execute([$idReal]);
                $contrato = $stmt->fetch();
                if ($contrato) {
                    if (!empty($contrato['uf'])) {
                        $uf = $contrato['uf'];
                        $br = $contrato['br'];
                    }
                    $contrato_extra_numero = $contrato['instrumento'];
                }
                $contrato_id_db = null;
            } else {
                $stmt = $this->pdo->prepare("SELECT uf, br FROM contratos_rdci WHERE id = ?");
                $stmt->execute([$contrato_id_db]);
                $contrato = $stmt->fetch();
                if ($contrato && !empty($contrato['uf'])) {
                    $uf = $contrato['uf'];
                    $br = $contrato['br'];
                }
            }
        }

        $cadastrado_sima = isset($dados['cadastrado_sima']) && $dados['cadastrado_sima'] == 1 ? 1 : 0;

        $usuario_id = $_SESSION['usuario_id'] ?? null;
        $usuario_nome = $_SESSION['usuario_nome'] ?? 'Sistema';
        if ($usuario_id) {
            $logDadosNovos = [
                'numero_processo'        => $numero_processo,
                'assunto'                => $dados['assunto'] ?? '',
                'equipe_id'              => $dados['equipe_id'] ?? null,
                'responsavel_id'         => $dados['responsavel_id'] ?? null,
                'status_id'              => $dados['status_id'] ?? null,
                'tipo_id'                => $dados['tipo_id'] ?? null,
                'data_entrada'           => $dados['data_entrada'] ?? null,
                'prazo'                  => $prazo,
                'contrato_id'            => $contrato_id_db,
                'contrato_extra_numero'  => $contrato_extra_numero,
                'uf'                     => $uf,
                'br'                     => $br,
                'cadastrado_sima'        => $cadastrado_sima,
                'providencia'            => $dados['providencia'] ?? '',
                'observacoes'            => $dados['observacoes'] ?? '',
                'sei_recebido'           => $dados['sei_recebido'] ?? '',
                'sei_criado_1'           => $dados['sei_criado_1'] ?? '',
                'sei_criado_2'           => $dados['sei_criado_2'] ?? '',
                'sei_criado_3'           => $dados['sei_criado_3'] ?? '',
                'tem_prazo'              => isset($dados['tem_prazo']) ? 1 : 0,
                'data_revisao'           => $dados['data_revisao'] ?? null,
                'data_assinatura'        => $dados['data_assinatura'] ?? null,
            ];
            $this->logModel->registrar(
                $usuario_id,
                $usuario_nome,
                'atualizar',
                'processos',
                $id,
                $dadosAntigos,
                $logDadosNovos
            );
        }

        $sql = "UPDATE processos SET contrato_id = ?, contrato_extra_numero = ?, numero_processo = ?, assunto = ?, equipe_id = ?, responsavel_id = ?, status_id = ?, tipo_id = ?, data_entrada = ?, prazo = ?, data_revisao = ?, data_assinatura = ?, sei_recebido = ?, sei_criado_1 = ?, sei_criado_2 = ?, sei_criado_3 = ?, tem_prazo = ?, cadastrado_sima = ?, providencia = ?, observacoes = ?, uf = ?, br = ? WHERE id = ?";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $contrato_id_db,
            $contrato_extra_numero,
            $numero_processo,
            $dados['assunto'] ?? '',
            $dados['equipe_id'] ?: null,
            $dados['responsavel_id'] ?: null,
            $dados['status_id'] ?: null,
            $dados['tipo_id'] ?: null,
            $dados['data_entrada'],
            $prazo,
            $dados['data_revisao'] ?: null,
            $dados['data_assinatura'] ?: null,
            $dados['sei_recebido'] ?? '',
            $dados['sei_criado_1'] ?? '',
            $dados['sei_criado_2'] ?? '',
            $dados['sei_criado_3'] ?? '',
            isset($dados['tem_prazo']) ? 1 : 0,
            $cadastrado_sima,
            $dados['providencia'] ?? '',
            $dados['observacoes'] ?? '',
            $uf,
            $br,
            $id
        ]);
    }

    public function getProcessoCompleto($id) {
        $sql = "SELECT p.*, 
                       r.instrumento AS contrato_num, 
                       e.nome AS equipe_nome, 
                       rp.nome AS responsavel_nome, 
                       s.nome AS status_nome, 
                       t.nome AS tipo_nome 
                FROM processos p 
                LEFT JOIN contratos_rdci r ON p.contrato_id = r.id 
                LEFT JOIN equipes e ON p.equipe_id = e.id 
                LEFT JOIN responsaveis rp ON p.responsavel_id = rp.id 
                LEFT JOIN status_processo s ON p.status_id = s.id 
                LEFT JOIN tipos t ON p.tipo_id = t.id 
                WHERE p.id = ?";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if ($row && empty($row['contrato_num']) && !empty($row['contrato_extra_numero'])) {
            $row['contrato_num'] = $row['contrato_extra_numero'];
        }
        if ($row && empty($row['contrato_num']) && !empty($row['contrato_id'])) {
            $extra = $this->getNumeroContratoExtra($row['contrato_id']);
            if ($extra) $row['contrato_num'] = $extra;
        }
        return $row;
    }

    public function getProcessoPorId($id) {
        $stmt = $this->pdo->prepare("SELECT * FROM processos WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    public function getComentarios($processoId) {
        $stmt = $this->pdo->prepare("SELECT c.*, u.nome as usuario_nome FROM comentarios c LEFT JOIN usuarios u ON c.usuario_id = u.id WHERE c.processo_id = ? ORDER BY c.created_at DESC");
        $stmt->execute([$processoId]);
        return $stmt->fetchAll();
    }

    public function excluirProcesso($id) {
        $check = $this->pdo->prepare("SELECT id FROM processos WHERE id = ?");
        $check->execute([$id]);
        if ($check->fetch()) {
            $usuario_id = $_SESSION['usuario_id'] ?? null;
            $usuario_nome = $_SESSION['usuario_nome'] ?? 'Sistema';
            if ($usuario_id) {
                $dados = $this->getProcessoPorId($id);
                $this->logModel->registrar(
                    $usuario_id,
                    $usuario_nome,
                    'excluir',
                    'processos',
                    $id,
                    $dados,
                    null
                );
            }
            $stmt = $this->pdo->prepare("DELETE FROM processos WHERE id = ?");
            $stmt->execute([$id]);
        }
    }

    public function getContratoInfo($contrato_id) {
        $stmt = $this->pdo->prepare("SELECT * FROM contratos_rdci WHERE id = ?");
        $stmt->execute([$contrato_id]);
        $row = $stmt->fetch();
        if ($row) return $row;

        if ($this->isContratoExtra($contrato_id)) {
            $idReal = (int)$contrato_id - self::OFFSET_EXTRA;
            try {
                $stmt = $this->pdo->prepare("SELECT * FROM " . self::TABELA_EXTRAS . " WHERE id = ?");
                $stmt->execute([$idReal]);
                $res = $stmt->fetch();
                if ($res) {
                    $res['id'] = $contrato_id;
                    return $res;
                }
            } catch (Exception $e) {
                return null;
            }
        }
        return null;
    }
}