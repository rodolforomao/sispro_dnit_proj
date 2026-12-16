<?php
// header.php - Barra superior fixa (idêntica à home)
require_once APP_PATH . '/Config/session_tracker.php';
// Obtém dados da sessão
$usuario_nome = $_SESSION['usuario_nome'] ?? 'Usuário';
$usuario_nivel = $_SESSION['usuario_nivel'] ?? 'usuario';
$usuario_id = $_SESSION['usuario_id'] ?? 0;
$setor_slug = $_SESSION['setor_slug'] ?? 'assessoria-projetos';
$setor_nome = $setor_slug === 'assessoria-projetos' ? 'Assessoria e Projetos' : 'Atlas/Monitoramento';

$isAdmin = in_array($usuario_nivel, ['desenvolvedor', 'admin']);

// ═══════════════════════════════════════════════════════════════
// TEMA DE NATAL — lê o estado do banco
// ═══════════════════════════════════════════════════════════════
$__temaNatal = false;
try {
    global $pdo;
    if (isset($pdo)) {
        $st = $pdo->query("SELECT valor FROM config_parametros WHERE chave = 'tema_natal' LIMIT 1");
        $__temaNatal = ((string)$st->fetchColumn() === '1');
    }
} catch (Throwable $e) { $__temaNatal = false; }

// Contar pendentes (para o badge)
$pendentes = 0;
if ($isAdmin) {
    try {
        global $pdo;
        if (isset($pdo)) {
            $stmt = $pdo->query("SELECT COUNT(*) FROM usuarios WHERE status = 'pendente'");
            $pendentes = (int)$stmt->fetchColumn();
        }
    } catch (Exception $e) {
        $pendentes = 0;
    }
}

// Quantos setores o usuário possui (para exibir "Trocar Setor")
$total_setores = 0;
if ($usuario_id) {
    try {
        global $pdo;
        if (isset($pdo)) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM usuario_setor WHERE usuario_id = ?");
            $stmt->execute([$usuario_id]);
            $total_setores = (int)$stmt->fetchColumn();
        }
    } catch (Exception $e) {
        $total_setores = 0;
    }
}

