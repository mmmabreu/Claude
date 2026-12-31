<?php
// =====================================================================
// DOCUMENTOS ASSINADOS — arquivo de documentos impressos, assinados e digitalizados
// (PDF ou fotografia tirada com o telemóvel). Comum a vários módulos: o tipo diz a que
// registo pertence (ex.: 'cctv_declaracao' → termos_cctv.id).
// Os ficheiros ficam em documentos_assinados/ (bloqueada pelo .htaccess); só se abrem
// por documento_assinado.php, com sessão iniciada.
// NUNCA PERDER DADOS: carregar outro ficheiro não apaga o anterior (fica «Substituído»).
// =====================================================================

define('DA_PASTA', __DIR__ . '/documentos_assinados/');
define('DA_MAX_BYTES', 20 * 1024 * 1024);   // 20 MB (sujeito também aos limites do alojamento)
// Tipos de documento e quem os pode ver (módulos da matriz de permissões; admin/administrativo veem tudo)
const DA_TIPOS = [
    'cctv_declaracao' => ['nome' => 'Declaração de Instalação CCTV (assinada)', 'modulos' => ['termos', 'termos_cctv'], 'voltar' => 'termos_cctv.php'],
];
const DA_MIME = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

function daPreparar($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS documentos_assinados (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tipo VARCHAR(40) NOT NULL,
        id_registo INT NOT NULL,
        nome_original VARCHAR(255) NOT NULL,
        nome_servidor VARCHAR(100) NOT NULL,
        mime VARCHAR(60) NOT NULL,
        tamanho INT NOT NULL DEFAULT 0,
        data_assinatura DATE NULL,
        observacoes VARCHAR(255) NULL,
        estado VARCHAR(20) NOT NULL DEFAULT 'Ativo',
        carregado_por INT NULL,
        carregado_em DATETIME NOT NULL,
        substituido_em DATETIME NULL,
        KEY idx_registo (tipo, id_registo, estado)
    ) DEFAULT CHARSET=utf8mb4");
    if (!is_dir(DA_PASTA)) @mkdir(DA_PASTA, 0755, true);
    if (is_dir(DA_PASTA) && !is_file(DA_PASTA . '.htaccess')) {
        @file_put_contents(DA_PASTA . '.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
    if (is_dir(DA_PASTA) && !is_file(DA_PASTA . 'index.html')) @file_put_contents(DA_PASTA . 'index.html', '');
}

// Pode ver / arquivar documentos deste tipo?
function daPodeAceder($tipo, $is_admin, array $meus_acessos) {
    if (!isset(DA_TIPOS[$tipo])) return false;
    return $is_admin || (bool)array_intersect(DA_TIPOS[$tipo]['modulos'], $meus_acessos);
}

// Documento ativo de cada registo: [id_registo => linha]
function daAtivos($pdo, $tipo, array $ids) {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $st = $pdo->prepare("SELECT * FROM documentos_assinados WHERE tipo = ? AND estado = 'Ativo' AND id_registo IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY id");
    $st->execute(array_merge([$tipo], $ids));
    $res = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) $res[(int)$d['id_registo']] = $d;
    return $res;
}

// Número de versões anteriores (substituídas) de cada registo: [id_registo => n]
function daNumAnteriores($pdo, $tipo, array $ids) {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $st = $pdo->prepare("SELECT id_registo, COUNT(*) FROM documentos_assinados WHERE tipo = ? AND estado = 'Substituído' AND id_registo IN (" . implode(',', array_fill(0, count($ids), '?')) . ") GROUP BY id_registo");
    $st->execute(array_merge([$tipo], $ids));
    return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
}

// Grava o ficheiro carregado ($_FILES[...]) e devolve o id. Lança Exception com a mensagem para o utilizador.
function daGuardar($pdo, $tipo, $id_registo, array $f, $data_assinatura = null, $observacoes = '') {
    if (!isset(DA_TIPOS[$tipo])) throw new Exception('Tipo de documento desconhecido.');
    $err = $f['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err !== UPLOAD_ERR_OK) {
        $msg = [UPLOAD_ERR_INI_SIZE => 'é maior do que o servidor aceita', UPLOAD_ERR_FORM_SIZE => 'é demasiado grande',
                UPLOAD_ERR_PARTIAL => 'chegou incompleto', UPLOAD_ERR_NO_FILE => 'não foi escolhido'];
        throw new Exception('O ficheiro ' . ($msg[$err] ?? 'não foi recebido (código ' . (int)$err . ')') . '.');
    }
    if (!is_uploaded_file($f['tmp_name'])) throw new Exception('O ficheiro não foi recebido.');
    $tam = (int)filesize($f['tmp_name']);
    if ($tam <= 0) throw new Exception('O ficheiro está vazio.');
    if ($tam > DA_MAX_BYTES) throw new Exception('O ficheiro tem ' . number_format($tam / 1048576, 1, ',', '') . ' MB; o máximo é ' . (DA_MAX_BYTES / 1048576) . ' MB.');
    // O tipo vem do conteúdo do ficheiro (não do nome nem do que o navegador diz)
    $mime = '';
    if (function_exists('finfo_open')) { $fi = finfo_open(FILEINFO_MIME_TYPE); $mime = (string)finfo_file($fi, $f['tmp_name']); finfo_close($fi); }
    if ($mime === '' || $mime === 'application/octet-stream') {
        $ini = (string)file_get_contents($f['tmp_name'], false, null, 0, 12);
        if (strncmp($ini, '%PDF', 4) === 0) $mime = 'application/pdf';
        elseif (strncmp($ini, "\xFF\xD8\xFF", 3) === 0) $mime = 'image/jpeg';
        elseif (strncmp($ini, "\x89PNG", 4) === 0) $mime = 'image/png';
        elseif (substr($ini, 0, 4) === 'RIFF' && substr($ini, 8, 4) === 'WEBP') $mime = 'image/webp';
    }
    if (!isset(DA_MIME[$mime])) throw new Exception('Só se aceitam PDF ou fotografias (JPG, PNG, WEBP). Nas fotografias do iPhone em HEIC, escolha «Mais compatível» na câmara ou exporte para JPG.');
    daPreparar($pdo);
    $nome_srv = $tipo . '_' . (int)$id_registo . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . DA_MIME[$mime];
    if (!move_uploaded_file($f['tmp_name'], DA_PASTA . $nome_srv)) throw new Exception('Não foi possível gravar o ficheiro no servidor.');
    $nome_orig = mb_substr(trim(basename(str_replace('\\', '/', (string)($f['name'] ?? '')))), 0, 255) ?: ('documento.' . DA_MIME[$mime]);
    $data_ass = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$data_assinatura) ? $data_assinatura : null;
    try {
        $pdo->beginTransaction();
        // O documento anterior não é apagado: passa a «Substituído»
        $pdo->prepare("UPDATE documentos_assinados SET estado = 'Substituído', substituido_em = NOW() WHERE tipo = ? AND id_registo = ? AND estado = 'Ativo'")
            ->execute([$tipo, (int)$id_registo]);
        $pdo->prepare("INSERT INTO documentos_assinados (tipo, id_registo, nome_original, nome_servidor, mime, tamanho, data_assinatura, observacoes, estado, carregado_por, carregado_em)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Ativo', ?, NOW())")
            ->execute([$tipo, (int)$id_registo, $nome_orig, $nome_srv, $mime, $tam, $data_ass, mb_substr(trim((string)$observacoes), 0, 255) ?: null, $_SESSION['user_id'] ?? null]);
        $id = (int)$pdo->lastInsertId();
        $pdo->commit();
        return $id;
    } catch (Exception $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        @unlink(DA_PASTA . $nome_srv);
        error_log('documentos_assinados (guardar): ' . $ex->getMessage());
        throw new Exception('Não foi possível registar o documento.');
    }
}
