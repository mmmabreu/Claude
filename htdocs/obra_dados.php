<?php
// =====================================================================
// DADOS DA OBRA — tudo o que está ligado a uma obra, e UNIFICAR DUAS OBRAS NUMA SÓ
// Escolhendo só uma obra: lista todos os documentos e dados ligados a ela (com ligação para abrir cada um).
// Escolhendo também uma obra duplicada: mostra as duas lado a lado e permite unificar.
// Unificar: para quando a mesma obra foi aberta duas vezes (ex.: aberta à mão e depois outra vez ao adjudicar
// o orçamento). Fica a obra do orçamento (A); tudo o que está na obra duplicada (B) passa para A.
// 1. Mostra lado a lado o que cada obra tem, em TODAS as tabelas da base de dados com coluna de obra
//    (id_obra / obra_id) e nos documentos que guardam o número 26xxxx (termos, visitas, vistorias…).
// 2. Só com a password de segurança: passa tudo de B para A, troca o número de B pelo de A nos
//    documentos, recalcula as despesas automáticas dos dias com relatórios e marca B como «Anulada».
// NUNCA PERDER DADOS: cada linha mudada fica registada em obras_unificacoes (tabela, linha, valor
// antigo e novo; as despesas automáticas recalculadas ficam copiadas em JSON) — dá para desfazer.
// A obra B não é apagada: fica copiada em obras_arquivo e com o estado «Anulada».
// =====================================================================
session_start();
require_once 'db.php';

// REGRA DE OURO 1: Validação de sessão
if (!isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }

require_once __DIR__ . '/functions.php';   // funções comuns (registo, CSRF, NIF, datas)
require_once 'obra_rotulo_comum.php';       // obras nas listas: nº | cliente | obra (com pesquisa)
require_once 'relatorios_comum.php';        // relatoriosRecalcularDespesas()

// REGRA DE OURO 2: só admin / administrativo (mexe em documentos de várias áreas)
$perfil_user = $_SESSION['perfil'] ?? '';
$is_admin = in_array($perfil_user, ['admin', 'administrativo']);
if (!$is_admin) { header("Location: index.php?erro=sem_permissao"); exit; }

// REGRA DE OURO 3: primeiro nome
$primeiro_nome = explode(' ', trim($_SESSION['nome'] ?? 'Utilizador'))[0];

// REGRA DE OURO 5: IDs validados como inteiros
$id_a = filter_input(INPUT_GET, 'manter', FILTER_VALIDATE_INT) ?: 0;
$id_b = filter_input(INPUT_GET, 'juntar', FILTER_VALIDATE_INT) ?: 0;

// ---------------------------------------------------------------------
// Descobrir as ligações na base de dados real
// ---------------------------------------------------------------------
$EXCLUIR = ['obras', 'obras_arquivo', 'obras_unificacoes', 'correcoes_arquivo', 'arquivo_tabelas_apagadas', 'configuracoes'];
$COLS_OBRA = ['id_obra', 'obra_id'];
$COLS_NUMERO = ['referencia_obra', 'referencia_termo', 'referencia_visita', 'numero_relatorio', 'referencia'];
// Colunas que dão uma ideia de cada linha (as primeiras que existirem na tabela)
$COLS_RESUMO = ['data_relatorio', 'data_despesa', 'data', 'data_inspecao', 'data_emissao', 'data_auto', 'data_documento', 'data_inicio',
                'numero_auto', 'num_documento', 'numero_relatorio', 'referencia_termo', 'referencia_visita',
                'descricao', 'designacao', 'nome', 'assunto', 'tipo_despesa', 'tipo', 'chave', 'valor', 'total_horas', 'origem', 'estado'];

function tabelaArquivo($t) { return (bool)preg_match('/(_arquivo|_hist|_historico|_log)$/', $t); }

function ligacoesBD($pdo, $EXCLUIR, $COLS_OBRA, $COLS_NUMERO) {
    $st = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION");
    $cols = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $cols[$r['TABLE_NAME']][] = $r['COLUMN_NAME'];
    $por_obra = []; $por_numero = [];
    foreach ($cols as $t => $cs) {
        if (in_array($t, $EXCLUIR, true) || !preg_match('/^[A-Za-z0-9_]+$/', $t)) continue;
        foreach ($cs as $c) {
            if (in_array($c, $COLS_OBRA, true)) $por_obra[] = [$t, $c, $cs];
            // O número do orçamento nunca muda (é o da obra A); os arquivos/históricos também não
            if (in_array($c, $COLS_NUMERO, true) && $t !== 'orcamentos' && !tabelaArquivo($t)) $por_numero[] = [$t, $c, $cs];
        }
    }
    return [$por_obra, $por_numero];
}

