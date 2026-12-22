<?php
// app/Views/banco_criar_tabela.php
?>
<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Nova Tabela - SISPRO</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        body { background: #f8f9fc; padding-top: 70px; }
        .card { border: none; border-radius: 16px; box-shadow: 0 8px 30px rgba(0,0,0,0.08); padding: 20px 25px; margin-bottom: 20px; background: #fff; }
        pre.ddl-preview { background: #f8f9fc; padding: 15px; border-radius: 8px; font-size: 0.85rem; max-height: 300px; overflow: auto; min-height: 60px; }
        .column-row { border: 1px solid #e9ecef; border-radius: 8px; padding: 12px; margin-bottom: 10px; background: #fafbfc; }
    </style>
</head>
<body>
<?php include APP_PATH . '/Views/header.php'; ?>

<div class="container-fluid mt-4">
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <h2><i class="bi bi-plus-circle"></i> Nova Tabela</h2>
        <a href="banco.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Voltar</a>
    </div>

    <form id="formCriar">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">

        <div class="card">
            <h5><i class="bi bi-gear"></i> Configurações</h5>
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">Nome da tabela</label>
                    <input type="text" id="tableName" class="form-control" placeholder="minha_tabela" required>
                    <small class="text-muted">Letras, números e underscore. Começa com letra.</small>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Engine</label>
                    <select id="engine" class="form-select">
                        <option value="InnoDB" selected>InnoDB</option>
                        <option value="MyISAM">MyISAM</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Charset</label>
                    <select id="charset" class="form-select">
                        <option value="utf8" selected>utf8 (recomendado)</option>
                        <option value="latin1">latin1</option>
                    </select>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="mb-0"><i class="bi bi-columns-gap"></i> Colunas</h5>
                <button type="button" class="btn btn-sm btn-success" id="btnAddColumn">
                    <i class="bi bi-plus"></i> Adicionar coluna
                </button>
            </div>
            <div id="columnsContainer"></div>
        </div>

        <div class="card">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="mb-0"><i class="bi bi-key"></i> Índices (além da PRIMARY KEY)</h5>
                <button type="button" class="btn btn-sm btn-success" id="btnAddIndex">
                    <i class="bi bi-plus"></i> Adicionar índice
                </button>
            </div>
            <div id="indexesContainer"></div>
        </div>

        <div class="card">
            <h5><i class="bi bi-code-slash"></i> Pré-visualização do DDL</h5>
            <pre id="ddlPreview" class="ddl-preview text-muted">Preencha os campos para ver o DDL...</pre>
            <div id="avisosContainer"></div>
        </div>

        <div class="d-flex justify-content-end gap-2 mb-4">
            <a href="banco.php" class="btn btn-secondary">Cancelar</a>
            <button type="button" class="btn btn-primary" id="btnPreview"><i class="bi bi-eye"></i> Atualizar Preview</button>
            <button type="button" class="btn btn-success" id="btnCriar"><i class="bi bi-check-circle"></i> Criar Tabela</button>
        </div>
    </form>
</div>

<template id="tplColumn">
    <div class="column-row">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small">Nome</label>
                <input type="text" class="form-control col-name" placeholder="ex: id">
            </div>
            <div class="col-md-2">
                <label class="form-label small">Tipo</label>
                <select class="form-select col-type">
                    <option value="int">INT</option>
                    <option value="bigint">BIGINT</option>
                    <option value="smallint">SMALLINT</option>
                    <option value="tinyint">TINYINT</option>
                    <option value="mediumint">MEDIUMINT</option>
                    <option value="varchar">VARCHAR</option>
                    <option value="char">CHAR</option>
                    <option value="text">TEXT</option>
                    <option value="mediumtext">MEDIUMTEXT</option>
                    <option value="longtext">LONGTEXT</option>
                    <option value="date">DATE</option>
                    <option value="datetime">DATETIME</option>
                    <option value="timestamp">TIMESTAMP</option>
                    <option value="decimal">DECIMAL</option>
                    <option value="float">FLOAT</option>
                    <option value="double">DOUBLE</option>
                    <option value="enum">ENUM</option>
                </select>
            </div>
            <div class="col-md-1 col-size-wrap">
                <label class="form-label small col-size-label">Tam.</label>
                <input type="text" class="form-control col-size" placeholder="255">
            </div>
            <div class="col-md-1 col-size2-wrap" style="display:none;">
                <label class="form-label small">Escala</label>
                <input type="text" class="form-control col-size2" placeholder="2">
            </div>
            <div class="col-md-3 col-enum-wrap" style="display:none;">
                <label class="form-label small">Valores ENUM</label>
                <input type="text" class="form-control col-enum-values" placeholder="a,b,c">
            </div>
            <div class="col-md-2">
                <label class="form-label small">Default</label>
                <input type="text" class="form-control col-default" placeholder="(vazio)">
            </div>
            <div class="col-md-12">
                <div class="d-flex gap-3 flex-wrap mt-2 align-items-center">
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input col-nullable">
                        <label class="form-check-label small">NULL</label>
                    </div>
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input col-pk">
                        <label class="form-check-label small">PK</label>
                    </div>
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input col-auto">
                        <label class="form-check-label small">AUTO_INCREMENT</label>
                    </div>
                    <div class="ms-auto">
                        <button type="button" class="btn btn-sm btn-outline-danger btn-remove-col">
                            <i class="bi bi-trash"></i> Remover
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<template id="tplIndex">
    <div class="column-row">
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small">Nome</label>
                <input type="text" class="form-control idx-name" placeholder="idx_nome">
            </div>
            <div class="col-md-5">
                <label class="form-label small">Colunas (vírgula)</label>
                <input type="text" class="form-control idx-columns" placeholder="col1,col2">
            </div>
            <div class="col-md-2">
                <div class="form-check mt-3">
                    <input type="checkbox" class="form-check-input idx-unique">
                    <label class="form-check-label small">UNIQUE</label>
                </div>
            </div>
            <div class="col-md-1">
                <button type="button" class="btn btn-sm btn-outline-danger btn-remove-idx">
                    <i class="bi bi-trash"></i>
                </button>
            </div>
        </div>
    </div>
</template>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function() {
    var csrf = document.querySelector('input[name="csrf"]').value;
    var colContainer = document.getElementById('columnsContainer');
    var idxContainer = document.getElementById('indexesContainer');
    var ddlPreview = document.getElementById('ddlPreview');
    var avisosContainer = document.getElementById('avisosContainer');
    var previewTimer = null;

    function addColumn(preset) {
        var tpl = document.getElementById('tplColumn').content.cloneNode(true);
        var row = tpl.querySelector('.column-row');
        if (preset) {
            row.querySelector('.col-name').value = preset.name || '';
            row.querySelector('.col-type').value = preset.type || 'int';
            row.querySelector('.col-size').value = preset.size || '';
            row.querySelector('.col-nullable').checked = !!preset.nullable;
            row.querySelector('.col-pk').checked = !!preset.pk;
            row.querySelector('.col-auto').checked = !!preset.auto;
            row.querySelector('.col-default').value = preset.default || '';
        }
        var typeSelect = row.querySelector('.col-type');
        typeSelect.addEventListener('change', function() { atualizarVisibilidade(row); agendarPreview(); });
        var inputs = row.querySelectorAll('input, select');
        for (var i = 0; i < inputs.length; i++) {
            inputs[i].addEventListener('input', agendarPreview);
            inputs[i].addEventListener('change', agendarPreview);
        }
        row.querySelector('.btn-remove-col').addEventListener('click', function() { row.remove(); agendarPreview(); });
        atualizarVisibilidade(row);
        colContainer.appendChild(row);
    }

    function addIndex(preset) {
        var tpl = document.getElementById('tplIndex').content.cloneNode(true);
        var row = tpl.querySelector('.column-row');
        if (preset) {
            row.querySelector('.idx-name').value = preset.name || '';
            row.querySelector('.idx-columns').value = preset.columns || '';
            row.querySelector('.idx-unique').checked = !!preset.unique;
        }
        var inputs = row.querySelectorAll('input');
        for (var i = 0; i < inputs.length; i++) {
            inputs[i].addEventListener('input', agendarPreview);
            inputs[i].addEventListener('change', agendarPreview);
        }
        row.querySelector('.btn-remove-idx').addEventListener('click', function() { row.remove(); agendarPreview(); });
        idxContainer.appendChild(row);
    }

    function atualizarVisibilidade(row) {
        var type = row.querySelector('.col-type').value;
        var sizeLabel = row.querySelector('.col-size-label');
        var sizeWrap = row.querySelector('.col-size-wrap');
        var sizeInput = row.querySelector('.col-size');
        var size2Wrap = row.querySelector('.col-size2-wrap');
        var enumWrap = row.querySelector('.col-enum-wrap');

        size2Wrap.style.display = (type === 'decimal') ? '' : 'none';
        enumWrap.style.display = (type === 'enum') ? '' : 'none';

        if (type === 'varchar' || type === 'char') {
            sizeWrap.style.display = '';
            sizeLabel.textContent = 'Tam.';
            sizeInput.placeholder = type === 'varchar' ? '255' : '1';
        } else if (type === 'decimal') {
            sizeWrap.style.display = '';
            sizeLabel.textContent = 'Precisão';
            sizeInput.placeholder = '15';
        } else if (type.indexOf('int') !== -1) {
            sizeWrap.style.display = '';
            sizeLabel.textContent = 'Tam.';
            sizeInput.placeholder = type === 'bigint' ? '20' : type === 'tinyint' ? '4' : type === 'smallint' ? '6' : type === 'mediumint' ? '9' : '11';
        } else {
            sizeWrap.style.display = 'none';
        }
    }

    function coletarDados() {
        var data = {
            table_name: document.getElementById('tableName').value.trim(),
            engine: document.getElementById('engine').value,
            charset: document.getElementById('charset').value,
            columns: [],
            indexes: []
        };

        var cRows = colContainer.querySelectorAll('.column-row');
        for (var i = 0; i < cRows.length; i++) {
            var r = cRows[i];
            data.columns.push({
                name: r.querySelector('.col-name').value.trim(),
                type: r.querySelector('.col-type').value,
                size: r.querySelector('.col-size').value.trim(),
                size2: r.querySelector('.col-size2').value.trim(),
                enum_values: r.querySelector('.col-enum-values').value.trim(),
                nullable: r.querySelector('.col-nullable').checked,
                pk: r.querySelector('.col-pk').checked,
                auto_increment: r.querySelector('.col-auto').checked,
                default: r.querySelector('.col-default').value.trim()
            });
        }

        var iRows = idxContainer.querySelectorAll('.column-row');
        for (var j = 0; j < iRows.length; j++) {
            var ri = iRows[j];
            data.indexes.push({
                name: ri.querySelector('.idx-name').value.trim(),
                columns: ri.querySelector('.idx-columns').value.trim(),
                unique: ri.querySelector('.idx-unique').checked
            });
        }

        return data;
    }

    function agendarPreview() {
        if (previewTimer) clearTimeout(previewTimer);
        previewTimer = setTimeout(executarPreview, 500);
    }

    function executarPreview() {
        var data = coletarDados();
        if (!data.table_name) {
            ddlPreview.textContent = 'Preencha o nome da tabela...';
            ddlPreview.classList.add('text-muted');
            return;
        }
        var fd = new FormData();
        fd.append('csrf', csrf);
        fd.append('data', JSON.stringify(data));
        fetch('banco.php?action=preview_ddl', { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(res) {
                if (res.ok) {
                    ddlPreview.textContent = res.ddl;
                    ddlPreview.classList.remove('text-muted');
                    avisosContainer.innerHTML = '';
                    if (res.avisos && res.avisos.length) {
                        var aHtml = '<div class="alert alert-warning mt-2">';
                        for (var i = 0; i < res.avisos.length; i++) { aHtml += '<div>' + escapar(res.avisos[i]) + '</div>'; }
                        aHtml += '</div>';
                        avisosContainer.innerHTML = aHtml;
                    }
                } else {
                    ddlPreview.textContent = '⚠️ ' + (res.erro || 'Erro');
                    ddlPreview.classList.add('text-muted');
                }
            })
            .catch(function(err) {
                ddlPreview.textContent = '⚠️ Erro: ' + err.message;
            });
    }

    document.getElementById('btnCriar').addEventListener('click', function() {
        var data = coletarDados();
        if (!data.table_name) { alert('Preencha o nome da tabela'); return; }
        if (data.columns.length === 0) { alert('Adicione pelo menos uma coluna'); return; }
        if (!confirm('Confirma criar a tabela "' + data.table_name + '"?')) return;

        var fd = new FormData();
        fd.append('csrf', csrf);
        fd.append('data', JSON.stringify(data));

        var btn = this;
        btn.disabled = true;

        fetch('banco.php?action=criar_exec', { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(res) {
                btn.disabled = false;
                if (res.ok) {
                    alert('✓ Tabela "' + res.table + '" criada com sucesso!');
                    window.location.href = 'banco.php?action=ver&tabela=' + encodeURIComponent(res.table);
                } else {
                    alert('Erro: ' + (res.erro || 'desconhecido'));
                }
            })
            .catch(function(err) {
                btn.disabled = false;
                alert('Erro de comunicação: ' + err.message);
            });
    });

    document.getElementById('btnPreview').addEventListener('click', executarPreview);
    document.getElementById('btnAddColumn').addEventListener('click', function() { addColumn(); });
    document.getElementById('btnAddIndex').addEventListener('click', function() { addIndex(); });

    ['tableName', 'engine', 'charset'].forEach(function(id) {
        var el = document.getElementById(id);
        el.addEventListener('input', agendarPreview);
        el.addEventListener('change', agendarPreview);
    });

    // Preset inicial: coluna id
    addColumn({ name: 'id', type: 'int', size: '11', pk: true, auto: true });

    function escapar(s) { var d = document.createElement('div'); d.textContent = s || ''; return d.innerHTML; }
})();
</script>
</body>
</html>