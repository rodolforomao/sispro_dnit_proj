<?php
// app/public/banco.php

require_once __DIR__ . '/config.php';
require_once APP_PATH . '/Controllers/BancoController.php';
require_once APP_PATH . '/Services/SqlParser.php';

if (!isset($_SESSION['usuario_id'])) {
    header('Location: login');
    exit;
}

$controller = new BancoController($pdo);
$action = isset($_GET['action']) ? $_GET['action'] : 'estrutura';

switch ($action) {
    case 'ver':         $controller->verTabela(); break;
    case 'exportar':    $controller->exportar(); break;
    case 'diff':        $controller->diff(); break;
    case 'criar':       $controller->criar(); break;
    case 'criar_exec':  $controller->criarExecutar(); break;
    case 'preview_ddl': $controller->previewDdl(); break;
    default:            $controller->index(); break;
}