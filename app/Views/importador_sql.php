<?php
// app/Views/importador_sql.php
?>
<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Importador SQL - SISPRO</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        body { background: #f8f9fc; padding-top: 70px; }
        .card { border: none; border-radius: 16px; box-shadow: 0 8px 30px rgba(0,0,0,0.08); padding: 20px 25px; margin-bottom: 20px; background: #fff; }
        .validacao-ok { color: #198754; }
        .validacao-erro { color: #dc3545; font-weight: 600; }
        .tabela-afetada { display: inline-block; background: #e9ecef; padding: 3px 10px; border-radius: 12px; font-size: 0.85rem; margin: 2px; }
        .stmt-preview { font-family: monospace; font-size: 0.85rem; color: #6c757d; word-break: break-all; }
    </style>
</head>
<body>
<?php include APP_PATH . '/Views/header.php'; ?>

<div class="container-fluid mt-4">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <h2><i class="bi bi-upload"></i> Importador SQL</h2>
        <a href="admin" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Voltar</a>
    </div>

    <div class="card">
        <h5><i class="bi bi-file-earmark-code"></i> Enviar arquivo .sql</h5>
        <p class="text-muted small">
            Aceita apenas SQL compatível com MySQL 5.5. Comandos bloqueados: DROP/TRUNCATE livre,
            UPDATE/DELETE sem WHERE, procedures, triggers, grants.<br>
            <strong>Backup automático</strong> das tabelas existentes é feito antes de executar.
        </p>
        <form id="formUpload" enctype="multipart/form-data">
            <div class="row g-2">
                <div class="col-md-9">
                    <input type="file" name="arquivo" id="arquivo" accept=".sql" class="form-control" required>
                </div>
                <div class="col-md-3">
                    <button type="submit" class="btn btn-primary w-100"><i class="bi bi-search"></i> Analisar</button>
                </div>
            </div>
        </form>
    </div>

    <div class="card d-none" id="cardPreview">
        <h5><i class="bi bi-list-check"></i> Preview</h5>
        <div id="previewResumo"></div>
        <div id="previewValidacoes" class="mt-3"></div>
        <div class="mt-3">
            <button type="button" id="btnExecutar" class="btn btn-success d-none">
                <i class="bi bi-check-circle"></i> Executar importação
            </button>
            <button type="button" id="btnCancelar" class="btn btn-secondary">
                <i class="bi bi-x-circle"></i> Cancelar
            </button>
        </div>
    </div>

    <div class="card d-none" id="cardResultado">
        <h5><i class="bi bi-info-circle"></i> Resultado</h5>
        <div id="resultadoConteudo"></div>
    </div>

    <div class="card">
        <h5><i class="bi bi-clock-history"></i> Histórico de importações</h5>
        <?php if (empty($historico)): ?>
            <p class="text-muted">Nenhuma importação ainda.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>#</th><th>Data</th><th>Usuário</th><th>Arquivo</th>
                        <th>Statements</th><th>Linhas</th><th>Status</th><th>Ações</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($historico as $h): ?>
                    <?php
                        $cls = $h['status'] === 'sucesso' ? 'bg-success' : ($h['status'] === 'erro' ? 'bg-danger' : 'bg-warning text-dark');
                    ?>
                    <tr>
                        <td><?= (int)$h['id'] ?></td>
                        <td><?= htmlspecialchars(date('d/m/Y H:i', strtotime($h['iniciado_em']))) ?></td>
                        <td><?= htmlspecialchars($h['usuario_nome'] ?? '') ?></td>
                        <td><?= htmlspecialchars($h['nome_arquivo'] ?? '') ?></td>
                        <td><?= (int)$h['statements_executados'] ?> / <?= (int)$h['total_statements'] ?></td>
                        <td><?= (int)$h['linhas_afetadas'] ?></td>
                        <td><span class="badge <?= $cls ?>"><?= htmlspecialchars($h['status'] ?? '') ?></span></td>
                        <td>
                            <?php if (!empty($h['erro'])): ?>
                                <button type="button" class="btn btn-sm btn-outline-danger btnVerErro"
                                        data-erro="<?= htmlspecialchars($h['erro']) ?>">
                                    <i class="bi bi-exclamation-triangle"></i>
                                </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Modal erro histórico -->
<div class="modal fade" id="modalErro" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header"><h5>Erro</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body"><pre id="modalErroTexto" style="white-space:pre-wrap; word-break:break-all;"></pre></div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function() {
    var tokenAtual = null;

    var form = document.getElementById('formUpload');
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        var fd = new FormData(form);
        document.getElementById('cardPreview').classList.add('d-none');
        document.getElementById('cardResultado').classList.add('d-none');
        fetch('importador_sql?action=preview', { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(data) { mostrarPreview(data); })
            .catch(function(err) { alert('Erro de comunicação: ' + err.message); });
    });

    function mostrarPreview(data) {
        var card = document.getElementById('cardPreview');
        card.classList.remove('d-none');
        var resumo = document.getElementById('previewResumo');
        var valid = document.getElementById('previewValidacoes');
        var btnExec = document.getElementById('btnExecutar');

        if (!data.ok && !data.total_statements) {
            resumo.innerHTML = '<div class="alert alert-danger">' + escapar(data.erro || 'Erro desconhecido') + '</div>';
            valid.innerHTML = '';
            btnExec.classList.add('d-none');
            return;
        }

        var html = '';
        if (data.ok) {
            html += '<div class="alert alert-success"><i class="bi bi-check-circle"></i> <strong>Arquivo válido.</strong> Pronto para executar.</div>';
        } else {
            html += '<div class="alert alert-danger"><i class="bi bi-exclamation-triangle"></i> <strong>Não pode executar:</strong> ' + escapar(data.erro) + '</div>';
        }
        html += '<p><strong>Arquivo:</strong> ' + escapar(data.arquivo) + ' (' + formatarBytes(data.tamanho) + ')</p>';
        html += '<p><strong>Hash SHA-256:</strong> <code>' + escapar(data.hash) + '</code></p>';
        html += '<p><strong>Total de statements:</strong> ' + data.total_statements + '</p>';
        html += '<p><strong>Tipos:</strong> ' +
                'criar=' + data.contagem.criar +
                ', alterar=' + data.contagem.alterar +
                ', inserir=' + data.contagem.inserir +
                ', atualizar=' + data.contagem.atualizar +
                ', apagar=' + data.contagem.apagar +
                ', outros=' + data.contagem.outros + '</p>';
        if (data.tabelas_afetadas && data.tabelas_afetadas.length) {
            html += '<p><strong>Tabelas afetadas (serão backupeadas):</strong> ';
            for (var i = 0; i < data.tabelas_afetadas.length; i++) {
                html += '<span class="tabela-afetada">' + escapar(data.tabelas_afetadas[i]) + '</span>';
            }
            html += '</p>';
        }
        resumo.innerHTML = html;

        // Validações individuais
        var vh = '<details><summary>Ver statements individuais (' + data.validacoes.length + ')</summary><div class="mt-2">';
        for (var j = 0; j < data.validacoes.length; j++) {
            var v = data.validacoes[j];
            var icone = v.ok ? '<span class="validacao-ok"><i class="bi bi-check-circle"></i></span>' : '<span class="validacao-erro"><i class="bi bi-x-circle"></i> ' + escapar(v.erro) + '</span>';
            vh += '<div class="mb-1"><small>[' + (v.index + 1) + '] ' + icone + ' <code>' + escapar(v.tipo) + '</code>' +
                  (v.tabela ? ' → <strong>' + escapar(v.tabela) + '</strong>' : '') +
                  '<br><span class="stmt-preview">' + escapar(v.preview) + '</span></small></div>';
        }
        vh += '</div></details>';
        valid.innerHTML = vh;

        if (data.ok) {
            tokenAtual = data.token;
            btnExec.classList.remove('d-none');
        } else {
            tokenAtual = null;
            btnExec.classList.add('d-none');
        }
    }

    document.getElementById('btnExecutar').addEventListener('click', function() {
        if (!tokenAtual) return;
        if (!confirm('Confirma a execução? Backups das tabelas afetadas serão criados antes.')) return;

        var fd = new FormData();
        fd.append('token', tokenAtual);
        this.disabled = true;
        var btn = this;

        fetch('importador_sql?action=executar', { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                btn.disabled = false;
                mostrarResultado(data);
                document.getElementById('cardPreview').classList.add('d-none');
            })
            .catch(function(err) {
                btn.disabled = false;
                alert('Erro de comunicação: ' + err.message);
            });
    });

    function mostrarResultado(data) {
        var card = document.getElementById('cardResultado');
        card.classList.remove('d-none');
        var c = document.getElementById('resultadoConteudo');
        if (data.ok) {
            var html = '<div class="alert alert-success"><i class="bi bi-check-circle"></i> <strong>Importação concluída.</strong></div>';
            html += '<p>Statements executados: <strong>' + data.executados + ' / ' + data.total + '</strong></p>';
            html += '<p>Linhas afetadas: <strong>' + data.linhas_afetadas + '</strong></p>';
            if (data.backups && data.backups.length) {
                html += '<p><strong>Backups criados:</strong></p><ul>';
                for (var i = 0; i < data.backups.length; i++) {
                    html += '<li><code>' + escapar(data.backups[i]) + '</code></li>';
                }
                html += '</ul>';
            }
            c.innerHTML = html;
        } else {
            var h = '<div class="alert alert-danger"><i class="bi bi-exclamation-triangle"></i> <strong>Importação falhou.</strong></div>';
            h += '<p>Statements executados antes do erro: <strong>' + data.executados + ' / ' + data.total + '</strong></p>';
            h += '<pre style="white-space:pre-wrap; word-break:break-all;">' + escapar(data.erro || '') + '</pre>';
            if (data.backups && data.backups.length) {
                h += '<p><strong>Backups disponíveis:</strong> ' + data.backups.map(escapar).join(', ') + '</p>';
            }
            c.innerHTML = h;
        }
    }

    document.getElementById('btnCancelar').addEventListener('click', function() {
        document.getElementById('cardPreview').classList.add('d-none');
        document.getElementById('arquivo').value = '';
    });

    // Modal erro do histórico
    document.querySelectorAll('.btnVerErro').forEach(function(b) {
        b.addEventListener('click', function() {
            document.getElementById('modalErroTexto').textContent = this.dataset.erro;
            new bootstrap.Modal(document.getElementById('modalErro')).show();
        });
    });

    function escapar(s) {
        var d = document.createElement('div');
        d.textContent = s || '';
        return d.innerHTML;
    }
    function formatarBytes(n) {
        if (n < 1024) return n + ' B';
        if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB';
        return (n / 1024 / 1024).toFixed(1) + ' MB';
    }
})();
</script>
</body>
</html>