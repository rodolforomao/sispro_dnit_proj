<?php
// app/Views/banco_estrutura_ver.php
?>
<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($tabela) ?> - SISPRO</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        body { background: #f8f9fc; padding-top: 70px; }
        .card { border: none; border-radius: 16px; box-shadow: 0 8px 30px rgba(0,0,0,0.08); padding: 20px 25px; margin-bottom: 20px; background: #fff; }
        pre.ddl { background: #f8f9fc; padding: 15px; border-radius: 8px; font-size: 0.85rem; max-height: 400px; overflow: auto; }
    </style>
</head>
<body>
<?php include APP_PATH . '/Views/header.php'; ?>

<div class="container-fluid mt-4">
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <h2><i class="bi bi-table"></i> <?= htmlspecialchars($tabela) ?></h2>
        <a href="banco.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Voltar</a>
    </div>

    <div class="row">
        <div class="col-md-4">
            <div class="card">
                <h5><i class="bi bi-info-circle"></i> Info</h5>
                <table class="table table-sm">
                    <tr><th>Engine</th><td><?= htmlspecialchars(isset($info['engine']) ? $info['engine'] : '-') ?></td></tr>
                    <tr><th>Linhas (aprox.)</th><td><?= number_format((int)(isset($info['linhas']) ? $info['linhas'] : 0)) ?></td></tr>
                    <tr><th>Tamanho</th><td><?= round(((int)(isset($info['data_length']) ? $info['data_length'] : 0) + (int)(isset($info['index_length']) ? $info['index_length'] : 0)) / 1024, 1) ?> KB</td></tr>
                    <tr><th>Collation</th><td><?= htmlspecialchars(isset($info['collation']) ? $info['collation'] : '-') ?></td></tr>
                    <tr><th>Criada em</th><td><?= htmlspecialchars(isset($info['create_time']) ? $info['create_time'] : '-') ?></td></tr>
                </table>
            </div>
        </div>
        <div class="col-md-8">
            <div class="card">
                <h5><i class="bi bi-code-slash"></i> CREATE TABLE</h5>
                <pre class="ddl"><?= htmlspecialchars($createSql) ?></pre>
            </div>
        </div>
    </div>

    <div class="card">
        <h5><i class="bi bi-list-ul"></i> Colunas (<?= count($colunas) ?>)</h5>
        <div class="table-responsive">
            <table class="table table-sm table-hover">
                <thead>
                    <tr><th>#</th><th>Nome</th><th>Tipo</th><th>Null</th><th>Default</th><th>Key</th><th>Extra</th></tr>
                </thead>
                <tbody>
                <?php foreach ($colunas as $i => $c): ?>
                    <tr>
                        <td><?= $i + 1 ?></td>
                        <td><code><?= htmlspecialchars($c['coluna']) ?></code></td>
                        <td><code><?= htmlspecialchars($c['tipo']) ?></code></td>
                        <td><?= $c['nullable'] === 'YES' ? '✓' : '—' ?></td>
                        <td><?= $c['default_valor'] !== null ? htmlspecialchars($c['default_valor']) : '<em class="text-muted">NULL</em>' ?></td>
                        <td><?= htmlspecialchars($c['chave']) ?></td>
                        <td><?= htmlspecialchars($c['extra']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h5><i class="bi bi-eye"></i> Amostra (primeiras 20 linhas)</h5>
        <?php if ($erroAmostra): ?>
            <div class="alert alert-warning">Erro ao carregar amostra: <?= htmlspecialchars($erroAmostra) ?></div>
        <?php elseif (empty($amostra)): ?>
            <p class="text-muted">Tabela vazia.</p>
        <?php else: ?>
            <?php if (!empty($colunasOcultas)): ?>
                <div class="alert alert-warning small">
                    <i class="bi bi-shield-lock"></i>
                    Colunas ocultadas por segurança: <code><?= implode('</code>, <code>', array_map('htmlspecialchars', $colunasOcultas)) ?></code>
                </div>
            <?php endif; ?>
            <?php if (count($colunas) > 30): ?>
                <div class="alert alert-info small">
                    Mostrando as primeiras 30 colunas. <?= count($colunas) - 30 ?> não exibidas.
                </div>
            <?php endif; ?>
            <div class="table-responsive">
                <table class="table table-sm table-striped">
                    <thead>
                        <tr>
                            <?php foreach ($colunasNaAmostra as $cn): ?>
                                <th><?= htmlspecialchars($cn) ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($amostra as $row): ?>
                        <tr>
                            <?php foreach ($colunasNaAmostra as $cn): ?>
                                <?php
                                    $val = isset($row[$cn]) ? $row[$cn] : null;
                                    if ($val === null) {
                                        echo '<td><em class="text-muted">NULL</em></td>';
                                    } elseif ($val === '***') {
                                        echo '<td class="text-muted">***</td>';
                                    } else {
                                        echo '<td>' . htmlspecialchars((string)$val) . '</td>';
                                    }
                                ?>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>