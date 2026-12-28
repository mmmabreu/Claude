<?php
// =====================================================================
// CORRIGIR CLIENTE / NOME DA OBRA EM TODOS OS DOCUMENTOS DO MESMO NÚMERO
// - Para quando o cliente ou o nome da obra foram mal escolhidos ou mal escritos.
// - Muda a obra e TODOS os documentos ligados a ela ou com o mesmo número (AAxxxx):
//   orçamentos, visitas/reuniões, termos (elétrico, SCIE, ITED, CCTV, intrusão, acessos, KNX, análise)
//   e vistorias. Relatórios, autos, compras, despesas e FAME ligam-se à obra e ficam certos sozinhos.
// - Opcionalmente corrige também o nome do cliente (muda em todos os documentos desse cliente).
// - Mostra primeiro a lista do que vai mudar; só aplica com a password de segurança.
// - Nunca perder dados: cada registo alterado fica copiado, tal como estava, em correcoes_arquivo.
// =====================================================================
session_start();
require_once 'db.php';

// REGRA DE OURO 1: Validação de sessão
if (!isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }

if (file_exists('functions.php')) require_once 'functions.php';
if (!function_exists('registrarLog')) { function registrarLog($pdo, $acao, $modulo) { return true; } }
if (!function_exists('gerar_csrf_token')) {
    function gerar_csrf_token() { if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); return $_SESSION['csrf_token']; }
    function validar_csrf_token($t) { return !empty($_SESSION['csrf_token']) && !empty($t) && hash_equals($_SESSION['csrf_token'], (string)$t); }
}

// REGRA DE OURO 2: só admin / administrativo (mexe em documentos de várias áreas)
$perfil_user = $_SESSION['perfil'] ?? '';
$is_admin = in_array($perfil_user, ['admin', 'administrativo']);
if (!$is_admin) { header("Location: index.php?erro=sem_permissao"); exit; }

// REGRA DE OURO 3: primeiro nome
$primeiro_nome = explode(' ', trim($_SESSION['nome'] ?? 'Utilizador'))[0];

// REGRA DE OURO 5: ID validado como inteiro
$id_obra = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id_obra) { header("Location: obras.php"); exit; }

$st = $pdo->prepare("SELECT o.*, c.nome AS cliente_nome FROM obras o LEFT JOIN clientes c ON c.id = o.id_cliente WHERE o.id = ?");
$st->execute([$id_obra]);
$obra = $st->fetch(PDO::FETCH_ASSOC);
if (!$obra) { header("Location: obras.php"); exit; }
$ref = trim((string)$obra['referencia_obra']);

$clientes = $pdo->query("SELECT id, nome, nif FROM clientes ORDER BY nome ASC")->fetchAll(PDO::FETCH_ASSOC);
$clientes_por_id = [];
foreach ($clientes as $c) $clientes_por_id[(int)$c['id']] = $c;

// ---------------------------------------------------------------------
// Documentos que guardam o cliente e/ou o nome da obra.
// Para cada tabela: rótulo, colunas possíveis para o número e a data (usa as que existirem).
// ---------------------------------------------------------------------
$DOCUMENTOS = [
    'orcamentos'           => ['Orçamento',              ['numero_orcamento'], ['data']],
    'visitas'              => ['Visita / reunião',       ['referencia_visita'], ['data_visita']],
    'termos_eletrico'      => ['Termo elétrico',         ['referencia_termo'], ['data_emissao']],
    'termos_scie'          => ['Termo SCIE',             [], ['data_emissao']],
    'termos_ited'          => ['Termo ITED',             ['referencia', 'referencia_termo'], ['data_emissao']],
    'termos_cctv'          => ['Termo CCTV',             ['referencia_termo'], ['data_emissao']],
    'termos_intrusao'      => ['Termo intrusão',         ['referencia_termo'], ['data_emissao']],
    'termos_acessos'       => ['Termo controlo de acessos', ['referencia'], ['data_instalacao', 'data_emissao']],
    'termos_knx'           => ['Relatório KNX',          ['numero_relatorio'], ['data_emissao', 'data_inspecao']],
    'termos_analise'       => ['Relatório de análise',   ['referencia_termo'], ['data_vistoria']],
    'vistorias_instalacao' => ['Vistoria à instalação',  ['referencia'], ['data_vistoria']],
    'vistorias_quadros'    => ['Vistoria a quadros',     ['referencia'], ['data_vistoria']],
];

