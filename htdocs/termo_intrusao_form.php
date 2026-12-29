<?php
session_start();
require_once 'db.php';
require_once 'obra_rotulo_comum.php';   // obras nas listas: nº | cliente | obra (com pesquisa)
require_once 'functions.php';
require_once 'instalacao_comum.php';   // instalações (ficam em Obras): número, morada / código postal / concelho

if (!isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }

$perfil_user = $_SESSION['perfil'] ?? '';
$is_admin = in_array($perfil_user, ['admin', 'administrativo']);

$stmt_perm = $pdo->prepare("SELECT modulo FROM permissoes WHERE grupo = :perfil AND pode_aceder = 1");
$stmt_perm->execute(['perfil' => $perfil_user]);
$meus_acessos = $stmt_perm->fetchAll(PDO::FETCH_COLUMN);

if (!$is_admin && !in_array('termos_intrusao', $meus_acessos) && !in_array('termos', $meus_acessos)) {
    header("Location: index.php?erro=sem_permissao"); exit;
}

$nome_completo = $_SESSION['nome'] ?? 'Utilizador';
$primeiro_nome = explode(' ', trim($nome_completo))[0];

// FAILSAFE: Garantir que a coluna 'numero' existe na tabela de equipamentos
try {
    $pdo->exec("ALTER TABLE termos_intrusao_equipamentos ADD COLUMN numero VARCHAR(50) AFTER id_termo");
} catch(Exception $e) {}

// FAILSAFE: Localização da central e, nos equipamentos, Marca e Nº de Série separados
try { $pdo->exec("ALTER TABLE termos_intrusao ADD COLUMN localizacao_central VARCHAR(255) NULL AFTER ref_central"); } catch(Exception $e) {}
try { $pdo->exec("ALTER TABLE termos_intrusao ADD COLUMN numero_serie VARCHAR(100) NULL AFTER ref_central"); } catch(Exception $e) {}
try { $pdo->exec("ALTER TABLE termos_intrusao_equipamentos ADD COLUMN marca VARCHAR(100) NULL AFTER equipamento"); } catch(Exception $e) {}
try { $pdo->exec("ALTER TABLE termos_intrusao_equipamentos ADD COLUMN numero_serie VARCHAR(100) NULL AFTER modelo"); } catch(Exception $e) {}

function validarNIF($nif) {
    if (empty(trim($nif))) return true;
    if ($nif === '999999990') return true;
    if (!preg_match("/^[0-9]{9}$/", $nif)) return false;
    $primeiros_digitos = ['1', '2', '3', '4', '5', '6', '7', '8', '9'];
    if (!in_array($nif[0], $primeiros_digitos)) return false;
    $soma = 0;
    for ($i = 0; $i < 8; $i++) { $soma += $nif[$i] * (9 - $i); }
    $resto = $soma % 11;
    $digito_controlo = ($resto < 2) ? 0 : 11 - $resto;
    return $digito_controlo == $nif[8];
}

$mensagem = ''; 
$tipo_mensagem = '';

// FAILSAFE: ficha ligada a uma instalação + morada em 3 campos
try {
    $pdo->exec("ALTER TABLE termos_intrusao ADD COLUMN IF NOT EXISTS id_obra INT NULL");
    $pdo->exec("ALTER TABLE termos_intrusao ADD COLUMN IF NOT EXISTS cp_obra VARCHAR(8) NULL");
    $pdo->exec("ALTER TABLE termos_intrusao ADD COLUMN IF NOT EXISTS concelho_obra VARCHAR(80) NULL");
} catch(Exception $e) { error_log('termo_intrusao_form.php (instalação): ' . $e->getMessage()); }
instalacaoColunas($pdo);
$obras_todas = instalacaoLista($pdo);

if (!function_exists('gerar_csrf_token')) {
    function gerar_csrf_token() { if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); return $_SESSION['csrf_token']; }
    function validar_csrf_token($t) { return !empty($_SESSION['csrf_token']) && !empty($t) && hash_equals($_SESSION['csrf_token'], (string)$t); }
}
// NUNCA PERDER DADOS: cópia da ficha (com os equipamentos) antes de a alterar
function intrusaoArquivar($pdo, $id) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS termos_intrusao_arquivo (
        id INT AUTO_INCREMENT PRIMARY KEY, id_termo INT NOT NULL, acao VARCHAR(30) NOT NULL, dados_json LONGTEXT NOT NULL, equipamentos_json LONGTEXT NULL,
        arquivado_por INT NULL, arquivado_em DATETIME NOT NULL, INDEX (id_termo)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $st = $pdo->prepare("SELECT * FROM termos_intrusao WHERE id = ?"); $st->execute([$id]);
    if ($v = $st->fetch(PDO::FETCH_ASSOC)) {
        $se = $pdo->prepare("SELECT * FROM termos_intrusao_equipamentos WHERE id_termo = ? ORDER BY id ASC"); $se->execute([$id]);
        $jf = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $pdo->prepare("INSERT INTO termos_intrusao_arquivo (id_termo, acao, dados_json, equipamentos_json, arquivado_por, arquivado_em) VALUES (?, 'alterada', ?, ?, ?, NOW())")
            ->execute([$id, json_encode($v, $jf), json_encode($se->fetchAll(PDO::FETCH_ASSOC), $jf), (int)($_SESSION['user_id'] ?? 0)]);
    }
}
if (isset($_GET['editado'])) { $mensagem = "Ficha de intrusão guardada com sucesso."; $tipo_mensagem = "sucesso"; }

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$modo_editar = !empty($id);

