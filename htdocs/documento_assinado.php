<?php
// Abre (ou descarrega) um documento assinado arquivado. Os ficheiros não têm acesso direto:
// passam sempre por aqui, com sessão iniciada e permissão para o tipo de documento.
session_start();
require_once 'db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/documentos_assinados_comum.php';

// REGRA DE OURO 1: Validação de sessão
if (!isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }

// REGRA DE OURO 5: ID validado como inteiro
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { http_response_code(400); exit('Documento inválido.'); }

$perfil_user = $_SESSION['perfil'] ?? '';
$is_admin = in_array($perfil_user, ['admin', 'administrativo']);
$stmt_perm = $pdo->prepare("SELECT modulo FROM permissoes WHERE grupo = :perfil AND pode_aceder = 1");
$stmt_perm->execute(['perfil' => $perfil_user]);
$meus_acessos = $stmt_perm->fetchAll(PDO::FETCH_COLUMN);

try {
    $st = $pdo->prepare("SELECT * FROM documentos_assinados WHERE id = ?");
    $st->execute([$id]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
} catch (Exception $ex) { $d = false; }
if (!$d) { http_response_code(404); exit('Documento não encontrado.'); }

// REGRA DE OURO 2: só quem tem acesso ao módulo do documento
if (!daPodeAceder($d['tipo'], $is_admin, $meus_acessos)) { header("Location: index.php?erro=sem_permissao"); exit; }

$caminho = DA_PASTA . basename($d['nome_servidor']);
if (!is_file($caminho)) { http_response_code(404); exit('O ficheiro deste documento não está no servidor.'); }

$mime = isset(DA_MIME[$d['mime']]) ? $d['mime'] : 'application/octet-stream';
$nome = preg_replace('/[\r\n"]+/', '', $d['nome_original']);
$descarregar = isset($_GET['descarregar']);
while (ob_get_level()) ob_end_clean();
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($caminho));
header('Content-Disposition: ' . ($descarregar ? 'attachment' : 'inline') . '; filename="' . str_replace(['\\', '/'], '_', $nome) . '"; filename*=UTF-8\'\'' . rawurlencode($nome));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0, must-revalidate');
readfile($caminho);
exit;