function correcaoColunas($pdo, $tabela) {
    static $cache = [];
    if (!isset($cache[$tabela])) {
        try { $cache[$tabela] = array_column($pdo->query("SHOW COLUMNS FROM `$tabela`")->fetchAll(PDO::FETCH_ASSOC), 'Field'); }
        catch (Exception $e) { $cache[$tabela] = []; }   // a tabela não existe neste site
    }
    return $cache[$tabela];
}

// Lista os documentos ligados à obra (id_obra) ou com o mesmo número
function correcaoListar($pdo, $DOCUMENTOS, $id_obra, $ref) {
    $lista = [];
    foreach ($DOCUMENTOS as $tabela => [$rotulo, $refs, $datas]) {
        $cols = correcaoColunas($pdo, $tabela);
        if (!$cols) continue;
        $col_ref = null; foreach ($refs as $r) if (in_array($r, $cols)) { $col_ref = $r; break; }
        $col_data = null; foreach ($datas as $d) if (in_array($d, $cols)) { $col_data = $d; break; }
        $cond = []; $par = [];
        if (in_array('id_obra', $cols)) { $cond[] = "id_obra = ?"; $par[] = $id_obra; }
        if ($col_ref && $ref !== '') { $cond[] = "`$col_ref` = ?"; $par[] = $ref; }
        if (!$cond) continue;
        $sel = "id" . ($col_ref ? ", `$col_ref` AS numero" : ", '' AS numero") . ($col_data ? ", `$col_data` AS data_doc" : ", NULL AS data_doc")
             . (in_array('id_cliente', $cols) ? ", id_cliente" : ", NULL AS id_cliente")
             . (in_array('nome_obra', $cols) ? ", nome_obra" : ", NULL AS nome_obra")
             . ($tabela === 'termos_scie' ? ", dados_json" : "");
        try {
            $q = $pdo->prepare("SELECT $sel FROM `$tabela` WHERE " . implode(' OR ', $cond) . " ORDER BY id ASC");
            $q->execute($par);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($tabela === 'termos_scie') {
                    $j = json_decode((string)$r['dados_json'], true) ?: [];
                    $r['id_cliente'] = $j['id_cliente'] ?? null;
                    unset($r['dados_json']);
                }
                $r['tabela'] = $tabela; $r['rotulo'] = $rotulo;
                $r['tem_cliente'] = in_array('id_cliente', $cols) || $tabela === 'termos_scie';
                $r['tem_nome_obra'] = in_array('nome_obra', $cols);
                $lista[] = $r;
            }
        } catch (Exception $e) { error_log("obra_corrigir ($tabela): " . $e->getMessage()); }
    }
    return $lista;
}

function correcaoArquivar($pdo, $ref, $tabela, $id) {
    $st = $pdo->prepare("SELECT * FROM `$tabela` WHERE id = ?"); $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return;
    $pdo->prepare("INSERT INTO correcoes_arquivo (referencia, tabela, id_registo, dados_json, arquivado_por, arquivado_em) VALUES (?, ?, ?, ?, ?, NOW())")
        ->execute([$ref, $tabela, (int)$id, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), (int)$_SESSION['user_id']]);
}