// Modificado para selecionar também a morada e a cidade/concelho
$clientes = $pdo->query("SELECT id, nome, morada, codigo_postal, cidade FROM clientes WHERE ativo = 1 ORDER BY nome ASC")->fetchAll(PDO::FETCH_ASSOC);

// 1. CARREGAR DADOS
$equipamentos_tabela = [];

if ($modo_editar) {
    $stmt = $pdo->prepare("SELECT * FROM termos_intrusao WHERE id = ?");
    $stmt->execute([$id]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$doc) { header("Location: termos_intrusao.php"); exit; }
    $titulo_pagina = "Editar Alarme de Intrusão #" . $doc['referencia_termo'];

    // Carregar equipamentos associados
    $stmt_eq = $pdo->prepare("SELECT * FROM termos_intrusao_equipamentos WHERE id_termo = ? ORDER BY id ASC");
    $stmt_eq->execute([$id]);
    $equipamentos_tabela = $stmt_eq->fetchAll(PDO::FETCH_ASSOC);

} else {
    $ano_atual_curto = date('y');
    $stmt_ref = $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'ultimo_numero_projeto'");
    $ultima_ref = $stmt_ref->fetchColumn();
    if ($ultima_ref && substr($ultima_ref, 0, 2) === $ano_atual_curto) {
        $referencia_gerada = (string)((int)$ultima_ref + 1);
    } else {
        $referencia_gerada = $ano_atual_curto . "0100";
    }
    $titulo_pagina = "Nova Instalação de Intrusão";
    $doc = ['referencia_termo' => $referencia_gerada, 'data_emissao' => date('Y-m-d')];

    // DUPLICAR: registo novo já preenchido com os dados de outro (só fica gravado ao carregar em Gravar; as fotos não são copiadas)
    $id_duplicar = filter_input(INPUT_GET, 'duplicar', FILTER_VALIDATE_INT);
    if ($id_duplicar) {
        $st_d = $pdo->prepare("SELECT * FROM termos_intrusao WHERE id = ?"); $st_d->execute([$id_duplicar]);
        if ($orig = $st_d->fetch(PDO::FETCH_ASSOC)) {
            $st_de = $pdo->prepare("SELECT * FROM termos_intrusao_equipamentos WHERE id_termo = ? ORDER BY id ASC"); $st_de->execute([$id_duplicar]);
            $equipamentos_tabela = $st_de->fetchAll(PDO::FETCH_ASSOC);
            $ref_orig = $orig['referencia_termo'] ?? '';
            unset($orig['id']);
            $doc = array_merge($orig, ['referencia_termo' => $referencia_gerada, 'data_emissao' => date('Y-m-d')]);
            $titulo_pagina = "Nova Instalação de Intrusão (cópia do Nº " . $ref_orig . ")";
            $mensagem = "Cópia da ficha Nº " . $ref_orig . ": reveja os dados (cliente, instalação, data…) e grave para criar a nova ficha.";
            $tipo_mensagem = "sucesso";
        }
    }
}

