<?php
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<title>Comparar Bancos — DEV × PROD</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
  body { background:#f8f9fc; padding:30px 15px; }
  .container { max-width:1180px; }
  .card { border:none; border-radius:14px; box-shadow:0 6px 24px rgba(0,0,0,.07); padding:22px; margin-bottom:20px; }
  .tbl-scroll { max-height:420px; overflow:auto; }
  .rec-list { max-height:320px; overflow:auto; padding:6px 4px; border:1px solid #eee; border-radius:8px; }
</style>
</head>
<body>
<div class="container">

<h4 class="mb-3">Comparar bancos — DEV ↔ Produção</h4>

<?php foreach (($msgs ?? []) as $m): ?>
  <div class="alert alert-<?= h($m[0]) ?>"><?= h($m[1]) ?></div>
<?php endforeach; ?>

<!-- ============ ETAPA 1: prévia ============ -->
<?php if (!$preview): ?>
  <div class="card">
    <div class="alert alert-warning mb-2">
      A prévia da produção ainda não foi carregada. Isso é <b>somente leitura</b> em produção.
    </div>
    <form method="post">
      <input type="hidden" name="action" value="preview">
      <button class="btn btn-primary">Buscar prévia da produção</button>
    </form>
  </div>
<?php else: ?>
  <div class="card">
    <div class="d-flex justify-content-between align-items-center mb-2">
      <div>
        <b>Prévia carregada</b> —
        <small class="text-muted">
          gerada em <?= h($preview['gerado_em'] ?? '?') ?>
          · banco <code><?= h($preview['banco'] ?? '?') ?></code>
          · MySQL <?= h($preview['mysql_version'] ?? '?') ?>
        </small>
      </div>
      <form method="post" class="d-flex gap-2">
        <input type="hidden" name="action" value="preview">
        <button class="btn btn-sm btn-outline-secondary">Atualizar prévia</button>
      </form>
    </div>
    <small class="text-muted">
      Se a produção mudou desde então, clique em <b>Atualizar prévia</b> antes de comparar.
    </small>
  </div>
<?php endif; ?>

<!-- ============ ETAPA 2: comparação de tabelas ============ -->
<?php if ($preview): ?>
<div class="card">
  <div class="mb-2">
    <b>1. Comparação de tabelas</b>
    <small class="text-muted">
      Marque as que deseja comparar registro a registro. Toda tabela presente nos dois bancos pode ser marcada.
    </small>
  </div>

  <div class="alert alert-info small py-2">
    <b>Como enviar para produção:</b>
    <ol class="mb-0 ps-3">
      <li>Marque as tabelas abaixo e clique em <b>Comparar registros das tabelas marcadas</b>.</li>
      <li>Na etapa seguinte, aparecem <span class="badge bg-success">novos</span> (já marcados)
          e <span class="badge bg-warning text-dark">diferentes</span> (desmarcados).</li>
      <li>Desmarque o que <b>não</b> quiser enviar.</li>
      <li>Clique em <b>Enviar marcados para produção</b>.</li>
    </ol>
  </div>

  <form method="post">
    <input type="hidden" name="action" value="comparar">
    <div class="tbl-scroll">
      <table class="table table-sm align-middle">
        <thead>
          <tr>
            <th></th>
            <th>Tabela</th>
            <th class="text-end">DEV</th>
            <th class="text-end">PROD</th>
            <th class="text-end">Δ (DEV−PROD)</th>
            <th>Situação</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($comparacao as $c): ?>
          <tr>
            <td>
              <?php if ($c['em_dev'] && $c['em_prod']): ?>
                <input type="checkbox" class="form-check-input"
                       name="comparar[]" value="<?= h($c['tabela']) ?>">
              <?php endif; ?>
            </td>
            <td><code><?= h($c['tabela']) ?></code></td>
            <td class="text-end"><?= $c['em_dev']  ? (int)$c['dev_registros']  : '—' ?></td>
            <td class="text-end"><?= $c['em_prod'] ? (int)$c['prod_registros'] : '—' ?></td>
            <td class="text-end">
              <?php if ($c['em_dev'] && $c['em_prod']): ?>
                <?= ($c['diferenca'] > 0 ? '+' : '') . (int)$c['diferenca'] ?>
              <?php else: ?>—<?php endif; ?>
            </td>
            <td>
              <?php if (!$c['em_prod']): ?>
                <span class="badge bg-warning text-dark">só no DEV</span>
              <?php elseif (!$c['em_dev']): ?>
                <span class="badge bg-info text-dark">só na PROD</span>
              <?php elseif (!$c['configurada']): ?>
                <span class="badge bg-secondary">não está em $CFG</span>
                <small class="text-muted d-block">
                  será comparada pela PRIMARY KEY
                </small>
              <?php else: ?>
                <span class="badge bg-success">ok</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <button class="btn btn-primary btn-sm">Comparar registros das tabelas marcadas</button>
  </form>

  <small class="text-muted d-block mt-2">
    Tabelas “só no DEV” ou “só na PROD” aparecem para diagnóstico, mas não podem ser enviadas por aqui
    (o endpoint de escrita só insere em tabelas já existentes em produção).
  </small>
</div>
<?php endif; ?>

<!-- ============ ETAPA 3: seleção registro a registro ============ -->
<?php if ($delta): ?>
<div class="card">
  <div class="mb-2">
    <b>2. Registros para enviar</b>
    <small class="text-muted">
      Comparação gerada em <?= h($delta['gerado_em'] ?? '?') ?>.
      Desmarque o que <b>não</b> quiser enviar.
    </small>
  </div>

  <?php if (empty($delta['tabelas'])): ?>
    <div class="alert alert-warning small mb-0">
      Nenhuma tabela pôde ser comparada. Verifique se as tabelas marcadas existem em <b>ambos</b> os bancos
      e se têm chave (PRIMARY KEY ou <code>$CFG</code>).
    </div>
  <?php else: ?>

  <form method="post" onsubmit="return confirm('Enviar os registros marcados para a PRODUÇÃO?')">
    <input type="hidden" name="action" value="enviar">

    <?php foreach ($delta['tabelas'] as $t => $r): ?>
      <?php if (isset($r['erro'])): ?>
        <div class="alert alert-danger py-2"><code><?= h($t) ?></code>: <?= h($r['erro']) ?></div>
        <?php continue; ?>
      <?php endif; ?>

      <div class="mb-3">
        <h6 class="mb-1">
          <code><?= h($t) ?></code>
          <span class="badge bg-success"><?= count($r['novos']) ?> novo(s)</span>
          <span class="badge bg-warning text-dark"><?= count($r['diferentes']) ?> diferente(s)</span>
          <span class="badge bg-light text-dark"><?= (int)$r['iguais'] ?> iguais</span>
          <small class="text-muted">· chave: <?= h(implode(' + ', $r['chave'])) ?></small>
        </h6>

        <?php if ($r['cols_so_dev']): ?>
          <div class="text-danger small">
            Colunas só no DEV (não serão enviadas): <code><?= h(implode(', ', $r['cols_so_dev'])) ?></code>
          </div>
        <?php endif; ?>
        <?php if ($r['cols_so_prod']): ?>
          <div class="text-warning small">
            Colunas só na PROD: <code><?= h(implode(', ', $r['cols_so_prod'])) ?></code>
          </div>
        <?php endif; ?>
        <?php if ($r['sem_chave_dev'] || $r['dup_dev'] || $r['dup_prod']): ?>
          <div class="text-warning small">
            Sem chave no DEV: <?= (int)$r['sem_chave_dev'] ?> ·
            chave duplicada no DEV: <?= (int)$r['dup_dev'] ?> ·
            chave duplicada na PROD: <?= (int)$r['dup_prod'] ?>
          </div>
        <?php endif; ?>

        <?php if (empty($r['novos']) && empty($r['diferentes'])): ?>
          <div class="text-muted small">Nada a enviar.</div>
        <?php else: ?>
          <div class="rec-list">

            <?php foreach ($r['novos'] as $i => $n): ?>
              <div class="form-check">
                <input class="form-check-input" type="checkbox"
                       id="novo-<?= h($t) ?>-<?= $i ?>"
                       name="enviar[<?= h($t) ?>][]"
                       value="novo:<?= $i ?>" checked>
                <label class="form-check-label" for="novo-<?= h($t) ?>-<?= $i ?>">
                  <span class="badge bg-success">novo</span>
                  <?= h($n['rotulo']) ?>
                </label>
              </div>
            <?php endforeach; ?>

            <?php foreach ($r['diferentes'] as $i => $d): ?>
              <div class="form-check">
                <input class="form-check-input" type="checkbox"
                       id="dif-<?= h($t) ?>-<?= $i ?>"
                       name="enviar[<?= h($t) ?>][]"
                       value="dif:<?= $i ?>">
                <label class="form-check-label" for="dif-<?= h($t) ?>-<?= $i ?>">
                  <span class="badge bg-warning text-dark">dif</span>
                  <?= h($d['rotulo']) ?>
                  <small class="text-muted">
                    (<?= h(implode(', ', array_slice($d['cols'], 0, 4))) ?><?= count($d['cols']) > 4 ? '…' : '' ?>)
                  </small>
                </label>
              </div>
            <?php endforeach; ?>

          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>

    <button class="btn btn-danger">Enviar marcados para produção</button>
    <small class="text-muted d-block mt-1">
      Confirme que há backup das tabelas em produção antes de enviar.
    </small>
  </form>

  <?php endif; ?>
</div>
<?php endif; ?>

<!-- ============ RESULTADO DO ENVIO ============ -->
<?php if ($resEnvio): ?>
<div class="card">
  <div class="mb-2"><b>Resultado do envio</b></div>
  <table class="table table-sm">
    <thead>
      <tr>
        <th>Tabela</th>
        <th class="text-end">Enviadas</th>
        <th class="text-end">Inseridas</th>
        <th class="text-end">Atualizadas</th>
        <th class="text-end">Ignoradas</th>
        <th>Status</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($resEnvio['tabelas'] as $t => $s): ?>
        <tr class="<?= !empty($s['erro']) ? 'table-danger' : '' ?>">
          <td><code><?= h($t) ?></code></td>
          <td class="text-end"><?= (int)($s['enviadas'] ?? 0) ?></td>
          <td class="text-end"><?= (int)($s['inseridos'] ?? 0) ?></td>
          <td class="text-end"><?= (int)($s['atualizados'] ?? 0) ?></td>
          <td class="text-end"><?= (int)($s['ignorados'] ?? 0) ?></td>
          <td><?= !empty($s['erro']) ? h($s['erro']) : 'OK' ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- ============ LIMPAR ============ -->
<?php if ($preview || $delta): ?>
<div class="text-end">
  <form method="post" onsubmit="return confirm('Remover prévia e comparação?')">
    <input type="hidden" name="action" value="limpar">
    <button class="btn btn-sm btn-outline-secondary">Limpar prévia e comparação</button>
  </form>
</div>
<?php endif; ?>

</div>
</body>
</html>