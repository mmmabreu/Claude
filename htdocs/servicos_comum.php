<?php
// =====================================================================
// SERVIÇOS — funções comuns (servico_form.php, servicos.php, servico_pdf.php)
// - Colunas novas: fotos (lista JSON de ficheiros em imagens/) e assistencia_remota (0/1).
// - Nunca perder dados: antes de alterar ou apagar um serviço fica uma cópia em servicos_arquivo;
//   as fotografias retiradas passam para imagens/arquivo/ (não são apagadas).
// =====================================================================

function servicosMigrar($pdo) {
    static $feito = false;
    if ($feito) return;
    $feito = true;
    try {
        $cols = ['fotos' => "TEXT NULL", 'assistencia_remota' => "TINYINT(1) NOT NULL DEFAULT 0",
                 'valor_faturado' => "DECIMAL(10,2) NULL DEFAULT NULL"];   // valor da fatura ao cliente (sem IVA)
        foreach ($cols as $c => $def) {
            if (!$pdo->query("SHOW COLUMNS FROM servicos LIKE '$c'")->fetch()) $pdo->exec("ALTER TABLE servicos ADD COLUMN $c $def");
        }
    } catch (Exception $e) { error_log('servicos_comum.php (migrar): ' . $e->getMessage()); }
}

// Número decimal escrito em PT ("1.234,50", "12,5") ou com ponto → float; vazio → null
function servicosNumero($v) {
    $v = trim((string)$v);
    if ($v === '') return null;
    if (strpos($v, ',') !== false) $v = str_replace(['.', ','], ['', '.'], $v);
    return is_numeric($v) ? (float)$v : null;
}
// Custo dos materiais de um serviço = soma de quantidade × preço unitário (sem IVA) de cada linha
function servicosCustoMateriais($servico) {
    $m = is_array($servico) ? json_decode((string)($servico['materiais'] ?? '[]'), true) : null;
    $t = 0.0;
    foreach (is_array($m) ? $m : [] as $l) {
        $q = servicosNumero($l['qtd'] ?? ''); $p = servicosNumero($l['preco'] ?? '');
        if ($q !== null && $p !== null) $t += $q * $p;
    }
    return $t;
}

// Cópia do serviço antes de o alterar / apagar (CREATE TABLE fora de transações: faz commit implícito)
function servicosCriarArquivo($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS servicos_arquivo (
        id INT AUTO_INCREMENT PRIMARY KEY,
        id_servico INT NOT NULL,
        acao VARCHAR(20) NOT NULL,
        dados_json LONGTEXT NOT NULL,
        arquivado_por INT NULL,
        arquivado_em DATETIME NOT NULL,
        INDEX (id_servico)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function servicosArquivar($pdo, $id, $acao) {
    $st = $pdo->prepare("SELECT * FROM servicos WHERE id = ?");
    $st->execute([(int)$id]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) return false;
    $pdo->prepare("INSERT INTO servicos_arquivo (id_servico, acao, dados_json, arquivado_por, arquivado_em) VALUES (?, ?, ?, ?, NOW())")
        ->execute([(int)$id, $acao, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), (int)($_SESSION['user_id'] ?? 0)]);
    return true;
}

// Fotografias retiradas: passam para imagens/arquivo/ (nunca se usa um caminho vindo do browser)
function servicosArquivarFoto($nome) {
    $nome = basename((string)$nome);
    if ($nome === '' || $nome === '.' || $nome === '..') return;
    $origem = __DIR__ . '/imagens/' . $nome;
    if (!is_file($origem)) return;
    if (!is_dir(__DIR__ . '/imagens/arquivo')) @mkdir(__DIR__ . '/imagens/arquivo', 0755, true);
    if (!@rename($origem, __DIR__ . '/imagens/arquivo/' . date('Ymd_His') . '_' . $nome)) error_log('servicos: não foi possível arquivar a foto ' . $nome);
}

function servicosFotos($servico) {
    $l = json_decode((string)($servico['fotos'] ?? ''), true);
    return is_array($l) ? array_values(array_filter(array_map('basename', $l), 'strlen')) : [];
}

// Motivo de uma fotografia não ter sido recebida pelo servidor
function servicosErroUpload($codigo, $nome) {
    $nome = basename((string)$nome);
    if ($codigo === UPLOAD_ERR_INI_SIZE || $codigo === UPLOAD_ERR_FORM_SIZE) return "\"$nome\" é maior do que o servidor aceita (" . ini_get('upload_max_filesize') . ").";
    if ($codigo === UPLOAD_ERR_PARTIAL) return "\"$nome\" chegou incompleta (a ligação falhou a meio).";
    if ($codigo === UPLOAD_ERR_NO_FILE) return '';
    return "\"$nome\" não foi recebida (erro $codigo).";
}
