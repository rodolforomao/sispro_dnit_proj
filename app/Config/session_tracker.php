<?php
// app/Config/session_tracker.php
//
// Registra o último acesso real do usuário (não o login).
// Deve ser incluído em TODA requisição autenticada — idealmente no index.php,
// logo após o require do config.php, para cobrir também páginas sem header.php.
// Throttle de 60s para não fazer UPDATE a cada reload/AJAX.

if (!function_exists('registrarUltimoAcesso')) {
    /**
     * @param PDO $pdo
     * @param int $janelaSegundos  Mínimo entre updates da mesma sessão (padrão 60s)
     */
    function registrarUltimoAcesso(PDO $pdo, int $janelaSegundos = 60): void
    {
        if (empty($_SESSION['usuario_id'])) return;

        $agora  = time();
        $ultimo = (int)($_SESSION['ultimo_acesso_tick'] ?? 0);

        if ($agora - $ultimo < $janelaSegundos) return;

        try {
            $st = $pdo->prepare('UPDATE usuarios SET ultimo_acesso = NOW() WHERE id = ?');
            $st->execute([(int)$_SESSION['usuario_id']]);
            $_SESSION['ultimo_acesso_tick'] = $agora;
        } catch (Throwable $e) {
            // Nunca deve quebrar o request por causa disso
            error_log('[session_tracker] ' . $e->getMessage());
        }
    }
}

// ============================================================
// Captura $pdo de qualquer escopo:
//   1) local (quando incluído dentro de um método que tem $pdo)
//   2) global (quando incluído no index.php ou numa view solta)
// Isso evita o bug em que só o admin registrava acesso — porque
// apenas as páginas cujo método fazia "global $pdo" funcionavam.
// ============================================================
$__pdo_tracker = null;

if (isset($pdo) && $pdo instanceof PDO) {
    $__pdo_tracker = $pdo;
} elseif (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
    $__pdo_tracker = $GLOBALS['pdo'];
}

if ($__pdo_tracker !== null) {
    registrarUltimoAcesso($__pdo_tracker);
}

unset($__pdo_tracker);