// ---------------------------------------------------------------------
// Pedido
// ---------------------------------------------------------------------
$mensagem = ''; $tipo_mensagem = '';
$acao = $_POST['acao'] ?? '';
$novo_nome_obra = trim((string)($_POST['novo_nome_obra'] ?? $obra['nome']));
$novo_id_cliente = (int)($_POST['novo_id_cliente'] ?? $obra['id_cliente']);
$novo_nome_cliente = trim((string)($_POST['novo_nome_cliente'] ?? ($clientes_por_id[$novo_id_cliente]['nome'] ?? '')));
$pre_visualizar = false;

if (isset($_GET['feito'])) { $mensagem = "Correção aplicada em todos os documentos. Fica uma cópia de cada registo alterado no arquivo."; $tipo_mensagem = 'sucesso'; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // REGRA DE OURO 7
    if (!validar_csrf_token($_POST['csrf_token'] ?? '')) {
        $mensagem = "A sessão expirou ou o pedido não é válido. Atualize a página e tente de novo."; $tipo_mensagem = 'erro';
    } elseif ($novo_nome_obra === '') {
        $mensagem = "O nome da obra não pode ficar vazio."; $tipo_mensagem = 'erro';
    } elseif (!isset($clientes_por_id[$novo_id_cliente])) {
        $mensagem = "Escolha o cliente."; $tipo_mensagem = 'erro';
    } elseif ($novo_nome_cliente === '') {
        $mensagem = "O nome do cliente não pode ficar vazio."; $tipo_mensagem = 'erro';
    } else {
        $muda_nome_obra = ($novo_nome_obra !== (string)$obra['nome']);
        $muda_cliente = ($novo_id_cliente !== (int)$obra['id_cliente']);
        $muda_nome_cliente = ($novo_nome_cliente !== (string)$clientes_por_id[$novo_id_cliente]['nome']);
        if (!$muda_nome_obra && !$muda_cliente && !$muda_nome_cliente) {
            $mensagem = "Não há nada para corrigir: os dados são iguais aos atuais."; $tipo_mensagem = 'erro';
        } elseif ($acao === 'previsualizar') {
            $pre_visualizar = true;
        } elseif ($acao === 'aplicar') {
            $st_pass = $pdo->prepare("SELECT valor FROM configuracoes WHERE chave = 'password_apagar' LIMIT 1");
            $st_pass->execute();
            $pass_config = (string)$st_pass->fetchColumn();
            $pass = (string)($_POST['pass_seguranca'] ?? '');
            if ($pass === '' || $pass_config === '' || !hash_equals($pass_config, $pass)) {
                $mensagem = "Password de segurança incorreta. Nada foi alterado."; $tipo_mensagem = 'erro';
                $pre_visualizar = true;
            } else {
                try {
                    // CREATE TABLE fora da transação
                    $pdo->exec("CREATE TABLE IF NOT EXISTS correcoes_arquivo (
                        id INT AUTO_INCREMENT PRIMARY KEY, referencia VARCHAR(30) NULL, tabela VARCHAR(60) NOT NULL, id_registo INT NOT NULL,
                        dados_json MEDIUMTEXT NOT NULL, arquivado_por INT NULL, arquivado_em DATETIME NOT NULL,
                        KEY idx_ref (referencia), KEY idx_reg (tabela, id_registo)
                    ) DEFAULT CHARSET=utf8mb4");
                    $docs = correcaoListar($pdo, $DOCUMENTOS, $id_obra, $ref);
                    $cli_novo = $clientes_por_id[$novo_id_cliente];

                    $pdo->beginTransaction();
                    $n = 0;
                    // 1. A obra
                    correcaoArquivar($pdo, $ref, 'obras', $id_obra);
                    $pdo->prepare("UPDATE obras SET nome = ?, id_cliente = ? WHERE id = ?")->execute([$novo_nome_obra, $novo_id_cliente, $id_obra]);
                    // 2. Os documentos
                    foreach ($docs as $d) {
                        $sets = []; $par = [];
                        if ($muda_cliente && $d['tem_cliente'] && $d['tabela'] !== 'termos_scie') { $sets[] = "id_cliente = ?"; $par[] = $novo_id_cliente; }
                        if ($muda_nome_obra && $d['tem_nome_obra']) { $sets[] = "nome_obra = ?"; $par[] = $novo_nome_obra; }
                        $scie = ($d['tabela'] === 'termos_scie' && ($muda_cliente || $muda_nome_cliente));
                        if (!$sets && !$scie) continue;
                        correcaoArquivar($pdo, $ref, $d['tabela'], $d['id']);
                        if ($sets) {
                            $par[] = $d['id'];
                            $pdo->prepare("UPDATE `{$d['tabela']}` SET " . implode(', ', $sets) . " WHERE id = ?")->execute($par);
                        }
                        if ($scie) {
                            // O termo SCIE guarda uma cópia dos dados do cliente
                            $sj = $pdo->prepare("SELECT dados_json FROM termos_scie WHERE id = ?"); $sj->execute([$d['id']]);
                            $j = json_decode((string)$sj->fetchColumn(), true) ?: [];
                            $j['id_cliente'] = $novo_id_cliente;
                            $j['cliente']['cliente_nome'] = $novo_nome_cliente;
                            if ($muda_cliente) $j['cliente']['cliente_nif'] = $cli_novo['nif'];
                            $pdo->prepare("UPDATE termos_scie SET dados_json = ? WHERE id = ?")->execute([json_encode($j, JSON_UNESCAPED_UNICODE), $d['id']]);
                        }
                        $n++;
                    }
                    // 3. O nome do cliente (muda em todos os documentos desse cliente)
                    if ($muda_nome_cliente) {
                        correcaoArquivar($pdo, $ref, 'clientes', $novo_id_cliente);
                        $pdo->prepare("UPDATE clientes SET nome = ? WHERE id = ?")->execute([$novo_nome_cliente, $novo_id_cliente]);
                    }
                    $pdo->commit();

                    $det = [];
                    if ($muda_nome_obra) $det[] = "obra «{$obra['nome']}» → «$novo_nome_obra»";
                    if ($muda_cliente) $det[] = "cliente «{$obra['cliente_nome']}» → «{$cli_novo['nome']}»";
                    if ($muda_nome_cliente) $det[] = "nome do cliente «{$cli_novo['nome']}» → «$novo_nome_cliente»";
                    registrarLog($pdo, "Corrigiu a obra $ref (" . implode('; ', $det) . "), $n documento(s); cópias em correcoes_arquivo", "Obras");
                    header("Location: obra_corrigir.php?id=" . (int)$id_obra . "&feito=1");
                    exit;
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('obra_corrigir: ' . $e->getMessage());
                    $mensagem = "Não foi possível aplicar a correção. Nada foi alterado."; $tipo_mensagem = 'erro';
                    $pre_visualizar = true;
                }
            }
        }
    }
}