function resumoLinha($r, $cs, $COLS_RESUMO, $excluir_col) {
    $p = [];
    foreach ($COLS_RESUMO as $c) {
        if ($c === $excluir_col || !in_array($c, $cs, true) || !isset($r[$c]) || $r[$c] === '') continue;
        $v = (string)$r[$c];
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $v)) $v = date('d/m/Y', strtotime($v));
        $p[] = mb_strimwidth($v, 0, 60, '…');
        if (count($p) >= 4) break;
    }
    return ($p ? implode(' · ', $p) : '');
}

function obraLer($pdo, $id) {
    if (!$id) return null;
    $st = $pdo->prepare("SELECT o.*, c.nome AS cliente_nome FROM obras o LEFT JOIN clientes c ON c.id = o.id_cliente WHERE o.id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

$mensagem = ''; $tipo_mensagem = '';
if (isset($_GET['feito'])) { $mensagem = "Obras unificadas. A obra duplicada ficou «Anulada» e tudo o que tinha passou para a obra do orçamento."; $tipo_mensagem = 'sucesso'; }

// ---------------------------------------------------------------------
// UNIFICAR (POST)
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id_a = filter_input(INPUT_POST, 'manter', FILTER_VALIDATE_INT) ?: 0;
    $id_b = filter_input(INPUT_POST, 'juntar', FILTER_VALIDATE_INT) ?: 0;
    try {
        // REGRA DE OURO 7: token CSRF
        if (!validar_csrf_token($_POST['csrf_token'] ?? '')) throw new Exception("A sessão expirou. Atualize a página e tente de novo.");
        $pass_config = $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'password_apagar' LIMIT 1")->fetchColumn();
        $pass = (string)($_POST['pass_seguranca'] ?? '');
        if ($pass === '' || !hash_equals((string)$pass_config, $pass)) throw new Exception("Password de segurança incorreta. Nada foi alterado.");
        $A = obraLer($pdo, $id_a); $B = obraLer($pdo, $id_b);
        if (!$A || !$B || $id_a === $id_b) throw new Exception("Escolha duas obras diferentes.");
        $num_a = trim((string)$A['referencia_obra']); $num_b = trim((string)$B['referencia_obra']);

        // Tabela do registo (criada fora da transação: CREATE TABLE fecha transações no MySQL)
        $pdo->exec("CREATE TABLE IF NOT EXISTS obras_unificacoes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            id_obra_mantida INT NOT NULL, id_obra_juntada INT NOT NULL,
            tabela VARCHAR(100) NOT NULL, coluna VARCHAR(100) NOT NULL, id_linha VARCHAR(40) NULL,
            valor_antigo VARCHAR(100) NULL, valor_novo VARCHAR(100) NULL, nota VARCHAR(255) NULL,
            dados_json LONGTEXT NULL, feito_por INT NULL, feito_em DATETIME NOT NULL,
            INDEX (id_obra_juntada), INDEX (id_obra_mantida)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS obras_arquivo (
            id INT AUTO_INCREMENT PRIMARY KEY, id_obra INT NOT NULL, acao VARCHAR(20) NOT NULL DEFAULT 'apagada',
            dados_json LONGTEXT NOT NULL, planeamento_json LONGTEXT NULL, arquivado_por INT NULL, arquivado_em DATETIME NOT NULL, INDEX (id_obra)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        [$por_obra, $por_numero] = ligacoesBD($pdo, $EXCLUIR, $COLS_OBRA, $COLS_NUMERO);
        $uid = (int)$_SESSION['user_id'];
        $log = $pdo->prepare("INSERT INTO obras_unificacoes (id_obra_mantida, id_obra_juntada, tabela, coluna, id_linha, valor_antigo, valor_novo, nota, dados_json, feito_por, feito_em) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())");
        $ficaram = []; $movidas = 0; $datas_rel = [];

        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO obras_arquivo (id_obra, acao, dados_json, arquivado_por, arquivado_em) VALUES (?, 'unificada', ?, ?, NOW())")
            ->execute([$id_b, json_encode($B, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $uid]);

        // 1. Linhas ligadas à obra B → obra A (uma a uma, para uma repetida não estragar as outras)
        foreach ($por_obra as [$t, $c, $cs]) {
            $tem_id = in_array('id', $cs, true);
            if ($t === 'relatorios_obra' && in_array('data_relatorio', $cs, true)) {
                $st = $pdo->prepare("SELECT DISTINCT data_relatorio FROM relatorios_obra WHERE `$c` = ?");
                $st->execute([$id_b]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) if ($d) $datas_rel[$d] = true;
            }
            if ($tem_id) {
                $st = $pdo->prepare("SELECT id FROM `$t` WHERE `$c` = ?");
                $st->execute([$id_b]);
                $up = $pdo->prepare("UPDATE `$t` SET `$c` = ? WHERE id = ? AND `$c` = ?");
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $lid) {
                    $pdo->exec("SAVEPOINT linha");
                    try {
                        $up->execute([$id_a, $lid, $id_b]);
                        $log->execute([$id_a, $id_b, $t, $c, (string)$lid, (string)$id_b, (string)$id_a, null, null, $uid, ]);
                        $movidas++;
                    } catch (PDOException $e) {
                        $pdo->exec("ROLLBACK TO SAVEPOINT linha");
                        $ficaram[] = "$t (linha $lid): já existe igual na obra do orçamento — ficou na obra duplicada";
                    }
                }
            } else {
                $pdo->exec("SAVEPOINT linha");
                try {
                    $up = $pdo->prepare("UPDATE `$t` SET `$c` = ? WHERE `$c` = ?");
                    $up->execute([$id_a, $id_b]);
                    if ($up->rowCount()) { $log->execute([$id_a, $id_b, $t, $c, null, (string)$id_b, (string)$id_a, $up->rowCount() . ' linha(s) sem id', null, $uid]); $movidas += $up->rowCount(); }
                } catch (PDOException $e) {
                    $pdo->exec("ROLLBACK TO SAVEPOINT linha");
                    $ficaram[] = "$t: não foi possível passar (linhas repetidas) — ficou na obra duplicada";
                }
            }
        }

        // 2. Documentos com o número da obra B → número da obra A
        if ($num_b !== '' && $num_a !== '' && $num_a !== $num_b) {
            foreach ($por_numero as [$t, $c, $cs]) {
                if (!in_array('id', $cs, true)) continue;
                $st = $pdo->prepare("SELECT id FROM `$t` WHERE `$c` = ?");
                $st->execute([$num_b]);
                $up = $pdo->prepare("UPDATE `$t` SET `$c` = ? WHERE id = ? AND `$c` = ?");
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $lid) {
                    $pdo->exec("SAVEPOINT linha");
                    try {
                        $up->execute([$num_a, $lid, $num_b]);
                        $log->execute([$id_a, $id_b, $t, $c, (string)$lid, $num_b, $num_a, 'número', null, $uid]);
                        $movidas++;
                    } catch (PDOException $e) {
                        $pdo->exec("ROLLBACK TO SAVEPOINT linha");
                        $ficaram[] = "$t (linha $lid): o número não pôde ser trocado";
                    }
                }
            }
        }

        // 3. Despesas automáticas dos dias com relatórios (mão de obra, refeição, km da carrinha partilhada)
        foreach (array_keys($datas_rel) as $d) {
            $st = $pdo->prepare("SELECT * FROM obra_despesas WHERE obra_id = ? AND data_despesa = ? AND origem = 'Relatório'");
            $st->execute([$id_a, $d]);
            $antes = $st->fetchAll(PDO::FETCH_ASSOC);
            $log->execute([$id_a, $id_b, 'obra_despesas', 'obra_id', null, null, null, "despesas automáticas de $d recalculadas (as anteriores estão em dados_json)",
                json_encode($antes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $uid]);
            relatoriosRecalcularDespesas($pdo, $id_a, $d);
        }

        // 4. Obra B fica anulada (não se apaga)
        $pdo->prepare("UPDATE obras SET estado = 'Anulada' WHERE id = ?")->execute([$id_b]);
        $log->execute([$id_a, $id_b, 'obras', 'estado', (string)$id_b, (string)$B['estado'], 'Anulada', 'obra duplicada anulada (unificada em ' . $num_a . ')', null, $uid]);
        $pdo->commit();

        registrarLog($pdo, "Unificou a obra #$id_b ($num_b) na obra #$id_a ($num_a): $movidas linha(s)", "Obras");
        $_SESSION['unificar_ficaram'] = $ficaram;
        header("Location: obra_dados.php?manter=$id_a&juntar=$id_b&feito=1&n=$movidas");
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('obra_dados.php: ' . $e->getMessage());
        $mensagem = ($e instanceof PDOException) ? "Não foi possível unificar (nada foi alterado). Detalhe: " . $e->getMessage() : $e->getMessage();
        $tipo_mensagem = 'erro';
    }
}
$ficaram_aviso = $_SESSION['unificar_ficaram'] ?? [];
unset($_SESSION['unificar_ficaram']);

// ---------------------------------------------------------------------
// COMPARAÇÃO (o que tem cada obra)
// ---------------------------------------------------------------------
$obras = $pdo->query("SELECT o.id, o.nome, o.referencia_obra, o.estado, c.nome AS cliente_nome FROM obras o LEFT JOIN clientes c ON c.id = o.id_cliente ORDER BY o.referencia_obra DESC, o.id DESC")->fetchAll(PDO::FETCH_ASSOC);
$A = obraLer($pdo, $id_a); $B = obraLer($pdo, $id_b);

$comparacao = [];
$orc_de = [];
if ($B && $id_a === $id_b) $B = null;
$LADOS = $B ? ['A' => $A, 'B' => $B] : ['A' => $A];
if ($A) {
    [$por_obra, $por_numero] = ligacoesBD($pdo, $EXCLUIR, $COLS_OBRA, $COLS_NUMERO);
    $grupos = [];
    foreach ($por_obra as [$t, $c, $cs]) $grupos[] = [$t, $c, $cs, 'obra'];
    foreach ($por_numero as [$t, $c, $cs]) $grupos[] = [$t, $c, $cs, 'numero'];
    $vistos = [];   // a mesma linha ligada pela obra e pelo número só aparece uma vez
    foreach ($grupos as [$t, $c, $cs, $tipo]) {
        $linhas = ['A' => [], 'B' => []];
        foreach ($LADOS as $k => $ob) {
            $valor = $tipo === 'obra' ? (int)$ob['id'] : trim((string)$ob['referencia_obra']);
            if ($valor === '' || $valor === 0) continue;
            $ord = in_array('id', $cs, true) ? 'ORDER BY id' : '';
            $st = $pdo->prepare("SELECT * FROM `$t` WHERE `$c` = ? $ord LIMIT 200");
            $st->execute([$valor]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (isset($r['id'])) { if (isset($vistos[$k][$t][$r['id']])) continue; $vistos[$k][$t][$r['id']] = true; }
                $linhas[$k][] = ['#' . ($r['id'] ?? '?'), resumoLinha($r, $cs, $COLS_RESUMO, $c), ligacaoLinha($t, $r)];
            }
        }
        if ($linhas['A'] || $linhas['B']) $comparacao[] = ['t' => $t, 'c' => $c, 'tipo' => $tipo, 'arq' => tabelaArquivo($t), 'A' => $linhas['A'], 'B' => $linhas['B']];
    }
    // Orçamentos com o número de cada obra (o principal e os complementares «-C1»…) — só se mostram, nunca mudam
    $orc_linhas = ['A' => [], 'B' => []];
    foreach ($LADOS as $k => $ob) {
        $num = trim((string)$ob['referencia_obra']);
        $orc_de[$k] = null;
        if ($num === '') continue;
        $st = $pdo->prepare("SELECT * FROM orcamentos WHERE numero_orcamento = ? OR numero_orcamento LIKE ? ORDER BY id");
        $st->execute([$num, $num . '-C%']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['numero_orcamento'] === $num && !$orc_de[$k]) $orc_de[$k] = $r;
            $orc_linhas[$k][] = ['Nº ' . $r['numero_orcamento'], trim(($r['estado'] ?? '') . (isset($r['valor_total_liquido']) ? ' · ' . number_format((float)$r['valor_total_liquido'], 2, ',', ' ') . ' €' : '')), ligacaoLinha('orcamentos', $r)];
        }
    }
    if ($orc_linhas['A'] || $orc_linhas['B']) array_unshift($comparacao, ['t' => 'orcamentos', 'c' => 'numero_orcamento', 'tipo' => 'numero', 'arq' => false, 'A' => $orc_linhas['A'], 'B' => $orc_linhas['B'], 'fixo' => true]);
}
$NOMES = ['relatorios_obra' => 'Relatórios de obra', 'obra_despesas' => 'Despesas', 'autos' => 'Autos de medição', 'auto_itens' => 'Linhas dos autos',
          'obras_fame' => 'FAME (linhas)', 'obras_fames' => 'FAME', 'compras' => 'Compras', 'planeamento_linhas' => 'Planeamento', 'planeamento_dias' => 'Planeamento (dias)',
          'visitas' => 'Visitas / reuniões', 'equipamentos' => 'Equipamentos', 'equipamentos_movimentos' => 'Movimentos de equipamentos',
          'obras_material_fornecido' => 'Material fornecido', 'obras_material_fornecido_hist' => 'Material fornecido (histórico)',
          'termos_eletrico' => 'Termo elétrico', 'termos_scie' => 'Termo SCIE', 'termos_knx' => 'Termo KNX', 'termos_analise' => 'Termo de análise',
          'termos_cctv' => 'CCTV', 'termos_intrusao' => 'Alarme de intrusão', 'termos_acessos' => 'Controlo de acessos', 'termos_ited' => 'ITED', 'termos_pt' => 'Termo PT',
          'vistorias_quadros' => 'Vistoria de quadros', 'orcamentos' => 'Orçamentos', 'vistorias_instalacao' => 'Vistoria de instalação'];
// Página para abrir cada registo (só as que existem e abrem por ?id=)
function ligacaoLinha($t, $r) {
    static $PAG = ['relatorios_obra' => 'relatorio_form.php', 'autos' => 'auto_form.php', 'visitas' => 'visita_form.php', 'orcamentos' => 'orcamento_form.php',
        'termos_eletrico' => 'termo_eletrico_form.php', 'termos_scie' => 'termo_scie_form.php', 'termos_knx' => 'termos_knx_form.php', 'termos_analise' => 'termo_analise_form.php',
        'termos_cctv' => 'termo_cctv_form.php', 'termos_intrusao' => 'termo_intrusao_form.php', 'termos_acessos' => 'termos_acessos_form.php', 'termos_ited' => 'termo_ited_form.php',
        'termos_pt' => 'termo_pt_form.php', 'vistorias_quadros' => 'vistoria_quadros_form.php', 'vistorias_instalacao' => 'vistoria_instalacao_form.php'];
    if (empty($r['id']) || !isset($PAG[$t])) return '';
    return $PAG[$t] . '?id=' . (int)$r['id'];
}
function nomeTabela($t, $NOMES) { return $NOMES[$t] ?? ucfirst(str_replace('_', ' ', $t)); }
?>
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dados da obra | MAB</title>
    <!-- REGRA DE OURO 8 -->
    <link rel="icon" type="image/png" href="/mab.png">
    <link rel="apple-touch-icon" href="/mab.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: 'Segoe UI', Arial, sans-serif; background: #f4f6f9; color: #2c3e50; }
        .topbar { background: #fff; padding: 15px 30px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); display: flex; justify-content: space-between; align-items: center; }
        .topbar .logo { height: 35px; }
        .topbar-right { display: flex; align-items: center; gap: 12px; }
        .btn-back { width: 40px; height: 40px; border-radius: 50%; background: #f1f2f6; color: #2c3e50; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
        .btn-back:hover { background: #dfe4ea; }
        .user-menu { position: relative; }
        .user-btn { background: none; border: none; display: flex; align-items: center; gap: 8px; cursor: pointer; font-weight: 600; color: #2c3e50; font-size: 14px; font-family: inherit; }
        .user-avatar { width: 32px; height: 32px; border-radius: 50%; background: #b32a2a; color: #fff; display: flex; align-items: center; justify-content: center; }
        .dropdown-content { display: none; position: absolute; right: 0; top: 42px; background: #fff; min-width: 190px; box-shadow: 0 8px 25px rgba(0,0,0,0.1); border-radius: 10px; overflow: hidden; z-index: 50; }
        .dropdown-content.aberto { display: block; }
        .dropdown-content a { display: block; padding: 12px 16px; color: #2c3e50; text-decoration: none; font-size: 14px; }
        .dropdown-content a:hover { background: #f8f9fa; }
        .container { max-width: 1100px; margin: 26px auto; padding: 0 16px; }
        .card { background: #fff; border-radius: 12px; padding: 22px; box-shadow: 0 4px 15px rgba(0,0,0,0.04); margin-bottom: 18px; }
        h1 { font-size: 20px; margin: 0 0 6px; color: #b32a2a; }
        h2 { font-size: 15px; margin: 0 0 10px; }
        p, li { color: #576574; font-size: 14px; line-height: 1.5; }
        .escolha { display: grid; grid-template-columns: 1fr 1fr auto; gap: 14px; align-items: end; }
        .escolha label { font-weight: 700; font-size: 12px; color: #576574; display: block; margin-bottom: 6px; }
        select, input[type=password] { width: 100%; padding: 11px; border: 1px solid #dcdde1; border-radius: 8px; font-size: 14px; font-family: inherit; background: #fff; }
        .btn { background: #2c3e50; color: #fff; border: none; padding: 12px 18px; border-radius: 8px; font-weight: 700; cursor: pointer; font-size: 14px; white-space: nowrap; }
        .btn-unificar { background: #b32a2a; }
        .alert { padding: 14px 16px; border-radius: 8px; margin-bottom: 16px; font-size: 14px; }
        .alert-sucesso { background: #e8f8f5; color: #117a65; }
        .alert-erro { background: #fdedec; color: #b32a2a; }
        .alert-aviso { background: #fef5e7; color: #9a6400; }
        .cab-obras { display: grid; grid-template-columns: 220px 1fr 1fr; gap: 10px; margin-bottom: 8px; }
        .cab-obra { border-radius: 10px; padding: 12px; font-size: 13px; }
        .cab-obra b { display: block; font-size: 15px; margin-bottom: 2px; }
        .cab-a { background: #e8f8f5; border: 2px solid #27ae60; }
        .cab-b { background: #fdedec; border: 2px solid #e74c3c; }
        .linha-t { display: grid; grid-template-columns: 220px 1fr 1fr; gap: 10px; border-top: 1px solid #f1f2f6; padding: 10px 0; }
        .linha-t .nome { font-weight: 700; font-size: 13px; }
        .linha-t .nome small { display: block; font-weight: 400; color: #95a5a6; font-size: 11px; }
        .col ul { margin: 0; padding-left: 16px; }
        .col li { font-size: 12.5px; margin: 2px 0; }
        .col .vazio { color: #bdc3c7; font-size: 12px; font-style: italic; }
        .n { display: inline-block; min-width: 24px; padding: 1px 7px; border-radius: 10px; font-size: 11px; font-weight: 800; background: #f1f2f6; margin-bottom: 4px; }
        .col-b .n.tem { background: #e74c3c; color: #fff; }
        .cab-obras.uma, .linha-t.uma { grid-template-columns: 220px 1fr; }
        .col a { color: #2471a3; font-weight: 700; text-decoration: none; }
        .rotulo-m { display: none; font-size: 11px; font-weight: 800; color: #95a5a6; text-transform: uppercase; }
        @media (max-width: 760px) {
            .topbar { padding: 12px 16px; }
            .escolha { grid-template-columns: 1fr; }
            .cab-obras, .cab-obras.uma { grid-template-columns: 1fr; }
            .cab-obras > div:first-child { display: none; }
            .linha-t, .linha-t.uma { grid-template-columns: 1fr; border: 1px solid #e1e5ea; border-radius: 10px; padding: 10px 12px; margin-bottom: 10px; }
            .rotulo-m { display: block; }
        }
    </style>
</head>
<body>
    <header class="topbar">
        <a href="index.php"><img src="mab.png" alt="MAB" class="logo"></a>
        <div class="topbar-right">
            <a href="obras.php" class="btn-back" title="Voltar" aria-label="Voltar"><i class="fa-solid fa-arrow-left"></i></a>
            <div class="user-menu">
                <button type="button" class="user-btn" onclick="document.getElementById('menuUser').classList.toggle('aberto')">
                    <div class="user-avatar"><i class="fa-solid fa-user"></i></div>
                    <?= htmlspecialchars($primeiro_nome) ?>
                    <i class="fa-solid fa-chevron-down" style="font-size: 10px;"></i>
                </button>
                <div class="dropdown-content" id="menuUser">
                    <a href="perfil.php"><i class="fa-solid fa-id-badge" style="width:20px;"></i> O meu perfil</a>
                    <a href="configuracoes.php"><i class="fa-solid fa-gear" style="width:20px;"></i> Configurações</a>
                    <a href="index.php?logout=1" style="color: #e74c3c; border-top: 1px solid #f1f2f6;"><i class="fa-solid fa-right-from-bracket" style="width:20px;"></i> Sair</a>
                </div>
            </div>
        </div>
    </header>

    <div class="container">
        <?php if ($mensagem): ?>
            <div class="alert alert-<?= htmlspecialchars($tipo_mensagem) ?>"><?= htmlspecialchars($mensagem) ?><?= isset($_GET['n']) ? ' (' . (int)$_GET['n'] . ' linha(s) mudada(s))' : '' ?></div>
        <?php endif; ?>
        <?php if ($ficaram_aviso): ?>
            <div class="alert alert-aviso"><strong>Ficaram na obra duplicada (trate à mão):</strong><ul><?php foreach ($ficaram_aviso as $f): ?><li><?= htmlspecialchars($f) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>

        <div class="card">
            <h1><i class="fa-solid fa-folder-tree"></i> Dados da obra</h1>
            <p>Escolha uma obra para ver <strong>tudo o que está ligado a ela</strong> (relatórios, despesas, autos, FAME, material, compras,
               termos, visitas, orçamentos, planeamento…). Se a mesma obra foi aberta duas vezes, escolha também a obra <strong>duplicada</strong>:
               aparecem lado a lado e pode unificá-las na obra do orçamento (onde estão os autos e a FAME).</p>
            <form method="GET" class="escolha">
                <div>
                    <label>Obra</label>
                    <select name="manter" data-pesquisa-obra required>
                        <option value="">-- Escolha --</option>
                        <?php foreach ($obras as $o): ?><option value="<?= (int)$o['id'] ?>" <?= (int)$o['id'] === $id_a ? 'selected' : '' ?>><?= htmlspecialchars(obraRotulo($o['referencia_obra'], $o['cliente_nome'], $o['nome']) . ($o['estado'] === 'Anulada' ? ' (anulada)' : '')) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Obra duplicada a juntar (opcional)</label>
                    <select name="juntar" data-pesquisa-obra>
                        <option value="">-- Nenhuma (só ver os dados) --</option>
                        <?php foreach ($obras as $o): ?><option value="<?= (int)$o['id'] ?>" <?= (int)$o['id'] === $id_b ? 'selected' : '' ?>><?= htmlspecialchars(obraRotulo($o['referencia_obra'], $o['cliente_nome'], $o['nome']) . ($o['estado'] === 'Anulada' ? ' (anulada)' : '')) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn"><i class="fa-solid fa-magnifying-glass"></i> Ver dados</button>
            </form>
        </div>

        <?php if ($A && $id_b && $id_a === $id_b): ?>
            <div class="alert alert-erro">Escolheu a mesma obra nos dois campos.</div>
        <?php endif; ?>
        <?php if ($A): ?>
            <?php if ($B && empty($orc_de['A']) && !empty($orc_de['B'])): ?>
                <div class="alert alert-aviso"><strong>Atenção:</strong> o orçamento <?= htmlspecialchars($orc_de['B']['numero_orcamento']) ?> tem o número da obra <em>duplicada</em>. Se é esta a obra do orçamento, troque as duas obras de lugar.</div>
            <?php endif; ?>
            <div class="card">
                <h2><?= $B ? 'O que está ligado a cada obra' : 'O que está ligado a esta obra' ?></h2>
                <div class="cab-obras <?= $B ? '' : 'uma' ?>">
                    <div></div>
                    <div class="cab-obra cab-a"><b><?= $B ? '<i class="fa-solid fa-check"></i> Fica: ' : '' ?><?= htmlspecialchars($A['referencia_obra'] ?: '#' . $A['id']) ?></b><?= htmlspecialchars(($A['cliente_nome'] ?? '') . ' | ' . $A['nome']) ?><br><small><?= htmlspecialchars($A['estado'] ?? '') ?><?= !empty($orc_de['A']) ? ' · orçamento ' . htmlspecialchars($orc_de['A']['numero_orcamento']) . (!empty($orc_de['A']['estado']) ? ' (' . htmlspecialchars($orc_de['A']['estado']) . ')' : '') : ' · sem orçamento' ?></small></div>
                    <?php if ($B): ?><div class="cab-obra cab-b"><b><i class="fa-solid fa-arrow-right-to-bracket"></i> Junta-se: <?= htmlspecialchars($B['referencia_obra'] ?: '#' . $B['id']) ?></b><?= htmlspecialchars(($B['cliente_nome'] ?? '') . ' | ' . $B['nome']) ?><br><small><?= htmlspecialchars($B['estado'] ?? '') ?><?= !empty($orc_de['B']) ? ' · orçamento ' . htmlspecialchars($orc_de['B']['numero_orcamento']) : ' · sem orçamento' ?></small></div><?php endif; ?>
                </div>
                <?php if (!$comparacao): ?>
                    <p>Nenhuma das obras tem registos ligados.</p>
                <?php endif; ?>
                <?php foreach ($comparacao as $l): ?>
                    <div class="linha-t <?= $B ? '' : 'uma' ?>">
                        <div class="nome"><?= htmlspecialchars(nomeTabela($l['t'], $NOMES)) ?>
                            <small><?= htmlspecialchars($l['t'] . '.' . $l['c']) ?><?= $l['tipo'] === 'numero' ? ' · pelo número 26xxxx' : '' ?><?= $l['arq'] ? ' · histórico' : '' ?><?= !empty($l['fixo']) && $B ? ' · não muda ao unificar' : '' ?></small></div>
                        <?php foreach (array_keys($LADOS) as $k): ?>
                            <div class="col col-<?= strtolower($k) ?>">
                                <?php if ($B): ?><span class="rotulo-m"><?= $k === 'A' ? 'Obra que fica' : 'Obra duplicada' ?></span><?php endif; ?>
                                <span class="n <?= $l[$k] ? 'tem' : '' ?>"><?= count($l[$k]) ?><?= count($l[$k]) >= 200 ? '+' : '' ?></span>
                                <?php if ($l[$k]): ?><ul><?php foreach (array_slice($l[$k], 0, 25) as [$idl, $res, $lig]): ?><li><?= $lig ? '<a href="' . htmlspecialchars($lig) . '">' . htmlspecialchars($idl) . '</a>' : htmlspecialchars($idl) ?><?= $res !== '' ? ' — ' . htmlspecialchars($res) : '' ?></li><?php endforeach; ?><?= count($l[$k]) > 25 ? '<li>… e mais ' . (count($l[$k]) - 25) . '</li>' : '' ?></ul>
                                <?php else: ?><div class="vazio">nada</div><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if ($B && ($B['estado'] ?? '') !== 'Anulada'): ?>
            <div class="card">
                <h2>Unificar</h2>
                <ul>
                    <li>Tudo o que está na coluna vermelha passa para a obra <strong><?= htmlspecialchars($A['referencia_obra']) ?></strong>; nos termos, visitas e vistorias o número <?= htmlspecialchars($B['referencia_obra']) ?> passa a <?= htmlspecialchars($A['referencia_obra']) ?>. O orçamento não muda.</li>
                    <li>As despesas automáticas dos dias com relatórios (mão de obra, refeição, km da carrinha partilhada) são recalculadas na obra que fica.</li>
                    <li>A obra duplicada não é apagada: fica copiada no arquivo e com o estado «Anulada». Cada linha mudada fica registada (dá para desfazer).</li>
                    <li>Se alguma linha já existir igual na obra que fica (ex.: o mesmo material fornecido), fica na duplicada e aparece um aviso.</li>
                </ul>
                <form method="POST" onsubmit="return confirm('Passar tudo da obra <?= htmlspecialchars(addslashes($B['referencia_obra']), ENT_QUOTES) ?> para a obra <?= htmlspecialchars(addslashes($A['referencia_obra']), ENT_QUOTES) ?>?');" style="max-width:420px;">
                    <?php /* REGRA DE OURO 7 */ ?><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(gerar_csrf_token()) ?>">
                    <input type="hidden" name="manter" value="<?= (int)$id_a ?>">
                    <input type="hidden" name="juntar" value="<?= (int)$id_b ?>">
                    <label style="font-weight:700; font-size:13px;">Password de segurança</label>
                    <input type="password" name="pass_seguranca" required autocomplete="new-password" style="margin:6px 0 12px;">
                    <button type="submit" class="btn btn-unificar"><i class="fa-solid fa-code-merge"></i> Unificar nas <?= htmlspecialchars($A['referencia_obra']) ?></button>
                </form>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?= obraPesquisaJs() ?>
    <script>
        // Menu do utilizador abre com um toque e fecha ao tocar fora
        document.addEventListener('click', e => { if (!e.target.closest('.user-menu')) document.getElementById('menuUser').classList.remove('aberto'); });
    </script>
</body>
</html>
