<?php
// app/Views/banco_estrutura.php
?>
<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Banco de Dados - SISPRO</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        body { background: #f8f9fc; padding-top: 70px; }
        .card { border: none; border-radius: 16px; box-shadow: 0 8px 30px rgba(0,0,0,0.08); padding: 20px 25px; margin-bottom: 20px; background: #fff; }
        .tabela-nome { font-family: monospace; font-weight: 600; color: #004a8f; text-decoration: none; }
        .tabela-nome:hover { text-decoration: underline; }
    </style>
</head>
<body>
<?php include APP_PATH . '/Views/header.php'; ?>

<div class="container-fluid mt-4">
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <h2><i class="bi bi-database"></i> Banco de Dados</h2>
        <div class="d-flex gap-2 flex-wrap">
            <a href="banco.php?action=criar" class="btn btn-success"><i class="bi bi-plus-circle"></i> Nova Tabela</a>
            <a href="banco.php?action=exportar" class="btn btn-primary"><i class="bi bi-download"></i> Exportar Estrutura</a>
            <button type="button" class="btn btn-info text-white" data-bs-toggle="modal" data-bs-target="#modalDiff">
                <i class="bi bi-arrow-left-right"></i> Comparar com Dev
            </button>
            <a href="admin" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Voltar</a>
        </div>
    </div>

    <div class="alert alert-info">
        <i class="bi bi-info-circle"></i>
        <strong><?= $totalTabelas ?></strong> tabelas ·
        <strong><?= number_format($totalLinhas) ?></strong> linhas (aprox.) ·
        <strong><?= round($totalBytes / 1024 / 1024, 2) ?></strong> MB
        <br><small class="text-muted">
            Página somente leitura. Para alterar o banco, use o <a href="importador_sql">Importador SQL</a>.
        </small>
    </div>

    <div class="card">
        <h5><i class="bi bi-list-ul"></i> Tabelas</h5>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Tabela</th>
                        <th class="text-end">Linhas</th>
                        <th class="text-end">Tamanho</th>
                        <th>Engine</th>
                        <th class="text-end">Ações</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($tabelas as $t): ?>
                    <?php
                        $bytes = (int)$t['data_length'] + (int)$t['index_length'];
                        $linhas = (int)$t['linhas'];
                        $tam = $bytes < 1024 ? $bytes . ' B' :
                              ($bytes < 1024 * 1024 ? round($bytes / 1024, 1) . ' KB' :
                              round($bytes / 1024 / 1024, 2) . ' MB');
                    ?>
                    <tr>
                        <td>
                            <a href="banco.php?action=ver&tabela=<?= urlencode($t['tabela']) ?>" class="tabela-nome">
                                <?= htmlspecialchars($t['tabela']) ?>
                            </a>
                        </td>
                        <td class="text-end"><?= number_format($linhas) ?></td>
                        <td class="text-end"><?= $tam ?></td>
                        <td><?= htmlspecialchars(isset($t['engine']) ? $t['engine'] : '-') ?></td>
                        <td class="text-end">
                            <a href="banco.php?action=ver&tabela=<?= urlencode($t['tabela']) ?>" class="btn btn-sm btn-outline-primary">
                                <i class="bi bi-eye"></i>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($tabelas)): ?>
                    <tr><td colspan="5" class="text-center text-muted">Nenhuma tabela encontrada.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="modal fade" id="modalDiff" tabindex="-1">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5><i class="bi bi-arrow-left-right"></i> Comparar com arquivo de dev</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>Suba o arquivo <code>.sql</code> gerado no ambiente de desenvolvimento (botão "Exportar Estrutura" de dev).</p>
                <form id="formDiff" enctype="multipart/form-data">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <div class="mb-3">
                        <input type="file" name="arquivo" class="form-control" accept=".sql" required>
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Comparar</button>
                </form>
                <div id="diffResultado" class="mt-3"></div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function() {
    var formDiff = document.getElementById('formDiff');
    formDiff.addEventListener('submit', function(e) {
        e.preventDefault();
        var fd = new FormData(formDiff);
        document.getElementById('diffResultado').innerHTML = '<p class="text-muted">Analisando...</p>';
        fetch('banco.php?action=diff', { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(data) { mostrarDiff(data); })
            .catch(function(err) {
                document.getElementById('diffResultado').innerHTML = '<div class="alert alert-danger">Erro: ' + escapar(err.message) + '</div>';
            });
    });

    function mostrarDiff(data) {
        var el = document.getElementById('diffResultado');
        if (!data.ok) {
            el.innerHTML = '<div class="alert alert-danger">' + escapar(data.erro || 'Erro') + '</div>';
            return;
        }
        var r = data.resumo;
        var d = data.diferencas;
        var html = '';

        if (r.tabelas_so_em_dev === 0 && r.colunas_so_em_dev === 0) {
            html += '<div class="alert alert-success"><i class="bi bi-check-circle"></i> <strong>Prod tem tudo que dev tem.</strong> Nada a fazer.</div>';
        } else {
            html += '<div class="alert alert-warning"><i class="bi bi-exclamation-triangle"></i> <strong>Diferenças:</strong> '
                 + r.tabelas_so_em_dev + ' tabelas e ' + r.colunas_so_em_dev + ' colunas em dev mas não em prod.</div>';
        }

        if (d.tabelas_so_em_dev.length) {
            html += '<h6>⚠️ Tabelas em DEV mas NÃO em PROD:</h6><ul>';
            for (var i = 0; i < d.tabelas_so_em_dev.length; i++) {
                html += '<li><code>' + escapar(d.tabelas_so_em_dev[i]) + '</code></li>';
            }
            html += '</ul>';
        }

        if (Object.keys(d.colunas_so_em_dev).length) {
            html += '<h6>⚠️ Colunas em DEV mas NÃO em PROD:</h6>';
            for (var t in d.colunas_so_em_dev) {
                html += '<div><strong>' + escapar(t) + ':</strong> <code>' + d.colunas_so_em_dev[t].map(escapar).join('</code>, <code>') + '</code></div>';
            }
        }

        if (d.tabelas_so_em_prod.length || Object.keys(d.colunas_so_em_prod).length) {
            html += '<hr><h6 class="text-muted">ℹ️ Em PROD mas NÃO em DEV (dev desatualizado?):</h6>';
            if (d.tabelas_so_em_prod.length) {
                html += '<div><strong>Tabelas:</strong> ' + d.tabelas_so_em_prod.map(escapar).join(', ') + '</div>';
            }
            for (var t2 in d.colunas_so_em_prod) {
                html += '<div><strong>' + escapar(t2) + ':</strong> <code>' + d.colunas_so_em_prod[t2].map(escapar).join('</code>, <code>') + '</code></div>';
            }
        }

        html += '<hr><p class="text-muted small">' + r.tabelas_iguais + ' tabelas idênticas</p>';
        el.innerHTML = html;
    }

    function escapar(s) { var d = document.createElement('div'); d.textContent = s || ''; return d.innerHTML; }
})();
</script>
</body>
</html>