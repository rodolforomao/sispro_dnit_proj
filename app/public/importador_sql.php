<?php
// app/public/importador_sql.php

require_once __DIR__ . '/config.php';
require_once APP_PATH . '/Controllers/ImportadorController.php';
require_once APP_PATH . '/Services/SqlParser.php';
require_once APP_PATH . '/Services/SqlValidator.php';

if (!isset($_SESSION['usuario_id'])) {
    header('Location: login');
    exit;
}

$controller = new ImportadorController($pdo);
$action = isset($_GET['action']) ? $_GET['action'] : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'preview') {
    $controller->preview();
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'executar') {
    $controller->executar();
} else {
    $controller->index();
}