// 2. PROCESSAR GRAVAÇÃO
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // REGRA DE OURO 7: token CSRF
        if (!validar_csrf_token($_POST['csrf_token'] ?? '')) throw new Exception("A sessão expirou ou o pedido não é válido. Atualize a página e grave de novo.");
        if ($modo_editar) intrusaoArquivar($pdo, $id);   // fora da transação (CREATE TABLE)
        $mi = instalacaoMoradaPost('inst_');
        $_POST['morada_obra'] = $mi['morada'];

        $pdo->beginTransaction();

        $id_cliente_final = $_POST['id_cliente'];
        if ($id_cliente_final === 'novo') {
            $nif_cliente = trim($_POST['novo_cliente_nif'] ?? '');
            if (!validarNIF($nif_cliente)) throw new Exception("O NIF do novo cliente é inválido.");

            $stmt_cli_novo = $pdo->prepare("INSERT INTO clientes (nome, nif, telefone, email, morada, codigo_postal, cidade, ativo) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
            $stmt_cli_novo->execute([
                trim($_POST['novo_cliente_nome']), $nif_cliente, trim($_POST['novo_cliente_telefone'] ?? ''),
                trim($_POST['novo_cliente_email'] ?? ''), trim($_POST['novo_cliente_morada'] ?? ''),
                trim($_POST['novo_cliente_cp'] ?? ''), trim($_POST['novo_cliente_cidade'] ?? '')
            ]);
            $id_cliente_final = $pdo->lastInsertId();
        }

        // INSTALAÇÃO (fica em Obras): escolher uma do cliente ou criar uma nova com o número partilhado
        $ref_atual = '';
        if ($modo_editar) {
            $st_r = $pdo->prepare("SELECT referencia_termo FROM termos_intrusao WHERE id = ?"); $st_r->execute([$id]);
            $ref_atual = trim((string)$st_r->fetchColumn());
        }
        [$id_obra_final, $referencia_final, $nome_inst] = instalacaoResolver($pdo, $ref_atual, $id_cliente_final, $mi, $_POST['data_emissao'] ?? '', 'Ficha de Intrusão');
        $_POST['nome_obra'] = $nome_inst;

        if ($modo_editar) {
            $sql = "UPDATE termos_intrusao SET 
                    data_emissao=?, id_cliente=?, nome_obra=?, morada_obra=?, 
                    marca_central=?, ref_central=?, numero_serie=?, localizacao_central=?
                    WHERE id=?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                $_POST['data_emissao'], $id_cliente_final, $_POST['nome_obra'], $_POST['morada_obra'],
                $_POST['marca_central'], $_POST['ref_central'], trim($_POST['numero_serie'] ?? ''), trim($_POST['localizacao_central'] ?? ''), $id
            ]);
            $id_atual = $id;
        } else {
            $sql = "INSERT INTO termos_intrusao (
                        referencia_termo, data_emissao, id_cliente, nome_obra, morada_obra, 
                        marca_central, ref_central, numero_serie, localizacao_central
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                $referencia_final, $_POST['data_emissao'], $id_cliente_final, $_POST['nome_obra'], $_POST['morada_obra'],
                $_POST['marca_central'], $_POST['ref_central'], trim($_POST['numero_serie'] ?? ''), trim($_POST['localizacao_central'] ?? '')
            ]);
            $id_atual = $pdo->lastInsertId();
        }
        $pdo->prepare("UPDATE termos_intrusao SET id_obra = ?, referencia_termo = ?, cp_obra = ?, concelho_obra = ? WHERE id = ?")
            ->execute([$id_obra_final, $referencia_final, $mi['cp'] ?: null, $mi['concelho'] ?: null, $id_atual]);

        // Processar Linhas de Equipamento
        $pdo->prepare("DELETE FROM termos_intrusao_equipamentos WHERE id_termo = ?")->execute([$id_atual]);
        if (isset($_POST['equipamento']) && is_array($_POST['equipamento'])) {
            $stmt_eq = $pdo->prepare("INSERT INTO termos_intrusao_equipamentos (id_termo, numero, equipamento, marca, modelo, numero_serie, localizacao) VALUES (?, ?, ?, ?, ?, ?, ?)");
            for ($i = 0; $i < count($_POST['equipamento']); $i++) {
                $num = trim($_POST['numero_eq'][$i] ?? '');
                $eq = trim($_POST['equipamento'][$i] ?? '');
                $marca = trim($_POST['marca_eq'][$i] ?? '');
                $mod = trim($_POST['modelo'][$i] ?? '');
                $serie = trim($_POST['serie_eq'][$i] ?? '');
                $loc = trim($_POST['localizacao'][$i] ?? '');
                
                if ($num !== '' || $eq !== '' || $marca !== '' || $mod !== '' || $serie !== '' || $loc !== '') {
                    $stmt_eq->execute([$id_atual, $num, $eq, $marca, $mod, $serie, $loc]);
                }
            }
        }

        $pdo->commit();
        // Depois de gravar: voltar à lista ou continuar na ficha
        if (($_POST['redirect_action'] ?? 'voltar') === 'continuar') header("Location: termo_intrusao_form.php?id=" . (int)$id_atual . "&editado=1");
        else header("Location: termos_intrusao.php?sucesso=1");
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $mensagem = $e->getMessage();
        $tipo_mensagem = "erro";
        $doc = array_merge($doc, $_POST);   // não perder o que foi preenchido
    }
}
?>
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($titulo_pagina) ?> - MAB</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <!-- REGRA DE OURO 8: ícone MAB no separador -->
    <link rel="icon" type="image/png" href="/mab.png">
    <link rel="apple-touch-icon" href="/mab.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: system-ui, sans-serif; background: #f7f9fc; margin: 0; color: #333; padding-bottom: 90px; }
        * { box-sizing: border-box; }
        .topbar { background-color: #fff; padding: 10px 40px; box-shadow: 0 2px 15px rgba(0,0,0,0.05); display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; z-index: 100; }
        .topbar-left .logo { height: 35px; }
        .topbar-right { display: flex; align-items: center; gap: 20px; }
        .btn-voltar { width: 40px; height: 40px; border-radius: 50%; background: #fff; border: 1px solid #e8ecf1; color: #576574; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; font-size: 16px; transition: 0.2s; box-shadow: 0 2px 6px rgba(0,0,0,0.04); flex-shrink: 0; }
        .btn-voltar:hover { background: #eef2f6; color: #34495e; }
        .user-menu { position: relative; display: inline-block; }
        .user-btn { background: none; border: none; font-size: 15px; font-weight: 600; color: #2c3e50; cursor: pointer; display: flex; align-items: center; gap: 8px; font-family: inherit; }
        .user-avatar { background: #e74c3c; color: white; width: 28px; height: 28px; border-radius: 50%; display: flex; justify-content: center; align-items: center; font-size: 14px; border: 2px solid #fadbd8; }
        .dropdown-content { display: none; position: absolute; right: 0; top: 100%; margin-top: 10px; background: #fff; min-width: 180px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); border-radius: 8px; overflow: hidden; border: 1px solid #f1f2f6; z-index: 200; }
        .dropdown-content a { color: #576574; padding: 12px 20px; text-decoration: none; display: block; font-size: 14px; }
        .dropdown-content a:hover { background: #fdf2f2; color: #b32a2a; }
        .user-menu.aberto .dropdown-content { display: block; }
        @media (hover: hover) { .user-menu:hover .dropdown-content { display: block; } }
        .alert-sucesso { background: #e9f7ef !important; color: #1e8449 !important; border-color: #c8e6c9 !important; }
        .modal-g { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.6); z-index: 1001; justify-content: center; align-items: center; padding: 20px; }
        .modal-g.show { display: flex; }
        .modal-g .caixa { background: #fff; padding: 28px; border-radius: 12px; width: 100%; max-width: 400px; text-align: center; }
        .modal-g h3 { margin: 0 0 8px; color: #2c3e50; }
        .modal-g p { color: #576574; margin: 0 0 18px; }
        .modal-g .botoes { display: flex; flex-direction: column; gap: 10px; }
        .modal-g .botoes button { padding: 14px; border-radius: 8px; border: none; font-weight: 700; font-size: 14px; cursor: pointer; font-family: inherit; }
        .modal-g .b-voltar { background: #f1f2f6; color: #576574; }
        .modal-g .b-continuar { background: #34495e; color: #fff; }
        .modal-g .b-cancelar { background: none !important; color: #95a5a6; font-weight: 600 !important; padding: 6px !important; }
        
        .container { max-width: 1200px; margin: 20px auto; padding: 0 20px; }
        .page-header { margin-bottom: 25px; border-bottom: 1px solid #e1e5ea; padding-bottom: 15px; }
        .page-title { margin: 0; color: #2c3e50; font-size: 22px; font-weight: 800; display: flex; align-items: center; gap: 10px; }
        .card { background: #fff; padding: 20px; border-radius: 12px; border: 1px solid #e1e5ea; box-shadow: 0 2px 10px rgba(0,0,0,0.03); margin-bottom: 20px; }
        h2 { font-size: 14px; color: #34495e; margin: 0 0 15px 0; border-bottom: 1px solid #f1f2f6; padding-bottom: 8px; text-transform: uppercase; display:flex; gap:8px; align-items:center;}
        
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 15px; }
        .form-group { display: flex; flex-direction: column; }
        .form-group.full { grid-column: 1 / -1; }
        
        label { font-weight: 600; margin-bottom: 5px; font-size: 11px; color: #576574; text-transform: uppercase; }
        input, select, textarea { padding: 10px 12px; border: 1px solid #dcdde1; border-radius: 6px; font-size: 14px; outline: none; transition: 0.2s; background: #fff; font-family: inherit;}
        input:focus, select:focus, textarea:focus { border-color: #34495e; box-shadow: 0 0 0 3px rgba(52, 73, 94, 0.1); }
        
        /* Tabela Dinâmica de Equipamentos */
        .items-table { width: 100%; border-collapse: collapse; margin-top: 5px; }
        .items-table th { padding: 8px; background: #f8f9fa; color: #576574; font-size: 11px; font-weight: 600; text-transform: uppercase; text-align: left; border-bottom: 2px solid #dee2e6; }
        .items-table td { padding: 4px; border-bottom: 1px solid #f1f2f6; vertical-align: top; }
        .items-table input { width: 100%; box-sizing: border-box; }
        
        /* Alteração de Botões para Lado a Lado */
        .col-del { width: 85px; text-align: center; white-space: nowrap; } 
        .btn-row-action { background: none; border: none; cursor: pointer; font-size: 15px; padding: 4px; border-radius: 4px; transition: 0.2s; display: inline-flex; align-items: center; justify-content: center;}
        .btn-del-row { color: #e74c3c; }
        .btn-del-row:hover { background: #fdeded; }
        .btn-add-row { color: #2ecc71; margin-right: 2px;}
        .btn-add-row:hover { background: #e8f5e9; }

        /* Controles de Movimentação e Checkbox */
        .chk-wrapper { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 4px; padding: 2px 0; }
        .chk-select-row { width: 15px; height: 15px; accent-color: #3498db; cursor: pointer; margin:0; }
        .move-controls { display: none; flex-direction: column; cursor: pointer; color: #cbd5e1; font-size: 13px; gap: 2px; align-items: center; }
        .move-controls i:hover { color: #3498db; }
        
        .floating-action-bar { position: fixed; bottom: 20px; right: 20px; background: #fff; padding: 15px; border-radius: 12px; box-shadow: 0 5px 20px rgba(0,0,0,0.15); z-index: 1000; border: 1px solid #e1e5ea; }
        .btn-save { background: #34495e; color: #fff; padding: 12px 30px; border-radius: 8px; border: none; font-weight: 700; font-size: 14px; cursor: pointer; transition: 0.2s; display:flex; align-items:center; gap:8px;}
        .btn-save:hover { background: #2c3e50; }

        /* Aviso de sirene exterior (comunicação à PSP/GNR) */
        .alerta-sirene { display: none; background: #fff4e5; border: 1px solid #f39c12; border-left: 5px solid #e67e22; color: #7a4a0a; padding: 12px 15px; border-radius: 8px; margin-bottom: 12px; font-size: 13px; line-height: 1.5; }
        .alerta-sirene ul { margin: 6px 0 0 0; padding-left: 20px; }
        .row-sirene-ext td { background: #fff7ed; }

        .alert { padding: 15px; border-radius: 8px; margin-bottom: 20px; text-align: center; font-weight: 600; background: #fdeded; color: #c0392b; border: 1px solid #f9cccc; }

        @media (max-width: 768px) {
            .topbar { padding: 10px 15px; }
            .user-nome { display: none; }
            .page-header { margin-bottom: 15px; padding-bottom: 10px; }
            .page-title { font-size: 18px; }
            .card { padding: 15px; margin-bottom: 15px; }
            .items-table { display: block; overflow-x: auto; white-space: nowrap; }
            .floating-action-bar { left: 15px; right: 15px; bottom: 15px; padding: 10px; display: flex; justify-content: center;}
            .btn-save { width: 100%; justify-content: center; padding: 15px; font-size: 15px;}
        }
    </style>
</head>
<body>
<?= obraPesquisaJs() ?>

    <datalist id="lista_equip_intrusao">
        <option value="Central de Intrusão">
        <option value="Teclado">
        <option value="Detetor de Movimento">
        <option value="Detetor Dupla Tecnologia">
        <option value="Detetor Magnético">
        <option value="Sirene Exterior">
        <option value="Sirene Interior">
        <option value="Módulo de Expansão">
        <option value="Módulo de Comunicação IP/GSM">
        <option value="Bateria">
        <option value="Fonte de Alimentação">
    </datalist>

    <header class="topbar">
        <div class="topbar-left"><a href="index.php"><img src="mab.png" alt="MAB" class="logo"></a></div>
        <div class="topbar-right">
            <a href="termos_intrusao.php" class="btn-voltar" title="Voltar" aria-label="Voltar"><i class="fa-solid fa-arrow-left"></i></a>
            <div class="user-menu">
                <button type="button" class="user-btn">
                    <div class="user-avatar"><i class="fa-solid fa-user"></i></div>
                    <span class="user-nome"><?= htmlspecialchars($primeiro_nome) ?></span>
                    <i class="fa-solid fa-chevron-down" style="font-size: 10px;"></i>
                </button>
                <div class="dropdown-content">
                    <a href="perfil.php">O meu perfil</a>
                    <?php if ($is_admin): ?><a href="configuracoes.php">Configurações</a><?php endif; ?>
                    <a href="index.php?logout=1" style="color: #e74c3c; border-top: 1px solid #f1f2f6;"><i class="fa-solid fa-right-from-bracket" style="width:20px;"></i> Sair</a>
                </div>
            </div>
        </div>
    </header>

    <div class="container">
        <?php if ($mensagem): ?><div class="alert <?= $tipo_mensagem === 'sucesso' ? 'alert-sucesso' : '' ?>"><?= htmlspecialchars($mensagem) ?></div><?php endif; ?>

        <div class="page-header">
            <h1 class="page-title"><i class="fa-solid fa-shield-halved"></i> <?= htmlspecialchars($titulo_pagina) ?></h1>
        </div>

        <form method="POST" id="formIntrusao">
            <?php /* REGRA DE OURO 7 */ ?><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(gerar_csrf_token()) ?>">
            <input type="hidden" name="redirect_action" id="redirect_action" value="voltar">
            <div class="card">
                <h2><i class="fa-solid fa-building"></i> Cliente e Instalação</h2>
                <div class="form-grid">
                    <div class="form-group"><label>Referência Nº</label><input type="text" name="referencia_termo" value="<?= htmlspecialchars($doc['referencia_termo']) ?>" readonly style="background:#fdfdfd; font-weight:bold; color:#34495e;"><?php if (!$modo_editar): ?><small style="color:#95a5a6; font-size:11px; margin-top:3px;">Previsto — o número fica reservado ao gravar.</small><?php endif; ?></div>
                    <div class="form-group"><label>Data</label><input type="date" name="data_emissao" value="<?= htmlspecialchars($doc['data_emissao']) ?>" required></div>
                    <div class="form-group">
                        <label>Cliente *</label>
                        <select name="id_cliente" id="select_cliente" required onchange="aoMudarCliente(this.value)">
                            <option value="">-- Selecione --</option>
                            <option value="novo" style="font-weight:bold; color:#f39c12;">+ Criar Novo Cliente</option>
                            <?php foreach($clientes as $c): ?>
                                <option value="<?= $c['id'] ?>" data-morada="<?= htmlspecialchars($c['morada'] ?? '') ?>" data-cidade="<?= htmlspecialchars($c['cidade'] ?? '') ?>" data-cp="<?= htmlspecialchars($c['codigo_postal'] ?? '') ?>" <?= (($doc['id_cliente'] ?? '') == $c['id']) ? 'selected' : '' ?>><?= htmlspecialchars($c['nome']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php
                        $val_id_obra = (string)($doc['id_obra'] ?? '');
                        if ($val_id_obra === '' && $modo_editar) $val_id_obra = 'nova';   // ficha antiga: propõe criar a instalação
                    ?>
                    <?= instalacaoSeletorHtml($doc['nome_obra'] ?? '') ?>
                    <div class="form-group full">
                        <?= instalacaoMoradaHtml($doc['inst_morada'] ?? $doc['morada_obra'] ?? '', $doc['inst_cp'] ?? $doc['cp_obra'] ?? '', $doc['inst_concelho'] ?? $doc['concelho_obra'] ?? '', 'inst_') ?>
                    </div>

                    <div id="form_novo_cliente" class="form-group full" style="display:none; background: #fffde7; border: 1px dashed #f39c12; padding: 15px; border-radius: 8px;">
                        <h3 style="color:#f39c12; margin:0 0 10px 0; font-size:13px;"><i class="fa-solid fa-user-plus"></i> Novo Cliente</h3>
                        <div class="form-grid">
                            <div class="form-group"><label>NOME *</label><input type="text" name="novo_cliente_nome" id="novo_cliente_nome"></div>
                            <div class="form-group"><label>NIF</label><input type="text" name="novo_cliente_nif"></div>
                            <div class="form-group"><label>TELEFONE</label><input type="text" name="novo_cliente_telefone"></div>
                            <div class="form-group"><label>EMAIL</label><input type="email" name="novo_cliente_email"></div>
                            <div class="form-group"><label>MORADA</label><input type="text" name="novo_cliente_morada"></div>
                            <div class="form-group"><label>C. POSTAL</label><input type="text" name="novo_cliente_cp" placeholder="0000-000"></div>
                            <div class="form-group"><label>LOCALIDADE</label><input type="text" name="novo_cliente_cidade"></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-microchip"></i> Informação da Central Base</h2>
                <div class="form-grid">
                    <div class="form-group"><label>Marca da Central</label><input type="text" name="marca_central" value="<?= htmlspecialchars($doc['marca_central'] ?? '') ?>" placeholder="Ex: Bosch, DSC, Paradox..."></div>
                    <div class="form-group"><label>Referência / Modelo da Central</label><input type="text" name="ref_central" value="<?= htmlspecialchars($doc['ref_central'] ?? '') ?>"></div>
                    <div class="form-group"><label>Nº de Série da Central</label><input type="text" name="numero_serie" value="<?= htmlspecialchars($doc['numero_serie'] ?? '') ?>" placeholder="Nº de série"></div>
                    <div class="form-group"><label>Localização da Central</label><input type="text" name="localizacao_central" value="<?= htmlspecialchars($doc['localizacao_central'] ?? '') ?>" placeholder="Ex: Arrumos, Garagem, Hall de Entrada..."></div>
                </div>
            </div>

            <div class="card">
                <h2>
                    <span><i class="fa-solid fa-list-check"></i> Equipamentos Instalados</span>
                    <button type="button" onclick="limparTabela()" style="background:none; border:none; color:#e74c3c; font-size:12px; cursor:pointer; font-weight:bold; margin-left:auto;"><i class="fa-solid fa-eraser"></i> Limpar Tabela</button>
                </h2>
                
                <div id="alertaSirene" class="alerta-sirene"></div>

                <table class="items-table" id="tabelaEquip">
                    <thead>
                        <tr>
                            <th style="width:40px; text-align:center;"><input type="checkbox" onchange="toggleAllRows('tabelaEquip', this)"></th>
                            <th width="6%">Nº</th>
                            <th width="19%">Equipamento / Tipo</th>
                            <th width="14%">Marca</th>
                            <th width="16%">Modelo</th>
                            <th width="15%">Nº de Série</th>
                            <th width="22%">Localização (Zona)</th>
                            <th class="col-del">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <!-- INSERÇÃO VIA JS -->
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="8" style="border:none; padding-top:10px;">
                                <button type="button" style="background:#576574; color:#fff; border:none; padding:8px 15px; border-radius:6px; cursor:pointer; font-size:12px; font-weight:bold;" onclick="addRow()"><i class="fa-solid fa-plus"></i> Adicionar Equipamento</button>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <div class="floating-action-bar">
                <button type="submit" class="btn-save"><i class="fa-solid fa-floppy-disk"></i> GRAVAR FICHA DE INTRUSÃO</button>
            </div>
        </form>
    </div>

    <!-- Ao gravar: voltar à lista ou continuar na ficha -->
    <div class="modal-g" id="modalGravar">
        <div class="caixa">
            <h3><i class="fa-solid fa-floppy-disk"></i> Gravar ficha de intrusão</h3>
            <p>O que pretende fazer depois de gravar?</p>
            <div class="botoes">
                <button type="button" class="b-voltar" onclick="gravarE('voltar')"><i class="fa-solid fa-arrow-left"></i> Gravar e voltar à lista</button>
                <button type="button" class="b-continuar" onclick="gravarE('continuar')"><i class="fa-solid fa-pen-to-square"></i> Gravar e continuar na ficha</button>
                <button type="button" class="b-cancelar" onclick="document.getElementById('modalGravar').classList.remove('show')">Cancelar</button>
            </div>
        </div>
    </div>

    <script>
        // Gravar: pergunta primeiro se volta à lista ou continua na ficha (campos obrigatórios avisam antes)
        let destinoEscolhido = false;
        document.getElementById('formIntrusao').addEventListener('submit', function (e) {
            if (destinoEscolhido) return;
            e.preventDefault();
            document.getElementById('modalGravar').classList.add('show');
        });
        function gravarE(destino) {
            const f = document.getElementById('formIntrusao');
            document.getElementById('modalGravar').classList.remove('show');
            if (!f.checkValidity()) { f.reportValidity(); return; }
            document.getElementById('redirect_action').value = destino;
            destinoEscolhido = true;
            f.requestSubmit ? f.requestSubmit() : f.submit();
        }
        window.addEventListener('click', e => { if (e.target && e.target.id === 'modalGravar') e.target.classList.remove('show'); });
        // Menu do utilizador: abre com um toque (ecrãs táteis)
        (function () {
            const menu = document.querySelector('.user-menu'); if (!menu) return;
            menu.querySelector('.user-btn').addEventListener('click', function (e) { e.stopPropagation(); menu.classList.toggle('aberto'); });
            document.addEventListener('click', function () { menu.classList.remove('aberto'); });
        })();

        function toggleNovoCliente(val) {
            const div = document.getElementById('form_novo_cliente');
            const nomeInput = document.getElementById('novo_cliente_nome');
            div.style.display = (val === 'novo') ? 'block' : 'none';
            if (val === 'novo') nomeInput.setAttribute('required', 'required');
            else nomeInput.removeAttribute('required');
        }

        function aoMudarCliente(val) {
            toggleNovoCliente(val);
            instalacaoAoMudarCliente();
        }

        // ==========================================
        // GESTÃO DA TABELA DINÂMICA DE EQUIPAMENTOS 
        // ==========================================
        function esc(v) {
            return String(v === undefined || v === null ? '' : v)
                .replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        }

        function getRowHTML(data = {}) {
            return `
                <td class="col-chk align-center">
                    <div class="chk-wrapper">
                        <input type="checkbox" class="chk-select-row" onchange="updateMoveArrows('tabelaEquip')">
                        <div class="move-controls">
                            <i class="fa-solid fa-chevron-up" onclick="moveSelectedRows('tabelaEquip', 'up')"></i>
                            <i class="fa-solid fa-chevron-down" onclick="moveSelectedRows('tabelaEquip', 'down')"></i>
                            <i class="fa-solid fa-copy" onclick="duplicateSelectedRows('tabelaEquip')"></i>
                        </div>
                    </div>
                </td>
                <td><input type="text" name="numero_eq[]" value="${esc(data.numero)}" placeholder="Ex: 1"></td>
                <td><input type="text" name="equipamento[]" value="${esc(data.equipamento)}" placeholder="Ex: Detetor de Movimento" list="lista_equip_intrusao"></td>
                <td><input type="text" name="marca_eq[]" value="${esc(data.marca)}" placeholder="Ex: Jablotron"></td>
                <td><input type="text" name="modelo[]" value="${esc(data.modelo)}" placeholder="Referência do fabricante"></td>
                <td><input type="text" name="serie_eq[]" value="${esc(data.numero_serie)}" placeholder="Nº de série"></td>
                <td><input type="text" name="localizacao[]" value="${esc(data.localizacao)}" placeholder="Ex: Sala, Hall de Entrada..."></td>
                <td class="col-del">
                    <div style="display: flex; flex-wrap: nowrap; justify-content: center; align-items: center; gap: 4px;">
                        <button type="button" class="btn-row-action btn-add-row" onclick="insertRowAfter(this)"><i class="fa-solid fa-plus"></i></button>
                        <button type="button" class="btn-row-action btn-del-row" onclick="this.closest('tr').remove(); atualizarAlertaSirene();"><i class="fa-solid fa-trash-can"></i></button>
                    </div>
                </td>
            `;
        }

        function addRow(data = null) {
            const tbody = document.querySelector('#tabelaEquip tbody');
            let rowData = {};
            
            if (data) {
                rowData = data;
            } else {
                // Lógica Inteligente de Preenchimento Automático
                const rows = tbody.querySelectorAll('tr');
                if (rows.length > 0) {
                    const lastRow = rows[rows.length - 1];
                    let lastNumStr = lastRow.querySelector('input[name="numero_eq[]"]').value;
                    let lastNum = parseInt(lastNumStr) || 0;
                    
                    rowData.numero = lastNum + 1;
                    rowData.equipamento = lastRow.querySelector('input[name="equipamento[]"]').value;
                    rowData.marca = lastRow.querySelector('input[name="marca_eq[]"]').value;
                    rowData.modelo = lastRow.querySelector('input[name="modelo[]"]').value;
                } else {
                    rowData.numero = 1;
                }
            }

            const row = tbody.insertRow();
            row.innerHTML = getRowHTML(rowData);
            atualizarAlertaSirene();
        }

        function insertRowAfter(btn) {
            const currentRow = btn.closest('tr');
            const tbody = currentRow.parentNode;
            
            // Incrementa o número da linha em que clicamos no '+' e copia os equipamentos
            let lastNumStr = currentRow.querySelector('input[name="numero_eq[]"]').value;
            let lastNum = parseInt(lastNumStr) || 0;
            
            let rowData = {
                numero: lastNum + 1,
                equipamento: currentRow.querySelector('input[name="equipamento[]"]').value,
                marca: currentRow.querySelector('input[name="marca_eq[]"]').value,
                modelo: currentRow.querySelector('input[name="modelo[]"]').value
            };

            const newRow = tbody.insertRow(currentRow.sectionRowIndex + 1);
            newRow.innerHTML = getRowHTML(rowData);
            atualizarAlertaSirene();
        }

        function limparTabela() {
            if (confirm("Tem a certeza que deseja limpar todas as linhas de equipamento?")) {
                document.querySelector('#tabelaEquip tbody').innerHTML = '';
                addRow(); // Insere a linha 1 vazia
            }
        }

        // ==========================================
        // MOVIMENTAÇÃO E DUPLICAÇÃO DE LINHAS
        // ==========================================
        function updateMoveArrows(tableId) {
            document.querySelectorAll('#' + tableId + ' .move-controls').forEach(el => el.style.display = 'none');
            const checkedBoxes = document.querySelectorAll('#' + tableId + ' .chk-select-row:checked');
            if (checkedBoxes.length > 0) {
                checkedBoxes.forEach(chk => {
                    const controls = chk.closest('.chk-wrapper').querySelector('.move-controls');
                    if (controls) controls.style.display = 'flex';
                });
            }
        }

        function toggleAllRows(tableId, master) {
            document.querySelectorAll('#' + tableId + ' .chk-select-row').forEach(chk => chk.checked = master.checked);
            updateMoveArrows(tableId);
        }

        function moveSelectedRows(tableId, dir) {
            const tbody = document.querySelector('#' + tableId + ' tbody');
            const rows = Array.from(tbody.querySelectorAll('tr'));
            if (dir === 'up') {
                for (let i = 1; i < rows.length; i++) {
                    if (rows[i].querySelector('.chk-select-row').checked && !rows[i - 1].querySelector('.chk-select-row').checked) {
                        tbody.insertBefore(rows[i], rows[i - 1]); break;
                    }
                }
            } else {
                for (let i = rows.length - 2; i >= 0; i--) {
                    if (rows[i].querySelector('.chk-select-row').checked && !rows[i + 1].querySelector('.chk-select-row').checked) {
                        tbody.insertBefore(rows[i + 1], rows[i]); break;
                    }
                }
            }
            updateMoveArrows(tableId);
        }

        function duplicateSelectedRows(tableId) {
            const tbody = document.querySelector('#' + tableId + ' tbody');
            const rows = Array.from(tbody.querySelectorAll('tr'));
            
            for (let i = rows.length - 1; i >= 0; i--) {
                const row = rows[i];
                if (row.querySelector('.chk-select-row').checked) {
                    let data = {
                        numero: row.querySelector('[name="numero_eq[]"]').value,
                        equipamento: row.querySelector('[name="equipamento[]"]').value,
                        marca: row.querySelector('[name="marca_eq[]"]').value,
                        modelo: row.querySelector('[name="modelo[]"]').value,
                        numero_serie: '',
                        localizacao: row.querySelector('[name="localizacao[]"]').value
                    };
                    const newRow = tbody.insertRow(row.sectionRowIndex + 1);
                    newRow.innerHTML = getRowHTML(data);
                }
            }
            updateMoveArrows(tableId);
            atualizarAlertaSirene();
        }

        // ==========================================
        // AVISO: SIRENE EXTERIOR (comunicar à PSP/GNR)
        // ==========================================
        function normTxt(t) {
            return String(t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
        }

        function atualizarAlertaSirene() {
            const box = document.getElementById('alertaSirene');
            if (!box) return;
            const itens = [];

            document.querySelectorAll('#tabelaEquip tbody tr').forEach(tr => {
                const tipo = tr.querySelector('[name="equipamento[]"]').value;
                const t = normTxt(tipo);
                const eExterior = t.includes('sirene') && t.includes('exterior');
                tr.classList.toggle('row-sirene-ext', eExterior);
                if (eExterior) {
                    const v = n => tr.querySelector('[name="' + n + '[]"]').value.trim();
                    const partes = [
                        (v('marca_eq') + ' ' + v('modelo')).trim() || 'marca/modelo por indicar',
                        'Nº de série: ' + (v('serie_eq') || 'por indicar'),
                        'Localização: ' + (v('localizacao') || 'por indicar')
                    ];
                    itens.push(partes.join(' — '));
                }
            });

            box.innerHTML = '';
            if (itens.length === 0) { box.style.display = 'none'; return; }

            const titulo = document.createElement('strong');
            titulo.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> Sirene exterior instalada: tem de ser comunicada à PSP/GNR.';
            box.appendChild(titulo);
            const ul = document.createElement('ul');
            itens.forEach(txt => { const li = document.createElement('li'); li.textContent = txt; ul.appendChild(li); });
            box.appendChild(ul);
            box.style.display = 'block';
        }

        // CARREGAR DADOS AO INICIAR A PÁGINA
        document.addEventListener('DOMContentLoaded', () => {
            const equipData = <?= json_encode($equipamentos_tabela) ?>;
            if (equipData && equipData.length > 0) {
                equipData.forEach(item => addRow(item));
            } else {
                addRow({numero: 1}); // Inicia automaticamente no número 1
            }

            // Atualiza o aviso da sirene exterior sempre que se escreve na tabela
            document.querySelector('#tabelaEquip tbody').addEventListener('input', atualizarAlertaSirene);
            atualizarAlertaSirene();
        });
    </script>
    <?= instalacaoMoradaJs() ?>
    <?= instalacaoSeletorJs($obras_todas, $val_id_obra) ?>
</body>
</html>