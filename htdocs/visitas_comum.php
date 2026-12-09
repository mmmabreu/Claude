<?php
// =====================================================================
// VISITAS E REUNIÕES — funções comuns (visita_form.php, visitas.php, visita_pdf.php)
// - tipo_registo: cliente (visita comercial) | reuniao_empresa (reunião comercial na empresa) |
//   orcamento (acompanhamento de orçamento) | obra (acompanhamento de obra) | reuniao (reunião de obra).
//   Antes, a reunião de obra era reconhecida pela palavra «Reunião» no assunto; os registos antigos
//   são preenchidos com o tipo que já tinham.
// - Nunca perder dados: antes de apagar uma visita / chamada fica uma cópia em visitas_arquivo.
// =====================================================================

function visitasMigrarTipo($pdo) {
    static $feito = false;
    if ($feito) return;
    $feito = true;
    try {
        $c = $pdo->query("SHOW COLUMNS FROM visitas LIKE 'tipo_registo'");
        if ($c !== false && $c->rowCount() == 0) {
            $pdo->exec("ALTER TABLE visitas ADD COLUMN tipo_registo VARCHAR(30) NULL");
            $pdo->exec("UPDATE visitas SET tipo_registo = CASE
                            WHEN id_obra IS NOT NULL AND assunto LIKE '%Reunião%' THEN 'reuniao'
                            WHEN id_obra IS NOT NULL THEN 'obra'
                            WHEN id_orcamento IS NOT NULL THEN 'orcamento'
                            ELSE 'cliente' END
                        WHERE tipo_registo IS NULL");
        }
    } catch (Exception $e) { error_log('visitas_comum.php (migrar): ' . $e->getMessage()); }
}

// Tipo de um registo (pela coluna; nos registos sem coluna preenchida, pelo critério antigo)
function visitaTipo($v) {
    $t = $v['tipo_registo'] ?? '';
    if (in_array($t, ['cliente', 'reuniao_empresa', 'orcamento', 'obra', 'reuniao'], true)) return $t;
    if (!empty($v['id_obra'])) return (stripos((string)($v['assunto'] ?? ''), 'Reunião') !== false) ? 'reuniao' : 'obra';
    if (!empty($v['id_orcamento'])) return 'orcamento';
    return 'cliente';
}

// Cópia antes de apagar (CREATE TABLE fora de transações: faz commit implícito)
function visitasCriarArquivo($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS visitas_arquivo (
        id INT AUTO_INCREMENT PRIMARY KEY,
        origem VARCHAR(30) NOT NULL,
        id_registo INT NOT NULL,
        dados_json LONGTEXT NOT NULL,
        filhos_json LONGTEXT NULL,
        arquivado_por INT NULL,
        arquivado_em DATETIME NOT NULL,
        INDEX (origem, id_registo)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function visitasArquivar($pdo, $tabela, $id, array $filhas = []) {
    $st = $pdo->prepare("SELECT * FROM $tabela WHERE id = ?");
    $st->execute([(int)$id]);
    $reg = $st->fetch(PDO::FETCH_ASSOC);
    if (!$reg) return false;
    $filhos = [];
    foreach ($filhas as $tab => $col) {
        try { $sf = $pdo->prepare("SELECT * FROM $tab WHERE $col = ?"); $sf->execute([(int)$id]); $filhos[$tab] = $sf->fetchAll(PDO::FETCH_ASSOC); }
        catch (Exception $e) { /* tabela pode não existir */ }
    }
    $jf = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    $pdo->prepare("INSERT INTO visitas_arquivo (origem, id_registo, dados_json, filhos_json, arquivado_por, arquivado_em) VALUES (?, ?, ?, ?, ?, NOW())")
        ->execute([$tabela, (int)$id, json_encode($reg, $jf), json_encode($filhos, $jf), (int)($_SESSION['user_id'] ?? 0)]);
    return true;
}