// Setores do usuário (para exibir no dropdown)
$setores_usuario = [];
if ($usuario_id) {
    try {
        global $pdo;
        if (isset($pdo)) {
            $stmt = $pdo->prepare("
                SELECT s.nome 
                FROM setores s 
                INNER JOIN usuario_setor us ON s.id = us.setor_id 
                WHERE us.usuario_id = ?
            ");
            $stmt->execute([$usuario_id]);
            $setores_usuario = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
    } catch (Exception $e) {
        $setores_usuario = [];
    }
}

// Se o usuário não tem setores, exibe uma mensagem
if (empty($setores_usuario)) {
    $setores_usuario[] = 'Nenhum setor associado';
}

?>
<!-- ============================================================
     BARRA SUPERIOR FIXA (MESMA DA HOME)
     ============================================================ -->
<header class="topbar">
    <?php if ($__temaNatal): ?>
        <div class="natal-garland" aria-hidden="true"></div>
    <?php endif; ?>
    <div class="topbar-left">
        <span class="<?= $__temaNatal ? 'natal-hat-logo' : '' ?>">
            <img src="https://www.gov.br/dnit/pt-br/central-de-conteudos/publicacoes/manual-de-gestao-da-marca/marcas-dnit/assinaturas-e-marcas/monocromatica-dnit-simples.png" alt="DNIT" class="logo-dnit">
        </span>
        <span class="sistema-titulo<?= $__temaNatal ? ' natal-tree-titulo' : '' ?>"><i class="bi bi-diagram-3"></i> SISPRO</span>
    </div>
    <div class="topbar-center">
        <span class="badge badge-setor"><i class="bi bi-map"></i> <?= htmlspecialchars($setor_nome) ?></span>
    </div>
  <div class="topbar-right">
        <?php if ($__temaNatal): ?>
        <!-- Toggle de neve: liga/desliga os flocos ao lado do relógio -->
        <button class="btn-icon btn-natal-toggle"
                id="toggleNatalEfeitos"
                type="button"
                title="Pausar neve"
                aria-label="Pausar efeito de neve"
                aria-pressed="true">
            <i class="bi bi-snow"></i>
        </button>
        <?php endif; ?>

        <!-- Relógio, Data, Temperatura e Umidade (Brasília) -->
        <div class="info-clima">            <span id="dataHora" class="d-none d-md-inline me-2" style="font-size:0.9rem; color:#6c757d;">
                <i class="bi bi-calendar3 ms-2"></i> <span id="dataDisplay">--/--/----</span>
                <i class="bi bi-clock ms-2"></i> <span id="clockDisplay">00:00</span>
            </span>
            <span id="climaInfo" class="d-none d-md-inline" style="font-size:0.9rem; color:#6c757d;">
                <i class="bi bi-geo-alt"></i> Brasília/DF
                <i class="bi bi-thermometer-half ms-1"></i> <span id="tempDisplay">--°C</span>
                <i class="bi bi-droplet-half ms-1"></i> <span id="umidDisplay">--%</span>
            </span>
        </div>

        <!-- Ferramentas -->
        <div class="dropdown">
            <button class="btn-icon" id="dropdownApps" data-bs-toggle="dropdown" aria-expanded="false" title="Ferramentas">
                <i class="bi bi-grid-3x3-gap-fill"></i>
            </button>
            <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="dropdownApps" style="min-width: 230px;">
                <li><a class="dropdown-item" href="index"><i class="bi bi-list-ul"></i> Processos</a></li>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="dashboard_projetos"><i class="bi bi-clipboard-data"></i> Dashboard de Projetos</a></li>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="notificacoes_rdci"><i class="bi bi-bell"></i> Notificações RDCI</a></li>
                <li><a class="dropdown-item" href="atualizacoes_rdci"><i class="bi bi-arrow-repeat"></i> Atualização de Contratos</a></li>
                <li><a class="dropdown-item" href="comparativo_bases"><i class="bi bi-columns-gap"></i> Comparativo Bases RDCI</a></li>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="links"><i class="bi bi-link-45deg"></i> Links</a></li>
                <li><a class="dropdown-item" href="modelos"><i class="bi bi-files"></i> Modelos</a></li>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="#" id="btnExportarCSV"><i class="bi bi-download"></i> Exportar CSV</a></li>
            </ul>
        </div>

        <!-- Avatar / Minha Conta -->
        <div class="dropdown">
            <button class="btn-avatar" id="dropdownUser" data-bs-toggle="dropdown" aria-expanded="false">
                <!-- LÓGICA DE INICIAIS INLINE PARA EVITAR CONFLITO COM CONFIG.PHP -->
                <span class="avatar-icon" title="<?= htmlspecialchars($usuario_nome) ?>">
                    <?php
                        $partes = preg_split('/\s+/', trim($usuario_nome));
                        $ignorar = ['de', 'da', 'do', 'das', 'dos', 'e'];
                        $partes = array_filter($partes, function($p) use ($ignorar) {
                            return !in_array(strtolower($p), $ignorar);
                        });
                        $partes = array_values($partes);
                        $total = count($partes);
                        
                        if ($total == 0) {
                            echo 'US';
                        } elseif ($total == 1) {
                            echo mb_strtoupper(mb_substr($partes[0], 0, 1, 'UTF-8'), 'UTF-8');
                        } else {
                            $primeira = mb_substr($partes[0], 0, 1, 'UTF-8');
                            $ultima = mb_substr($partes[$total - 1], 0, 1, 'UTF-8');
                            echo mb_strtoupper($primeira . $ultima, 'UTF-8');
                        }
                    ?>
                    <?php if ($__temaNatal): ?>
                        <span class="natal-avatar-hat" aria-hidden="true">🎅</span>
                    <?php endif; ?>
                </span>
                <?php if ($pendentes > 0): ?>
                    <span class="badge-notificacao"><?= $pendentes ?></span>
                <?php endif; ?>
            </button>
            <ul class="dropdown-menu dropdown-menu-end dropdown-menu-avatar" aria-labelledby="dropdownUser">
                <li class="dropdown-header">
                    <?= htmlspecialchars($usuario_nome) ?>
                    <small>
                        <?php if (!empty($setores_usuario)): ?>
                            Setores: <?= htmlspecialchars(implode(', ', $setores_usuario)) ?>
                        <?php else: ?>
                            Nenhum setor associado
                        <?php endif; ?>
                    </small>
                </li>
                <li><hr class="dropdown-divider"></li>
                <?php if ($isAdmin): ?>
                    <li>
                        <a class="dropdown-item" href="admin">
                            <i class="bi bi-people"></i> Admin
                            <?php if ($pendentes > 0): ?>
                                <span class="badge bg-danger ms-2"><?= $pendentes ?></span>
                            <?php endif; ?>
                        </a>
                    </li>
                    <li><a class="dropdown-item" href="gerencial"><i class="bi bi-graph-up-arrow"></i> Gerencial</a></li>
                <?php endif; ?>
                <?php if ($total_setores > 1): ?>
                    <li><a class="dropdown-item" href="trocar_setor"><i class="bi bi-arrow-left-right"></i> Trocar Setor</a></li>
                <?php endif; ?>
                <li><a class="dropdown-item" href="alterar_senha"><i class="bi bi-key"></i> Alterar Senha</a></li>
                <li><a class="dropdown-item text-danger" href="logout"><i class="bi bi-box-arrow-right"></i> Sair</a></li>
            </ul>
        </div>
    </div>
</header>

<style>
/* ============================================================
   ESTILOS DA BARRA SUPERIOR (DEVEM ESTAR EM TODAS AS PÁGINAS)
   ============================================================ */
.topbar {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    z-index: 1030;
    background: #ffffff;
    border-bottom: 1px solid #dce1e8;
    padding: 8px 20px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    box-shadow: 0 2px 10px rgba(0,0,0,0.05);
    min-height: 60px;
}
.topbar-left { display: flex; align-items: center; gap: 10px; }
.topbar-left .logo-dnit { max-height: 40px; width: auto; }
.topbar-left .sistema-titulo { font-weight: 700; color: #004a8f; font-size: 1.2rem; letter-spacing: 1px; }
.topbar-center { flex: 1; text-align: center; }
.topbar-center .badge-setor { background: #17a2b8; color: #fff; font-size: 0.9rem; padding: 6px 14px; }
.topbar-right { display: flex; align-items: center; gap: 10px; }
.topbar-right .info-clima { display: flex; align-items: center; gap: 6px; margin-right: 6px; }
.topbar-right .btn-icon { background: none; border: none; font-size: 1.5rem; color: #6c757d; padding: 0 6px; cursor: pointer; transition: color 0.2s; }
.topbar-right .btn-icon:hover { color: #004a8f; }
.topbar-right .btn-avatar { position: relative; background: none; border: none; padding: 0; cursor: pointer; }
.topbar-right .btn-avatar .avatar-icon { width: 38px; height: 38px; border-radius: 50%; background: #0d6efd; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 600; font-size: 1rem; text-transform: uppercase; }
.topbar-right .btn-avatar .badge-notificacao { position: absolute; top: -4px; right: -4px; background-color: #dc3545; color: #fff; border-radius: 50%; padding: 2px 6px; font-size: 0.65rem; font-weight: 700; line-height: 1; border: 2px solid #fff; min-width: 18px; text-align: center; }
.dropdown-menu-avatar { min-width: 220px; padding: 8px 0; }
.dropdown-menu-avatar .dropdown-item { padding: 10px 20px; font-size: 0.95rem; display: flex; align-items: center; gap: 10px; }
.dropdown-menu-avatar .dropdown-item i { font-size: 1.2rem; width: 24px; text-align: center; }
.dropdown-menu-avatar .dropdown-header { padding: 10px 20px; font-weight: 600; color: #2c3e50; border-bottom: 1px solid #dce1e8; margin-bottom: 4px; }
.dropdown-menu-avatar .dropdown-header small { display: block; font-weight: 400; font-size: 0.85rem; color: #6c757d; margin-top: 2px; }

/* Toggle de neve: azul = ativo, cinza/apagado = pausado */
.topbar-right .btn-natal-toggle {
    color: #0d6efd;
    transition: color 0.2s, opacity 0.2s;
}
.topbar-right .btn-natal-toggle:hover {
    color: #0a58ca;
}
.topbar-right .btn-natal-toggle.is-paused {
    color: #6c757d;
    opacity: 0.45;
}
.topbar-right .btn-natal-toggle.is-paused:hover {
    color: #004a8f;
    opacity: 0.75;
}

body { padding-top: 70px; }

/* Para telas menores, esconde o widget de clima (o botão de neve continua visível) */
@media (max-width: 768px) {
    .info-clima { display: none !important; }
}
</style>

<script>
// ============================================================
// RELÓGIO, DATA, TEMPERATURA E UMIDADE (Brasília/DF)
// ============================================================
document.addEventListener('DOMContentLoaded', function() {
    // Atualiza relógio e data a cada segundo (SEM SEGUNDOS)
    function atualizarRelogio() {
        const agora = new Date();
        const horas = String(agora.getHours()).padStart(2, '0');
        const minutos = String(agora.getMinutes()).padStart(2, '0');
        document.getElementById('clockDisplay').textContent = horas + ':' + minutos;

        const dia = String(agora.getDate()).padStart(2, '0');
        const mes = String(agora.getMonth() + 1).padStart(2, '0');
        const ano = agora.getFullYear();
        document.getElementById('dataDisplay').textContent = dia + '/' + mes + '/' + ano;
    }

    atualizarRelogio();
    setInterval(atualizarRelogio, 1000);

    // ============================================================
    // TEMPERATURA E UMIDADE DE BRASÍLIA (via Open-Meteo)
    // ============================================================
    function buscarClima() {
        const cache = localStorage.getItem('climaBrasilia');
        const cacheTime = localStorage.getItem('climaBrasiliaTime');
        const agora = Date.now();

        if (cache && cacheTime && (agora - parseInt(cacheTime)) < 600000) {
            const dados = JSON.parse(cache);
            document.getElementById('tempDisplay').textContent = dados.temp + '°C';
            document.getElementById('umidDisplay').textContent = dados.umid + '%';
            return;
        }

        const url = 'https://api.open-meteo.com/v1/forecast?latitude=-15.7939&longitude=-47.8828&current=temperature_2m,relative_humidity_2m';

        fetch(url)
            .then(response => response.json())
            .then(data => {
                if (data.current) {
                    const temp = Math.round(data.current.temperature_2m);
                    const umid = Math.round(data.current.relative_humidity_2m);
                    document.getElementById('tempDisplay').textContent = temp + '°C';
                    document.getElementById('umidDisplay').textContent = umid + '%';
                    const cacheObj = { temp: temp, umid: umid };
                    localStorage.setItem('climaBrasilia', JSON.stringify(cacheObj));
                    localStorage.setItem('climaBrasiliaTime', String(agora));
                } else {
                    document.getElementById('tempDisplay').textContent = '--°C';
                    document.getElementById('umidDisplay').textContent = '--%';
                }
            })
            .catch(() => {
                document.getElementById('tempDisplay').textContent = '--°C';
                document.getElementById('umidDisplay').textContent = '--%';
            });
    }

    buscarClima();
    setInterval(buscarClima, 600000);
});
</script>

<?php if ($__temaNatal): ?>
<style>
/* ═══════════════════════════════════════════════════════════════
   TEMA DE NATAL — CSS
   ═══════════════════════════════════════════════════════════════ */
@keyframes natal-fall {
    0%   { transform: translateY(-5vh) translateX(0) rotate(0deg); opacity: 0; }
    10%  { opacity: 1; }
    90%  { opacity: 1; }
    100% { transform: translateY(105vh) translateX(60px) rotate(360deg); opacity: 0; }
}
.natal-snow-container {
    position: fixed; top: 0; left: 0; width: 100%; height: 100%;
    pointer-events: none; z-index: 1025; overflow: hidden;
}
/* Floco suavizado: azul-gelo com contorno escuro (visível em fundo claro)
   e discreto para não competir com a tabela */
.natal-flake {
    position: absolute; top: -30px;
    color: #8fb8de;
    text-shadow:
        0 0 1px rgba(40, 80, 130, 0.55),
        0 0 4px rgba(120, 170, 220, 0.75),
        0 0 8px rgba(100, 150, 200, 0.45);
    animation-name: natal-fall;
    animation-timing-function: linear;
    animation-iteration-count: infinite;
    user-select: none; line-height: 1;
    font-weight: 700;
}
.natal-hat-logo { position: relative; display: inline-block; }
.natal-hat-logo::after {
    content: '🎅';
    position: absolute;
    top: -18px; right: -14px;
    font-size: 26px;
    transform: rotate(18deg);
    pointer-events: none;
    filter: drop-shadow(0 2px 3px rgba(0,0,0,0.25));
}
.natal-tree-titulo::before { content: '🎄 '; }
.natal-garland {
    position: absolute;
    left: 0; right: 0; bottom: -2px;
    height: 8px;
    background: repeating-linear-gradient(
        90deg,
        #c62828 0px, #c62828 12px,
        #2e7d32 12px, #2e7d32 24px,
        #fbc02d 24px, #fbc02d 36px,
        #1565c0 36px, #1565c0 48px
    );
    box-shadow: 0 2px 6px rgba(0,0,0,0.2);
    border-radius: 4px;
    pointer-events: none;
}
.natal-banner {
    position: fixed;
    bottom: 20px; right: 20px;
    background: linear-gradient(135deg, #c62828 0%, #2e7d32 100%);
    color: #fff;
    padding: 10px 20px;
    border-radius: 30px;
    font-weight: 700;
    font-size: 0.9rem;
    box-shadow: 0 6px 20px rgba(0,0,0,0.25);
    z-index: 1026;
    pointer-events: none;
    letter-spacing: 0.5px;
    animation: natal-banner-pulse 3s ease-in-out infinite;
}
@keyframes natal-banner-pulse {
    0%, 100% { transform: scale(1); }
    50% { transform: scale(1.05); }
}
.topbar-right .btn-avatar .avatar-icon { position: relative; }
.natal-avatar-hat {
    position: absolute;
    top: -8px; right: -4px;
    font-size: 16px;
    pointer-events: none;
    filter: drop-shadow(0 1px 2px rgba(0,0,0,0.3));
}
.card.natal-card {
    border: 2px solid #c62828 !important;
    box-shadow: 0 8px 30px rgba(198,40,40,0.15) !important;
}
</style>

<!-- Banner flutuante -->
<div class="natal-banner" aria-hidden="true">🎄 Feliz Natal! 🎅</div>

<script>
(function() {
    // ============================================================
    // PREFERÊNCIA DO USUÁRIO (localStorage, por navegador)
    // ============================================================
    var STORAGE_KEY = 'sispro_natal_off';

    function isSnowOff() {
        try { return localStorage.getItem(STORAGE_KEY) === '1'; }
        catch (e) { return false; }
    }
    function setSnowOff(off) {
        try {
            if (off) localStorage.setItem(STORAGE_KEY, '1');
            else localStorage.removeItem(STORAGE_KEY);
        } catch (e) {}
    }

    // ============================================================
    // CRIAÇÃO DA NEVE (suavizada: 12 flocos, lentos, discretos)
    // ============================================================
    function criarNeve() {
        if (document.getElementById('natal-snow')) return; // idempotente
        var container = document.createElement('div');
        container.id = 'natal-snow';
        container.className = 'natal-snow-container';
        document.body.appendChild(container);

        var chars = ['❄', '❅', '❆'];   // removeu '•', '·', '*' (minúsculos)
        var count = 12;                  // era 45
        for (var i = 0; i < count; i++) {
            var f = document.createElement('div');
            f.className = 'natal-flake';
            f.textContent = chars[Math.floor(Math.random() * chars.length)];

            var size = 6  + Math.random() * 6;    // 6–12px  (era 8–24)
            var dur  = 18 + Math.random() * 14;   // 18–32s  (era 7–18)
            var del  = Math.random() * 10;
            var op   = 0.18 + Math.random() * 0.22; // 0.18–0.40 (era 0.35–0.85)

            f.style.fontSize         = size + 'px';
            f.style.left             = (Math.random() * 100) + '%';
            f.style.opacity          = op;
            f.style.animationDuration = dur + 's';
            f.style.animationDelay   = '-' + del + 's';
            container.appendChild(f);
        }
    }

    function removerNeve() {
        var c = document.getElementById('natal-snow');
        if (c && c.parentNode) c.parentNode.removeChild(c);
    }

    function atualizarBotao() {
        var btn = document.getElementById('toggleNatalEfeitos');
        if (!btn) return;
        if (isSnowOff()) {
            btn.classList.add('is-paused');
            btn.setAttribute('aria-pressed', 'false');
            btn.title = 'Ligar neve';
            btn.setAttribute('aria-label', 'Ligar efeito de neve');
        } else {
            btn.classList.remove('is-paused');
            btn.setAttribute('aria-pressed', 'true');
            btn.title = 'Pausar neve';
            btn.setAttribute('aria-label', 'Pausar efeito de neve');
        }
    }

    // ============================================================
    // APLICA ESTADO INICIAL
    // ============================================================
    if (isSnowOff()) {
        removerNeve();
    } else {
        criarNeve();
    }
    atualizarBotao();

    // ============================================================
    // HANDLER DO TOGGLE (botão ❄️ ao lado do relógio)
    // ============================================================
    var btn = document.getElementById('toggleNatalEfeitos');
    if (btn) {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            setSnowOff(!isSnowOff());
            if (isSnowOff()) {
                removerNeve();
            } else {
                criarNeve();
            }
            atualizarBotao();
        });
    }
})();
</script>
<?php endif; ?>