// Lista para mostrar (sempre a atual)
$docs = correcaoListar($pdo, $DOCUMENTOS, $id_obra, $ref);
if (isset($_GET['feito'])) { $novo_nome_obra = $obra['nome']; $novo_id_cliente = (int)$obra['id_cliente']; $novo_nome_cliente = $obra['cliente_nome']; }
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$fmt_data = fn($d) => ($d && strtotime($d)) ? date('d/m/Y', strtotime($d)) : '—';
$nome_cliente_id = fn($id) => $clientes_por_id[(int)$id]['nome'] ?? '—';

// Outros documentos da obra que se atualizam sozinhos (só contagem)
$auto = [];
foreach (['relatorios_obra' => ['Relatórios de obra', 'id_obra'], 'autos' => ['Autos de medição', 'id_obra'], 'compras' => ['Compras', 'id_obra'], 'obra_despesas' => ['Despesas', 'obra_id'], 'obras_fames' => ['FAME', 'id_obra']] as $t => [$rot, $col]) {
    if (!in_array($col, correcaoColunas($pdo, $t))) continue;
    try { $q = $pdo->prepare("SELECT COUNT(*) FROM `$t` WHERE `$col` = ?"); $q->execute([$id_obra]); $c = (int)$q->fetchColumn(); if ($c) $auto[] = "$rot: $c"; } catch (Exception $ex) {}
}
?>
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Corrigir cliente / obra <?= $e($ref) ?> - Gestão MAB</title>
    <!-- REGRA DE OURO 8 -->
    <link rel="icon" type="image/png" href="/mab.png">
    <link rel="apple-touch-icon" href="/mab.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, 'Segoe UI', sans-serif; background: #f7f9fc; margin: 0; color: #333; font-size: 14px; padding-bottom: 50px; }
        .topbar { background: rgba(255,255,255,0.94); padding: 10px 40px; box-shadow: 0 1px 0 #e8ecf1; display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; z-index: 100; }
        .topbar-left .logo { height: 35px; display: block; }
        .topbar-right { display: flex; align-items: center; gap: 12px; }
        .btn-voltar { width: 40px; height: 40px; border-radius: 50%; background: #fff; border: 1px solid #e8ecf1; color: #576574; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; font-size: 16px; box-shadow: 0 2px 6px rgba(0,0,0,0.04); }
        .btn-voltar:hover { background: #eef2f6; color: #34495e; }
        .user-menu { position: relative; }
        .user-btn { background: #fdfdfd; border: 1px solid #f1f2f6; border-radius: 30px; font-size: 14px; font-weight: 600; color: #2c3e50; cursor: pointer; display: flex; align-items: center; gap: 10px; padding: 6px 15px 6px 6px; font-family: inherit; }
        .user-avatar { background: #e74c3c; color: #fff; width: 28px; height: 28px; border-radius: 50%; display: flex; justify-content: center; align-items: center; border: 2px solid #fadbd8; }
        .dropdown-content { display: none; position: absolute; right: 0; top: 100%; background: #fff; min-width: 180px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); border-radius: 8px; border: 1px solid #f1f2f6; overflow: hidden; margin-top: 5px; z-index: 200; }
        .user-menu.aberto .dropdown-content { display: block; }
        @media (hover: hover) { .user-menu:hover .dropdown-content { display: block; } }
        .dropdown-content a { color: #576574; padding: 12px 20px; text-decoration: none; display: block; }
        .dropdown-content a:hover { background: #f7f9fc; }

        .container { max-width: 1000px; margin: 25px auto; padding: 0 20px; }
        h1 { font-size: 22px; color: #2c3e50; margin: 0 0 6px; }
        .sub { color: #7f8c8d; margin: 0 0 20px; }
        .card { background: #fff; border: 1px solid #e8ecf1; border-radius: 12px; padding: 22px; margin-bottom: 18px; box-shadow: 0 2px 8px rgba(0,0,0,0.03); }
        .card h2 { font-size: 15px; margin: 0 0 15px; color: #2c3e50; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
        .fg label { display: block; font-size: 12px; font-weight: 700; color: #576574; margin-bottom: 6px; text-transform: uppercase; }
        .fg input, .fg select { width: 100%; padding: 10px 12px; border: 1px solid #dcdde1; border-radius: 8px; font-size: 14px; font-family: inherit; background: #fff; }
        .fg small { color: #95a5a6; display: block; margin-top: 5px; }
        .atual { background: #f7f9fc; border-radius: 8px; padding: 10px 12px; font-weight: 600; color: #2c3e50; }
        .alerta { padding: 14px 16px; border-radius: 8px; margin-bottom: 18px; font-weight: 600; }
        .alerta.sucesso { background: #e9f7ef; color: #1e8449; border: 1px solid #c8e6c9; }
        .alerta.erro { background: #fdeaea; color: #c0392b; border: 1px solid #f9cccc; }
        .btn { border: none; border-radius: 8px; padding: 12px 22px; font-weight: 700; font-size: 14px; cursor: pointer; font-family: inherit; display: inline-flex; align-items: center; gap: 8px; text-decoration: none; }
        .btn-pri { background: #2980b9; color: #fff; }
        .btn-perigo { background: #c0392b; color: #fff; }
        .btn-sec { background: #f1f2f6; color: #576574; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th { text-align: left; font-size: 11px; text-transform: uppercase; color: #7f8c8d; padding: 8px; border-bottom: 2px solid #f1f2f6; }
        td { padding: 8px; border-bottom: 1px solid #f1f2f6; vertical-align: top; }
        .muda { color: #c0392b; font-weight: 700; }
        .igual { color: #95a5a6; }
        .nota { color: #7f8c8d; font-size: 13px; margin-top: 12px; }
        .modal { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.6); z-index: 1001; justify-content: center; align-items: center; padding: 20px; }
        .modal.show { display: flex; }
        .modal-content { background: #fff; padding: 28px; border-radius: 12px; width: 100%; max-width: 420px; text-align: center; }
        .modal-content input { width: 100%; padding: 12px; border: 1px solid #dcdde1; border-radius: 8px; margin: 15px 0; font-size: 15px; }
        .modal-btns { display: flex; gap: 10px; }
        .modal-btns .btn { flex: 1; justify-content: center; }
        @media (max-width: 768px) {
            .topbar { padding: 10px 15px; }
            .grid { grid-template-columns: 1fr; }
            /* Tabela → cartões */
            table thead { display: none; }
            table, tbody, tr, td { display: block; width: 100%; }
            tr { border: 1px solid #e8ecf1; border-radius: 10px; margin-bottom: 10px; padding: 6px 10px; }
            td { border: none; padding: 4px 0; }
            td::before { content: attr(data-label) ": "; font-weight: 700; color: #7f8c8d; font-size: 11px; text-transform: uppercase; }
        }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="topbar-left"><a href="index.php" title="Página inicial"><img src="mab.png" alt="MAB" class="logo"></a></div>
        <div class="topbar-right">
            <a href="obras.php" class="btn-voltar" title="Voltar" aria-label="Voltar"><i class="fa-solid fa-arrow-left"></i></a>
            <div class="user-menu">
                <button type="button" class="user-btn">
                    <div class="user-avatar"><i class="fa-solid fa-user"></i></div>
                    <?= $e($primeiro_nome) ?>
                    <i class="fa-solid fa-caret-down" style="font-size: 12px; color: #95a5a6;"></i>
                </button>
                <div class="dropdown-content">
                    <a href="perfil.php"><i class="fa-solid fa-id-badge" style="width:20px;"></i> Perfil</a>
                    <a href="index.php?logout=1" style="color: #e74c3c; border-top: 1px solid #f1f2f6;"><i class="fa-solid fa-right-from-bracket" style="width:20px;"></i> Sair</a>
                </div>
            </div>
        </div>
    </header>

    <div class="container">
        <h1><i class="fa-solid fa-pen-ruler" style="color:#2980b9;"></i> Corrigir cliente / nome da obra</h1>
        <p class="sub">N.º <strong><?= $e($ref ?: '—') ?></strong> · a correção é feita na obra e em todos os documentos com este número.</p>

        <?php if ($mensagem): ?>
            <div class="alerta <?= $tipo_mensagem === 'sucesso' ? 'sucesso' : 'erro' ?>"><i class="fa-solid <?= $tipo_mensagem === 'sucesso' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i> <?= $e($mensagem) ?></div>
        <?php endif; ?>

        <form method="POST" id="formCorrigir">
            <?php /* REGRA DE OURO 7 */ ?><input type="hidden" name="csrf_token" value="<?= $e(gerar_csrf_token()) ?>">
            <input type="hidden" name="acao" id="acao" value="previsualizar">
            <input type="hidden" name="pass_seguranca" id="pass_hidden" value="">

            <div class="card">
                <h2><i class="fa-solid fa-helmet-safety"></i> Obra</h2>
                <div class="grid">
                    <div class="fg"><label>Nome atual</label><div class="atual"><?= $e($obra['nome']) ?></div></div>
                    <div class="fg"><label for="novo_nome_obra">Nome correto da obra *</label><input type="text" name="novo_nome_obra" id="novo_nome_obra" value="<?= $e($novo_nome_obra) ?>" required maxlength="150"></div>
                </div>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-user-tie"></i> Cliente</h2>
                <div class="grid">
                    <div class="fg"><label>Cliente atual</label><div class="atual"><?= $e($obra['cliente_nome'] ?? '—') ?></div></div>
                    <div class="fg">
                        <label for="novo_id_cliente">Cliente correto da obra *</label>
                        <select name="novo_id_cliente" id="novo_id_cliente" required onchange="clienteEscolhido()">
                            <?php foreach ($clientes as $c): ?>
                                <option value="<?= (int)$c['id'] ?>" data-nome="<?= $e($c['nome']) ?>" <?= (int)$c['id'] === $novo_id_cliente ? 'selected' : '' ?>><?= $e($c['nome']) ?><?= $c['nif'] ? ' · NIF ' . $e($c['nif']) : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small>Escolha outro cliente se a obra ficou associada ao cliente errado.</small>
                    </div>
                    <div class="fg" style="grid-column: 1 / -1;">
                        <label for="novo_nome_cliente">Nome do cliente (corrigir se estiver mal escrito)</label>
                        <input type="text" name="novo_nome_cliente" id="novo_nome_cliente" value="<?= $e($novo_nome_cliente) ?>" required maxlength="150">
                        <small>Atenção: o nome do cliente muda na ficha do cliente e, por isso, em <strong>todos</strong> os documentos desse cliente (também de outras obras).</small>
                    </div>
                </div>
            </div>

            <div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:18px;">
                <button type="submit" class="btn btn-pri" onclick="document.getElementById('acao').value='previsualizar'"><i class="fa-solid fa-magnifying-glass"></i> Ver o que vai mudar</button>
                <?php if ($pre_visualizar): ?>
                    <button type="button" class="btn btn-perigo" onclick="abrirPassword()"><i class="fa-solid fa-lock"></i> Aplicar a correção</button>
                <?php endif; ?>
                <a href="obras.php" class="btn btn-sec">Cancelar</a>
            </div>
        </form>

        <div class="card">
            <h2><i class="fa-solid fa-folder-open"></i> Documentos com o n.º <?= $e($ref ?: '—') ?> (<?= count($docs) ?>)</h2>
            <?php if (!$docs): ?>
                <p class="igual">Não há outros documentos com este número que guardem o cliente ou o nome da obra.</p>
            <?php else: ?>
                <table>
                    <thead><tr><th>Documento</th><th>N.º</th><th>Data</th><th>Cliente</th><th>Nome da obra no documento</th></tr></thead>
                    <tbody>
                    <?php foreach ($docs as $d):
                        $cli_doc = $d['tem_cliente'] ? $nome_cliente_id($d['id_cliente']) : null;
                        $muda_c = $pre_visualizar && $d['tem_cliente'] && ((int)$d['id_cliente'] !== $novo_id_cliente || $novo_nome_cliente !== ($clientes_por_id[$novo_id_cliente]['nome'] ?? ''));
                        $muda_o = $pre_visualizar && $d['tem_nome_obra'] && (string)$d['nome_obra'] !== $novo_nome_obra;
                    ?>
                        <tr>
                            <td data-label="Documento"><?= $e($d['rotulo']) ?></td>
                            <td data-label="N.º"><?= $e($d['numero'] ?: '#' . $d['id']) ?></td>
                            <td data-label="Data"><?= $e($fmt_data($d['data_doc'])) ?></td>
                            <td data-label="Cliente">
                                <?php if (!$d['tem_cliente']): ?><span class="igual">da obra</span>
                                <?php elseif ($muda_c): ?><?= $e($cli_doc) ?> <span class="muda">→ <?= $e($novo_nome_cliente) ?></span>
                                <?php else: ?><?= $e($cli_doc) ?><?php endif; ?>
                            </td>
                            <td data-label="Nome da obra">
                                <?php if (!$d['tem_nome_obra']): ?><span class="igual">da obra</span>
                                <?php elseif ($muda_o): ?><?= $e($d['nome_obra']) ?> <span class="muda">→ <?= $e($novo_nome_obra) ?></span>
                                <?php else: ?><?= $e($d['nome_obra']) ?><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            <p class="nota"><i class="fa-solid fa-circle-info"></i> «da obra» = o documento mostra o nome da ficha da obra / do cliente e fica certo sozinho.
                <?php if ($auto): ?>Também ficam certos sozinhos: <?= $e(implode(' · ', $auto)) ?>.<?php endif; ?>
                Cada registo alterado fica copiado, tal como estava, no arquivo de correções.</p>
        </div>
    </div>

    <div class="modal" id="modalPass">
        <div class="modal-content">
            <h3 style="margin:0 0 8px; color:#c0392b;"><i class="fa-solid fa-lock"></i> Confirmar a correção</h3>
            <p style="color:#576574; margin:0;">Introduza a password de segurança para alterar a obra e os documentos listados.</p>
            <input type="password" id="pass_input" autocomplete="off" placeholder="Password de segurança">
            <div class="modal-btns">
                <button type="button" class="btn btn-sec" onclick="fecharPassword()">Cancelar</button>
                <button type="button" class="btn btn-perigo" onclick="confirmarAplicar()">Aplicar</button>
            </div>
        </div>
    </div>

    <script>
        // Ao escolher outro cliente, o campo do nome passa a ser o nome desse cliente
        function clienteEscolhido() {
            const op = document.getElementById('novo_id_cliente').selectedOptions[0];
            document.getElementById('novo_nome_cliente').value = op ? op.dataset.nome : '';
        }
        function abrirPassword() {
            const f = document.getElementById('formCorrigir');
            if (!f.checkValidity()) { f.reportValidity(); return; }
            document.getElementById('modalPass').classList.add('show');
            document.getElementById('pass_input').focus();
        }
        function fecharPassword() { document.getElementById('modalPass').classList.remove('show'); }
        function confirmarAplicar() {
            const p = document.getElementById('pass_input').value;
            if (!p) { alert('Introduza a password de segurança.'); return; }
            document.getElementById('pass_hidden').value = p;
            document.getElementById('acao').value = 'aplicar';
            document.getElementById('formCorrigir').submit();
        }
        document.getElementById('pass_input').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); confirmarAplicar(); } });
        // Se os dados mudarem depois de ver a lista, é preciso ver de novo antes de aplicar
        document.querySelectorAll('#formCorrigir input[type=text], #formCorrigir select').forEach(el => el.addEventListener('change', () => {
            const b = document.querySelector('.btn-perigo'); if (b) b.style.display = 'none';
        }));
        window.addEventListener('click', e => { if (e.target.id === 'modalPass') fecharPassword(); });
        // Menu do utilizador ao toque
        (function () {
            const menu = document.querySelector('.user-menu'); if (!menu) return;
            menu.querySelector('.user-btn').addEventListener('click', ev => { ev.stopPropagation(); menu.classList.toggle('aberto'); });
            document.addEventListener('click', () => menu.classList.remove('aberto'));
        })();
    </script>
</body>
</html>
