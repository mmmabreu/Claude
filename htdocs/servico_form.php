<?php
// =====================================================================
// SERVIÇO (folha de serviço) — criar / editar
// - Fotografias: tiradas na hora (câmara) ou anexadas; reduzidas no browser antes de enviar.
//   Cada escolha junta-se às anteriores; as retiradas passam para imagens/arquivo/.
// - Assistência remota: sem morada / código postal nem refeição.
// - Nunca perder dados: antes de alterar, fica uma cópia em servicos_arquivo.
// =====================================================================
session_start();
require_once 'db.php';

// REGRA DE OURO 1: Validação de sessão
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

if (file_exists('functions.php')) {
    require_once 'functions.php';
}
if (!function_exists('registrarLog')) { function registrarLog($pdo, $acao, $modulo) { return true; } }
if (!function_exists('gerar_csrf_token')) {
    function gerar_csrf_token() { if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); return $_SESSION['csrf_token']; }
    function validar_csrf_token($t) { return !empty($_SESSION['csrf_token']) && !empty($t) && hash_equals($_SESSION['csrf_token'], (string)$t); }
}
require_once 'servicos_comum.php';
servicosMigrar($pdo);

$perfil_user = $_SESSION['perfil'] ?? '';
$is_admin = in_array($perfil_user, ['admin', 'administrativo']);

// REGRA DE OURO 2: Acesso restrito pela matriz de permissões
$stmt_perm = $pdo->prepare("SELECT modulo FROM permissoes WHERE grupo = :perfil AND pode_aceder = 1");
$stmt_perm->execute(['perfil' => $perfil_user]);
$meus_acessos = $stmt_perm->fetchAll(PDO::FETCH_COLUMN);
if (!$is_admin && !in_array('servicos', $meus_acessos)) {
    header("Location: index.php?erro=sem_permissao");
    exit;
}

// REGRA DE OURO 3: Primeiro nome no menu
$primeiro_nome = explode(' ', trim($_SESSION['nome'] ?? 'Utilizador'))[0];

$mensagem = '';
$tipo_mensagem = '';
$avisos_fotos = [];

// REGRA DE OURO 5: ID validado como número inteiro
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$modo_editar = !empty($id);

if (isset($_GET['editado']) && $_GET['editado'] == 1) {
    $mensagem = "Serviço guardado com sucesso!";
    $tipo_mensagem = "sucesso";
}

$clientes = $pdo->query("SELECT id, nome FROM clientes WHERE ativo = 1 ORDER BY nome ASC")->fetchAll(PDO::FETCH_ASSOC);
$colaboradores = $pdo->query("SELECT id, nome FROM utilizadores WHERE perfil IN ('admin', 'funcionario') AND ativo = 1 ORDER BY nome ASC")->fetchAll(PDO::FETCH_ASSOC);

// 1. PREPARAR DADOS INICIAIS
$materiais_db = [];
$faturas_db = [];
$fotos_db = [];
$servico = null;

if ($modo_editar) {
    $stmt = $pdo->prepare("SELECT * FROM servicos WHERE id = ?");
    $stmt->execute([$id]);
    $servico = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$servico) {
        header("Location: servicos.php");
        exit;
    }
    // Quem não é admin só abre os serviços em que participou (como na listagem)
    if (!$is_admin && (int)$servico['colaborador_1'] !== (int)$_SESSION['user_id'] && (int)($servico['colaborador_2'] ?? 0) !== (int)$_SESSION['user_id']) {
        header("Location: servicos.php?erro=sem_permissao");
        exit;
    }

    $materiais_db = json_decode($servico['materiais'] ?? '[]', true) ?: [];
    $faturas_db = json_decode($servico['faturas'] ?? '[]', true) ?: [];
    $fotos_db = servicosFotos($servico);
    $titulo_pagina = "Editar Serviço #" . $servico['id'];
} else {
    $titulo_pagina = "Novo Serviço";
}
$remoto = !empty($servico['assistencia_remota']);

// LÓGICA DO COLABORADOR 1 BLOQUEADO (Segurança)
$id_colab_bloqueado = $_SESSION['user_id'];
$nome_colab_bloqueado = $_SESSION['nome'] ?? '';

if ($modo_editar) {
    // Ao editar, mantém o dono original (um admin não fica com a autoria ao editar)
    $id_colab_bloqueado = $servico['colaborador_1'];
    $stmt_nome = $pdo->prepare("SELECT nome FROM utilizadores WHERE id = ?");
    $stmt_nome->execute([$id_colab_bloqueado]);
    $nome_colab_bloqueado = $stmt_nome->fetchColumn() ?: ($_SESSION['nome'] ?? '');
}

// O pedido foi maior do que o servidor aceita (normalmente: demasiadas fotografias grandes de uma vez):
// o PHP descarta tudo e o $_POST chega vazio.
$post_grande_demais = ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0);
if ($post_grande_demais) {
    $mensagem = "Nada foi gravado: as fotografias, todas juntas, excedem o máximo que o servidor aceita (" . ini_get('post_max_size') . "). Grave com menos fotografias de cada vez.";
    $tipo_mensagem = "erro";
}

// 2. PROCESSAR GRAVAÇÃO (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$post_grande_demais) {
    try {
        // REGRA DE OURO 7: token CSRF
        if (!validar_csrf_token($_POST['csrf_token'] ?? '')) throw new Exception("A sessão expirou ou o pedido não é válido. Atualize a página e tente de novo.");

        $remoto_post = !empty($_POST['assistencia_remota']) ? 1 : 0;

        // Cópia da versão anterior (fora da transação: a tabela pode ter de ser criada)
        if ($modo_editar) { servicosCriarArquivo($pdo); }

        $pdo->beginTransaction();
        if ($modo_editar) servicosArquivar($pdo, $id, 'alterado');

        $id_cliente = $_POST['id_cliente'] ?? '';
        if ($id_cliente === 'novo') {
            if (trim($_POST['nc_nome'] ?? '') === '') throw new Exception("Indique o nome do novo cliente.");
            $stmt_cli_novo = $pdo->prepare("INSERT INTO clientes (nome, nif, telefone, email, morada, codigo_postal, cidade, ativo) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
            $stmt_cli_novo->execute([
                trim($_POST['nc_nome']), trim($_POST['nc_nif'] ?? ''), trim($_POST['nc_telefone'] ?? ''),
                trim($_POST['nc_email'] ?? ''), trim($_POST['nc_morada'] ?? ''), trim($_POST['nc_cp'] ?? ''), trim($_POST['nc_cidade'] ?? '')
            ]);
            $id_cliente = $pdo->lastInsertId();
            registrarLog($pdo, "Criou Novo Cliente via Serviço (Cliente ID: $id_cliente)", "Clientes");
        } else {
            $id_cliente = filter_var($id_cliente, FILTER_VALIDATE_INT);
            if (!$id_cliente) throw new Exception("Escolha o cliente.");
        }

        $materiais = [];
        if (isset($_POST['mat_desc']) && is_array($_POST['mat_desc'])) {
            foreach ($_POST['mat_desc'] as $k => $v) {
                if (trim($v) === '') continue;
                $linha_m = ['desc' => trim($v), 'qtd' => trim($_POST['mat_qtd'][$k] ?? '')];
                // Preço unitário sem IVA (só a administração o vê e altera; para os outros vai escondido e mantém-se)
                $preco_m = servicosNumero($_POST['mat_preco'][$k] ?? '');
                if ($preco_m !== null) $linha_m['preco'] = round($preco_m, 4);
                $materiais[] = $linha_m;
            }
        }
        $faturas = [];
        if (isset($_POST['fat_forn']) && is_array($_POST['fat_forn'])) {
            foreach ($_POST['fat_forn'] as $k => $v) {
                if (trim($v) !== '') $faturas[] = ['forn' => trim($v), 'num' => trim($_POST['fat_num'][$k] ?? '')];
            }
        }

        $colab2 = (!empty($_POST['has_colab2']) && !empty($_POST['colaborador_2'])) ? (int)$_POST['colaborador_2'] : null;
        $h2_ent = (!empty($_POST['has_h2']) && !empty($_POST['h2_entrada'])) ? $_POST['h2_entrada'] : null;
        $h2_sai = (!empty($_POST['has_h2']) && !empty($_POST['h2_saida'])) ? $_POST['h2_saida'] : null;
        $garantia = (!empty($_POST['has_garantia'])) ? 1 : 0;

        // Assistência remota: sem local nem refeição
        $has_refeicao = !$remoto_post && !empty($_POST['has_refeicao']);
        $custo_ref_1 = ($has_refeicao && !empty($_POST['custo_refeicao_1'])) ? str_replace(',', '.', $_POST['custo_refeicao_1']) : null;
        $custo_ref_2 = ($has_refeicao && $colab2 && !empty($_POST['custo_refeicao_2'])) ? str_replace(',', '.', $_POST['custo_refeicao_2']) : null;
        $morada = $remoto_post ? '' : trim($_POST['morada'] ?? '');
        $cp = $remoto_post ? '' : trim($_POST['codigo_postal'] ?? '');
        if (!$remoto_post && ($morada === '' || $cp === '')) throw new Exception("Indique a morada e o código postal do local (ou marque «Assistência remota»).");

        $faturado = (!empty($_POST['has_faturacao'])) ? 1 : 0;
        $fatura_num = ($faturado && !empty($_POST['fatura_num'])) ? trim($_POST['fatura_num']) : null;
        $fatura_data = ($faturado && !empty($_POST['fatura_data'])) ? $_POST['fatura_data'] : null;
        // Valor faturado ao cliente (sem IVA): só a administração altera; para os outros mantém-se o que estava
        if ($is_admin) {
            $valor_faturado = $faturado ? servicosNumero($_POST['valor_faturado'] ?? '') : null;
            if ($valor_faturado !== null && $valor_faturado < 0) throw new Exception("O valor faturado não pode ser negativo.");
        } else {
            $valor_faturado = $modo_editar ? ($servico['valor_faturado'] ?? null) : null;
        }

        // --- FOTOGRAFIAS ---
        // Só se retiram fotos que pertencem a este serviço (o nome vem do browser: nunca se usa um caminho)
        $fotos_atuais = $modo_editar ? servicosFotos($servico) : [];
        $fotos_retiradas = [];
        $pedidas = json_decode($_POST['fotos_remover'] ?? '[]', true);
        if (is_array($pedidas)) {
            foreach ($pedidas as $rf) { $rf = basename((string)$rf); if (in_array($rf, $fotos_atuais, true)) $fotos_retiradas[] = $rf; }
            $fotos_atuais = array_values(array_diff($fotos_atuais, $fotos_retiradas));
        }
        $novas_fotos = [];
        if (!empty($_FILES['fotos']['name']) && is_array($_FILES['fotos']['name'])) {
            $dir = __DIR__ . '/imagens/';
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            foreach ($_FILES['fotos']['name'] as $k => $nome_f) {
                $erro_up = $_FILES['fotos']['error'][$k] ?? UPLOAD_ERR_NO_FILE;
                if ($erro_up !== UPLOAD_ERR_OK) { if ($msg = servicosErroUpload($erro_up, $nome_f)) $avisos_fotos[] = $msg; continue; }
                $tmp = $_FILES['fotos']['tmp_name'][$k];
                $ext = strtolower(pathinfo($nome_f, PATHINFO_EXTENSION));
                if ($ext === 'jpeg') $ext = 'jpg';
                if (!in_array($ext, ['jpg', 'png', 'webp'], true) || !@getimagesize($tmp)) {
                    $avisos_fotos[] = "\"" . basename($nome_f) . "\" não é uma imagem aceite (JPG, PNG ou WEBP).";
                    continue;
                }
                $novo = 'servico_' . bin2hex(random_bytes(8)) . '.' . $ext;
                if (move_uploaded_file($tmp, $dir . $novo)) $novas_fotos[] = $novo;
                else $avisos_fotos[] = "\"" . basename($nome_f) . "\" não pôde ser guardada no servidor.";
            }
        }
        $fotos_json = json_encode(array_values(array_merge($fotos_atuais, $novas_fotos)));

        if ($modo_editar) {
            $dados = [
                $id_cliente, $_POST['colaborador_1'], $colab2, $_POST['data_servico'], $_POST['h1_entrada'], $_POST['h1_saida'],
                $h2_ent, $h2_sai, $morada, $cp, trim($_POST['trabalho_realizado'] ?? ''),
                json_encode($materiais, JSON_UNESCAPED_UNICODE), json_encode($faturas, JSON_UNESCAPED_UNICODE),
                $garantia, $custo_ref_1, $custo_ref_2, $faturado, $fatura_num, $fatura_data, $fotos_json, $remoto_post, $valor_faturado, $id
            ];
            $sql_upd = "UPDATE servicos SET id_cliente=?, colaborador_1=?, colaborador_2=?, data_servico=?, h1_entrada=?, h1_saida=?, h2_entrada=?, h2_saida=?, morada=?, codigo_postal=?, trabalho_realizado=?, materiais=?, faturas=?, em_garantia=?, custo_refeicao_1=?, custo_refeicao_2=?, faturado=?, fatura_num=?, fatura_data=?, fotos=?, assistencia_remota=?, valor_faturado=? WHERE id=?";
            $pdo->prepare($sql_upd)->execute($dados);
            $servico_id_atual = $id;
        } else {
            $dados = [
                $id_cliente, $_POST['colaborador_1'], $colab2, $_POST['data_servico'], $_POST['h1_entrada'], $_POST['h1_saida'],
                $h2_ent, $h2_sai, $morada, $cp, trim($_POST['trabalho_realizado'] ?? ''),
                json_encode($materiais, JSON_UNESCAPED_UNICODE), json_encode($faturas, JSON_UNESCAPED_UNICODE),
                $garantia, $custo_ref_1, $custo_ref_2, 0, null, null, $fotos_json, $remoto_post
            ];
            $sql_ins = "INSERT INTO servicos (id_cliente, colaborador_1, colaborador_2, data_servico, h1_entrada, h1_saida, h2_entrada, h2_saida, morada, codigo_postal, trabalho_realizado, materiais, faturas, em_garantia, custo_refeicao_1, custo_refeicao_2, faturado, fatura_num, fatura_data, fotos, assistencia_remota) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)";
            $pdo->prepare($sql_ins)->execute($dados);
            $servico_id_atual = $pdo->lastInsertId();
        }

        $pdo->commit();
        // Só depois de gravado: as fotos retiradas passam para o arquivo
        foreach ($fotos_retiradas as $fr) servicosArquivarFoto($fr);
        registrarLog($pdo, ($modo_editar ? "Editou" : "Criou") . " Serviço #" . $servico_id_atual . ($remoto_post ? " (assistência remota)" : ""), "Serviços");
        if ($avisos_fotos) $_SESSION['avisos_fotos_servico'] = $avisos_fotos;

        $redirect = $_POST['redirect_action'] ?? 'voltar';
        if ($redirect === 'continuar') {
            header("Location: servico_form.php?id=" . (int)$servico_id_atual . "&editado=1");
        } elseif ($redirect === 'imprimir') {
            header("Location: servico_form.php?id=" . (int)$servico_id_atual . "&acao=imprimir");
        } elseif ($avisos_fotos) {
            header("Location: servico_form.php?id=" . (int)$servico_id_atual . "&editado=1");
        } else {
            header("Location: servicos.php?editado=1");
        }
        exit;

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // Fotos novas que chegaram a ser guardadas mas o serviço não: ficam no arquivo (não se perdem)
        foreach ($novas_fotos ?? [] as $nf) servicosArquivarFoto($nf);
        $mensagem = $e->getMessage(); $tipo_mensagem = "erro";
    }
}
$csrf = gerar_csrf_token();
$avisos_fotos_ver = $_SESSION['avisos_fotos_servico'] ?? [];
unset($_SESSION['avisos_fotos_servico']);
?>
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($titulo_pagina) ?> - Gestão MAB</title>
    <!-- REGRA DE OURO 8: ícone MAB no separador -->
    <link rel="icon" type="image/png" href="/mab.png">
    <link rel="apple-touch-icon" href="/mab.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { font-family: system-ui, -apple-system, sans-serif; box-sizing: border-box; -webkit-tap-highlight-color: transparent; }
        body { background-color: #f7f9fc; margin: 0; color: #333; font-size: 14px; padding-bottom: 100px; }
        input, select, textarea, button { font-family: inherit; font-size: 14px; outline: none; }

        .topbar { background: rgba(255,255,255,0.94); backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px); padding: 10px 40px; box-shadow: 0 1px 0 #e8ecf1; display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; z-index: 100; }
        .topbar-left a { display: block; }
        .topbar-left .logo { height: 35px; display: block; }
        .topbar-right { display: flex; align-items: center; gap: 12px; }
        .btn-voltar { width: 40px; height: 40px; border-radius: 50%; background: #fff; border: 1px solid #e8ecf1; color: #576574; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; font-size: 16px; transition: all 0.2s ease; box-shadow: 0 2px 6px rgba(0,0,0,0.04); flex-shrink: 0; }
        .btn-voltar:hover { background: #eef2f6; color: #34495e; transform: translateX(-2px); }

        .user-menu { position: relative; }
        .user-btn { background: #fdfdfd; border: 1px solid #f1f2f6; border-radius: 30px; font-size: 14px; font-weight: 600; color: #2c3e50; cursor: pointer; display: flex; align-items: center; gap: 10px; padding: 6px 15px 6px 6px; transition: 0.2s; }
        .user-avatar { background: #e74c3c; color: white; width: 28px; height: 28px; border-radius: 50%; display: flex; justify-content: center; align-items: center; font-size: 14px; border: 2px solid #fadbd8; }
        .dropdown-content { display: none; position: absolute; right: 0; top: 100%; background: #fff; min-width: 180px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); border-radius: 8px; overflow: hidden; margin-top: 5px; z-index: 200; }
        .user-menu.aberto .dropdown-content { display: block; }
        @media (hover: hover) { .user-menu:hover .dropdown-content { display: block; } }
        .dropdown-content a { color: #576574; padding: 12px 20px; text-decoration: none; display: block; font-size: 14px; }
        .dropdown-content a:hover { background: #fdf2f2; color: #b32a2a; }

        .container { max-width: 900px; margin: 15px auto; padding: 0 15px; }
        .header-box { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; gap: 10px; flex-wrap: wrap; }
        .header-box h1 { margin: 0; font-size: 18px; color: #2c3e50; }
        .btn-print { background: #fff; color: #3498db; border: 1px solid #dcdde1; padding: 8px 15px; border-radius: 8px; text-decoration: none; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; transition: 0.2s; cursor: pointer; }
        .btn-print:hover { border-color: #3498db; background: #f0f8ff; }

        .card { background: #fff; padding: 25px; border-radius: 12px; border: 1px solid #e1e5ea; box-shadow: 0 2px 10px rgba(0,0,0,0.03); margin-bottom: 15px; }
        h2 { font-size: 14px; color: #b32a2a; margin: 0 0 15px 0; border-bottom: 1px solid #f1f2f6; padding-bottom: 8px; text-transform: uppercase; display: flex; align-items: center; gap: 8px; }

        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
        .form-group { display: flex; flex-direction: column; margin-bottom: 15px; position: relative; }
        label { font-weight: 600; margin-bottom: 6px; font-size: 11px; color: #576574; text-transform: uppercase; }
        input, select, textarea { padding: 12px; border: 1px solid #dcdde1; border-radius: 8px; transition: 0.2s; background: #fff; width: 100%; }
        input:focus, select:focus, textarea:focus { border-color: #b32a2a; }

        .switch-container { display: flex; align-items: center; gap: 10px; margin-bottom: 15px; }
        .switch { position: relative; display: inline-block; width: 36px; height: 20px; flex-shrink: 0; margin: 0; }
        .switch input { opacity: 0; width: 0; height: 0; }
        .slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: #dcdde1; transition: .3s; border-radius: 20px; }
        .slider:before { position: absolute; content: ""; height: 14px; width: 14px; left: 3px; bottom: 3px; background-color: white; transition: .3s; border-radius: 50%; box-shadow: 0 2px 4px rgba(0,0,0,0.2); }
        input:checked + .slider { background-color: #b32a2a; }
        input:checked + .slider:before { transform: translateX(16px); }
        .switch-label { font-weight: 700; font-size: 12px; color: #2c3e50; text-transform: uppercase; cursor: pointer; margin: 0; }

        .hidden-section { display: none; margin-bottom: 15px; padding: 15px; background: #fdfdfd; border-radius: 8px; border: 1px dashed #dcdde1; }
        .btn-gps { position: absolute; right: 5px; top: 25px; background: #b32a2a; color: #fff; border: none; padding: 8px 15px; border-radius: 6px; font-size: 12px; cursor: pointer; z-index: 5; }

        /* Assistência remota */
        .tipo-servico { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .tipo-op { border: 2px solid #e1e5ea; border-radius: 10px; padding: 14px; cursor: pointer; display: flex; align-items: center; gap: 12px; background: #fff; transition: 0.15s; margin: 0; text-transform: none; font-size: 14px; color: #2c3e50; }
        .tipo-op input { width: auto; margin: 0; accent-color: #b32a2a; }
        .tipo-op i { font-size: 20px; color: #95a5a6; width: 24px; text-align: center; }
        .tipo-op b { display: block; font-size: 14px; }
        .tipo-op small { color: #7f8c8d; font-weight: 400; font-size: 12px; }
        .tipo-op.ativo { border-color: #b32a2a; background: #fdf6f6; }
        .tipo-op.ativo i { color: #b32a2a; }
        .aviso-remoto { display: none; background: #eef6fc; color: #2471a3; border: 1px solid #d6eaf8; border-radius: 8px; padding: 10px 14px; font-size: 13px; font-weight: 600; margin-top: 5px; }
        body.remoto .so-presencial { display: none !important; }
        body.remoto .aviso-remoto { display: block; }

        .dyn-row { display: grid; grid-template-columns: 1fr 90px 40px; gap: 10px; margin-bottom: 10px; align-items: center; }
        .dyn-row-fat { grid-template-columns: 1fr 1fr 40px; }
        .dyn-row-preco { grid-template-columns: 1fr 80px 95px 85px 40px; }
        .mat-tot { font-size: 12px; font-weight: 700; color: #576574; text-align: right; white-space: nowrap; }
        .mat-resumo { font-size: 12px; color: #7f8c8d; margin-top: 10px; text-align: right; }
        @media (max-width: 768px) { .dyn-row-preco { grid-template-columns: 1fr 1fr 40px; } .dyn-row-preco input[name="mat_desc[]"] { grid-column: 1 / -1; } .dyn-row-preco .mat-tot { display: none; } }
        .btn-del { color: #e74c3c; background: none; border: none; cursor: pointer; font-size: 18px; padding: 5px; }
        .btn-add { background: #576574; color: #fff; border: none; padding: 8px 15px; border-radius: 6px; cursor: pointer; font-size: 14px; transition: 0.2s; display: inline-flex; align-items: center; justify-content: center; }
        .btn-add:hover { background: #2c3e50; }

        /* Fotografias */
        .fotos-botoes { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .btn-foto { border: 2px dashed #dcdde1; border-radius: 10px; padding: 16px 10px; text-align: center; background: #f8f9fa; cursor: pointer; transition: 0.2s; font-weight: 700; color: #2c3e50; display: flex; flex-direction: column; align-items: center; gap: 6px; text-transform: none; font-size: 14px; margin: 0; }
        .btn-foto i { font-size: 26px; color: #b32a2a; }
        .btn-foto small { font-weight: 400; color: #7f8c8d; font-size: 11px; }
        .btn-foto:hover { border-color: #b32a2a; background: #fdf6f6; }
        .fotos-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(110px, 1fr)); gap: 12px; margin-top: 15px; }
        .foto-item { position: relative; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 5px rgba(0,0,0,0.1); aspect-ratio: 1; background: #eee; }
        .foto-item img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .foto-item a { display: block; height: 100%; }
        .foto-item .por-guardar { position: absolute; bottom: 0; left: 0; right: 0; background: rgba(0,0,0,0.55); color: #fff; font-size: 10px; text-align: center; padding: 2px; }
        .btn-rm-foto { position: absolute; top: 5px; right: 5px; background: rgba(231, 76, 60, 0.92); color: white; border: none; border-radius: 50%; width: 26px; height: 26px; cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 12px; }
        .fotos-info { font-size: 12px; color: #7f8c8d; margin-top: 8px; }

        .floating-action-bar { position: fixed; bottom: 20px; right: 20px; left: 20px; max-width: 900px; margin: 0 auto; background: #fff; padding: 15px 25px; border-radius: 12px; box-shadow: 0 -5px 20px rgba(0,0,0,0.15); display: flex; justify-content: flex-end; border: 1px solid #e1e5ea; z-index: 1000; }
        .btn-save { background: #b32a2a; color: #fff; padding: 12px 30px; border-radius: 8px; border: none; font-weight: 700; font-size: 14px; text-transform: uppercase; cursor: pointer; transition: 0.2s; display: flex; align-items: center; gap: 8px; }
        .btn-save:hover { background: #902222; }
        .btn-save:disabled { opacity: 0.7; cursor: wait; }

        .alert { padding: 15px; border-radius: 8px; margin-bottom: 15px; text-align: center; font-weight: 600; }
        .alert-erro { background: #fdeded; color: #b32a2a; border: 1px solid #f9cccc; }
        .alert-sucesso { background: #e8f5e9; color: #2e7d32; border: 1px solid #c8e6c9; }

        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1001; justify-content: center; align-items: center; padding: 20px; }
        .modal.show { display: flex; }
        .modal-content { background: #fff; padding: 30px; border-radius: 12px; width: 100%; max-width: 400px; text-align: center; }
        .modal-btns { display: flex; flex-direction: column; gap: 10px; margin-top: 20px; }
        .btn-primary { background: #3498db; color: #fff; padding: 14px; border-radius: 8px; text-decoration: none; font-weight: 600; font-size: 15px; border: none; cursor: pointer; }
        .btn-secondary { background: #f1f2f6; color: #576574; padding: 14px; border-radius: 8px; text-decoration: none; font-weight: 600; font-size: 15px; border: none; cursor: pointer; }
        .modal-print-content { max-width: 450px; text-align: left; padding: 20px 25px; }
        .modal-print-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #f1f2f6; padding-bottom: 15px; margin-bottom: 15px; }
        .modal-print-header h3 { margin: 0; color: #b32a2a; font-size: 16px; display: flex; align-items: center; gap: 8px; }
        .close-btn { color: #95a5a6; font-size: 22px; cursor: pointer; font-weight: bold; background: none; border: none; padding: 0; line-height: 1; }
        .modal-subtitle { color: #576574; font-size: 14px; font-weight: 700; margin-bottom: 15px; text-align: left; }
        .btn-pdf-option { display: flex; align-items: center; gap: 15px; width: 100%; padding: 15px; background: #fdfdfd; border: 1px solid #e1e5ea; border-radius: 8px; cursor: pointer; text-align: left; transition: all 0.2s; margin-bottom: 10px; font-family: inherit; }
        .btn-pdf-option:hover { background: #f9f9f9; border-color: #b32a2a; }
        .btn-pdf-option i { color: #b32a2a; font-size: 22px; }
        .btn-pdf-option span { color: #2c3e50; font-weight: 600; font-size: 14px; }

        @media (max-width: 768px) {
            .topbar { padding: 10px 15px; }
            .btn-voltar { width: 38px; height: 38px; }
            .user-nome { display: none; }
            .form-grid { grid-template-columns: 1fr; gap: 0; }
            .card { padding: 15px; }
            .tipo-servico { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body class="<?= $remoto ? 'remoto' : '' ?>">

    <header class="topbar">
        <!-- Logótipo leva sempre a index.php -->
        <div class="topbar-left"><a href="index.php" title="Página inicial"><img src="mab.png" alt="MAB" class="logo"></a></div>
        <div class="topbar-right">
            <a href="servicos.php" class="btn-voltar" title="Voltar" aria-label="Voltar"><i class="fa-solid fa-arrow-left"></i></a>
            <div class="user-menu">
                <button type="button" class="user-btn">
                    <div class="user-avatar"><i class="fa-solid fa-user"></i></div>
                    <span class="user-nome"><?= htmlspecialchars($primeiro_nome) ?></span>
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
        <?php if ($mensagem): ?>
            <div class="alert <?= $tipo_mensagem === 'sucesso' ? 'alert-sucesso' : 'alert-erro' ?>"><?= htmlspecialchars($mensagem, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php if ($avisos_fotos_ver): ?>
            <div class="alert alert-erro"><i class="fa-solid fa-triangle-exclamation"></i> O serviço foi gravado, mas algumas fotografias não:<br><?= implode('<br>', array_map(fn($a) => htmlspecialchars($a, ENT_QUOTES, 'UTF-8'), $avisos_fotos_ver)) ?></div>
        <?php endif; ?>

        <div class="header-box">
            <h1><?= htmlspecialchars($titulo_pagina) ?></h1>
            <?php if ($modo_editar): ?>
                <button type="button" class="btn-print" onclick="abrirModalImprimir()"><i class="fa-solid fa-print"></i> Imprimir</button>
            <?php endif; ?>
        </div>

        <form method="POST" id="formServico" enctype="multipart/form-data">
            <?php /* REGRA DE OURO 7 */ ?><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="redirect_action" id="redirect_action" value="voltar">
            <input type="hidden" name="fotos_remover" id="fotos_remover" value="[]">

            <!-- TIPO DE SERVIÇO -->
            <div class="card">
                <h2><i class="fa-solid fa-toolbox"></i> Tipo de Serviço</h2>
                <div class="tipo-servico">
                    <label class="tipo-op <?= !$remoto ? 'ativo' : '' ?>">
                        <input type="radio" name="assistencia_remota" value="0" <?= !$remoto ? 'checked' : '' ?> onchange="mudarTipo()">
                        <i class="fa-solid fa-house-chimney-user"></i>
                        <span><b>Presencial</b><small>Deslocação ao local</small></span>
                    </label>
                    <label class="tipo-op <?= $remoto ? 'ativo' : '' ?>">
                        <input type="radio" name="assistencia_remota" value="1" <?= $remoto ? 'checked' : '' ?> onchange="mudarTipo()">
                        <i class="fa-solid fa-headset"></i>
                        <span><b>Assistência remota</b><small>Por telefone / acesso remoto</small></span>
                    </label>
                </div>
                <div class="aviso-remoto"><i class="fa-solid fa-circle-info"></i> Assistência remota: não leva morada do local nem refeição.</div>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-user"></i> Cliente</h2>
                <div class="form-group">
                    <select name="id_cliente" id="id_cliente" required onchange="toggleNovoCliente(this.value)">
                        <option value="">-- Selecione --</option>
                        <option value="novo" style="font-weight:bold; color:#e67e22;">+ CRIAR NOVO CLIENTE</option>
                        <?php foreach ($clientes as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= ($servico && $servico['id_cliente'] == $c['id']) ? 'selected' : '' ?>><?= htmlspecialchars($c['nome']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="section_novo_cliente" class="hidden-section">
                    <div class="form-group"><label>Nome Completo *</label><input type="text" name="nc_nome" id="nc_nome"></div>
                    <div class="form-grid">
                        <div class="form-group"><label>NIF</label><input type="text" name="nc_nif"></div>
                        <div class="form-group"><label>Telefone</label><input type="text" name="nc_telefone"></div>
                    </div>
                    <div class="form-group"><label>Email</label><input type="email" name="nc_email"></div>
                    <div class="form-group"><label>Morada Faturação</label><input type="text" name="nc_morada"></div>
                    <div class="form-grid">
                        <div class="form-group"><label>Cód. Postal</label><input type="text" name="nc_cp" placeholder="0000-000"></div>
                        <div class="form-group"><label>Cidade</label><input type="text" name="nc_cidade"></div>
                    </div>
                </div>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-users"></i> Equipa</h2>
                <div class="form-group">
                    <label>Colaborador Principal *</label>
                    <input type="text" value="<?= htmlspecialchars($nome_colab_bloqueado) ?>" disabled style="background-color: #f1f2f6; color: #7f8c8d; font-weight: 600; cursor: not-allowed;">
                    <input type="hidden" name="colaborador_1" id="colaborador_1" value="<?= htmlspecialchars((string)$id_colab_bloqueado) ?>">
                </div>

                <div class="switch-container">
                    <label class="switch">
                        <input type="checkbox" name="has_colab2" id="chk_colab2" value="1" onchange="toggleSec('colab2', this)" <?= !empty($servico['colaborador_2']) ? 'checked' : '' ?>>
                        <span class="slider"></span>
                    </label>
                    <label class="switch-label" for="chk_colab2">+ 2º Colaborador?</label>
                </div>

                <div id="sec_colab2" class="hidden-section" style="<?= !empty($servico['colaborador_2']) ? 'display:block;' : '' ?>">
                    <div class="form-group" style="margin-bottom:0;">
                        <label>2º Colaborador *</label>
                        <select name="colaborador_2" id="colaborador_2">
                            <option value="">-- Selecione --</option>
                            <?php foreach ($colaboradores as $c): ?>
                                <option value="<?= (int)$c['id'] ?>" <?= ($servico && $servico['colaborador_2'] == $c['id']) ? 'selected' : '' ?>><?= htmlspecialchars($c['nome']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-clock"></i> <span class="so-presencial">Local e </span>Horários</h2>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Data do Serviço *</label>
                        <input type="date" name="data_servico" value="<?= htmlspecialchars($servico['data_servico'] ?? date('Y-m-d')) ?>" required>
                    </div>
                    <div class="form-group" style="justify-content: flex-end; padding-bottom:10px;">
                        <div class="switch-container" style="margin:0;">
                            <label class="switch">
                                <input type="checkbox" name="has_garantia" id="chk_garantia" value="1" <?= !empty($servico['em_garantia']) ? 'checked' : '' ?>>
                                <span class="slider"></span>
                            </label>
                            <label class="switch-label" for="chk_garantia">Garantia</label>
                        </div>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group"><label>Entrada (1º Horário) *</label><input type="time" name="h1_entrada" id="h1_entrada" value="<?= htmlspecialchars($servico['h1_entrada'] ?? '') ?>" required></div>
                    <div class="form-group"><label>Saída (1º Horário) *</label><input type="time" name="h1_saida" id="h1_saida" value="<?= htmlspecialchars($servico['h1_saida'] ?? '') ?>" required></div>
                </div>

                <div class="switch-container">
                    <label class="switch">
                        <input type="checkbox" name="has_h2" id="chk_h2" value="1" onchange="toggleSec('h2', this)" <?= !empty($servico['h2_entrada']) ? 'checked' : '' ?>>
                        <span class="slider"></span>
                    </label>
                    <label class="switch-label" for="chk_h2">+ 2º Horário?</label>
                </div>

                <div id="sec_h2" class="hidden-section" style="<?= !empty($servico['h2_entrada']) ? 'display:block;' : '' ?>">
                    <div class="form-grid">
                        <div class="form-group" style="margin-bottom:0;"><label>Entrada (2º Horário) *</label><input type="time" name="h2_entrada" id="h2_entrada" value="<?= htmlspecialchars($servico['h2_entrada'] ?? '') ?>"></div>
                        <div class="form-group" style="margin-bottom:0;"><label>Saída (2º Horário) *</label><input type="time" name="h2_saida" id="h2_saida" value="<?= htmlspecialchars($servico['h2_saida'] ?? '') ?>"></div>
                    </div>
                </div>

                <div class="so-presencial">
                    <div class="switch-container">
                        <label class="switch">
                            <input type="checkbox" name="has_refeicao" id="chk_refeicao" value="1" onchange="toggleSec('refeicao', this)" <?= !empty($servico['custo_refeicao_1']) ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                        <label class="switch-label" for="chk_refeicao">+ Refeição?</label>
                    </div>

                    <div id="sec_refeicao" class="hidden-section" style="<?= !empty($servico['custo_refeicao_1']) ? 'display:block;' : '' ?>">
                        <div class="form-grid">
                            <div id="group_ref1" class="form-group" style="margin-bottom:0;">
                                <label>Custo Refeição (Colaborador 1) *</label>
                                <input type="text" name="custo_refeicao_1" id="custo_refeicao_1" value="<?= htmlspecialchars($_POST['custo_refeicao_1'] ?? $servico['custo_refeicao_1'] ?? '') ?>" placeholder="0,00" onblur="formatCusto(this)">
                            </div>
                            <div id="group_ref2" class="form-group" style="display:<?= !empty($servico['colaborador_2']) ? 'block' : 'none' ?>; margin-bottom:0;">
                                <label>Custo Refeição (Colaborador 2)</label>
                                <input type="text" name="custo_refeicao_2" id="custo_refeicao_2" value="<?= htmlspecialchars($_POST['custo_refeicao_2'] ?? $servico['custo_refeicao_2'] ?? '') ?>" placeholder="0,00" onblur="formatCusto(this)">
                            </div>
                        </div>
                    </div>

                    <div class="form-group" style="margin-top: 15px;">
                        <label>Morada do Local *</label>
                        <input type="text" name="morada" id="gps_morada" value="<?= htmlspecialchars($servico['morada'] ?? '') ?>" class="obrig-presencial">
                        <button type="button" class="btn-gps" onclick="getGPS(this)"><i class="fa-solid fa-crosshairs"></i> GPS</button>
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label>Código Postal *</label>
                        <input type="text" name="codigo_postal" id="gps_cp" value="<?= htmlspecialchars($servico['codigo_postal'] ?? '') ?>" class="obrig-presencial" placeholder="0000-000">
                    </div>
                </div>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-screwdriver-wrench"></i> Trabalho Realizado</h2>
                <div class="form-group" style="margin-bottom:0;">
                    <textarea name="trabalho_realizado" rows="5" required placeholder="Descreva os trabalhos executados..."><?= htmlspecialchars($servico['trabalho_realizado'] ?? '') ?></textarea>
                </div>
            </div>

            <!-- FOTOGRAFIAS -->
            <div class="card">
                <h2><i class="fa-solid fa-camera"></i> Fotografias</h2>
                <div class="fotos-botoes">
                    <label class="btn-foto" for="foto_camara">
                        <i class="fa-solid fa-camera"></i> Tirar fotografia
                        <small>Abre a câmara</small>
                    </label>
                    <label class="btn-foto" for="foto_anexar">
                        <i class="fa-solid fa-images"></i> Anexar fotografias
                        <small>Galeria ou ficheiros (várias de uma vez)</small>
                    </label>
                </div>
                <!-- Os dois botões juntam as fotografias neste campo (é o que é enviado) -->
                <input type="file" id="foto_camara" accept="image/*" capture="environment" style="display:none;" onchange="juntarFotos(this)">
                <input type="file" id="foto_anexar" accept="image/*" multiple style="display:none;" onchange="juntarFotos(this)">
                <input type="file" name="fotos[]" id="input_fotos" multiple accept="image/*" style="display:none;">

                <div class="fotos-grid" id="galeria_fotos">
                    <?php foreach ($fotos_db as $f): $fid = 'foto_' . md5($f); ?>
                        <div class="foto-item" id="<?= $fid ?>">
                            <a href="imagens/<?= rawurlencode($f) ?>" target="_blank" title="Ver em tamanho real"><img src="imagens/<?= rawurlencode($f) ?>" loading="lazy" alt="Fotografia do serviço"></a>
                            <button type="button" class="btn-rm-foto" data-foto="<?= htmlspecialchars($f) ?>" data-div="<?= $fid ?>" onclick="marcarFotoRemocao(this)" title="Retirar"><i class="fa-solid fa-xmark"></i></button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="fotos-info">JPG, PNG ou WEBP. As fotografias grandes são reduzidas antes de enviar. Pode tirar ou anexar várias vezes antes de gravar.</div>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-box"></i> Materiais Utilizados</h2>
                <div id="wrap_mat">
                    <?php if ($modo_editar && !empty($materiais_db)): foreach ($materiais_db as $m): ?>
                        <div class="dyn-row<?= $is_admin ? ' dyn-row-preco' : '' ?>">
                            <input type="text" name="mat_desc[]" value="<?= htmlspecialchars($m['desc'] ?? '') ?>">
                            <input type="number" step="0.01" name="mat_qtd[]" value="<?= htmlspecialchars($m['qtd'] ?? '') ?>" oninput="totalMateriais()">
                            <input type="<?= $is_admin ? 'number' : 'hidden' ?>" step="0.01" min="0" name="mat_preco[]" class="mat-preco" placeholder="€/un." title="Preço unitário sem IVA" value="<?= isset($m['preco']) ? htmlspecialchars((string)$m['preco']) : '' ?>" oninput="totalMateriais()">
                            <?php if ($is_admin): ?><span class="mat-tot"></span><?php endif; ?>
                            <button type="button" class="btn-del" onclick="this.parentElement.remove()"><i class="fa-solid fa-trash-can"></i></button>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
                <button type="button" class="btn-add" onclick="addLinha('mat')"><i class="fa-solid fa-plus"></i></button>
                <?php if ($is_admin): ?><div class="mat-resumo">Preço unitário sem IVA. Total dos materiais: <strong id="mat_total">0,00 €</strong></div><?php endif; ?>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-receipt"></i> Faturas Fornecedor / Despesas</h2>
                <div id="wrap_fat">
                    <?php if ($modo_editar && !empty($faturas_db)): foreach ($faturas_db as $f): ?>
                        <div class="dyn-row dyn-row-fat">
                            <input type="text" name="fat_forn[]" value="<?= htmlspecialchars($f['forn'] ?? '') ?>">
                            <input type="text" name="fat_num[]" value="<?= htmlspecialchars($f['num'] ?? '') ?>">
                            <button type="button" class="btn-del" onclick="this.parentElement.remove()"><i class="fa-solid fa-trash-can"></i></button>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
                <button type="button" class="btn-add" onclick="addLinha('fat')"><i class="fa-solid fa-plus"></i></button>
            </div>

            <?php if ($modo_editar): ?>
            <div class="card" style="border-left: 4px solid #f39c12; margin-bottom:40px;">
                <h2><i class="fa-solid fa-file-invoice-dollar"></i> Faturação a Cliente</h2>
                <div class="switch-container" style="margin-bottom:0;">
                    <label class="switch">
                        <input type="checkbox" name="has_faturacao" id="chk_faturacao" value="1" onchange="toggleSec('faturacao', this)" <?= !empty($servico['faturado']) ? 'checked' : '' ?>>
                        <span class="slider"></span>
                    </label>
                    <label class="switch-label" for="chk_faturacao" style="color:#f39c12;">Já está faturado?</label>
                </div>
                <div id="sec_faturacao" class="hidden-section" style="<?= !empty($servico['faturado']) ? 'display:block; margin-top:15px;' : 'margin-top:15px;' ?>">
                    <div class="form-grid">
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Número da Fatura *</label>
                            <input type="text" name="fatura_num" id="fatura_num" value="<?= htmlspecialchars($servico['fatura_num'] ?? '') ?>" placeholder="Ex: FA 2026/01">
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Data da Fatura *</label>
                            <input type="date" name="fatura_data" id="fatura_data" value="<?= htmlspecialchars($servico['fatura_data'] ?? '') ?>">
                        </div>
                        <?php if ($is_admin): ?>
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Valor faturado (sem IVA)</label>
                            <input type="number" step="0.01" min="0" name="valor_faturado" id="valor_faturado" value="<?= isset($servico['valor_faturado']) && $servico['valor_faturado'] !== null ? htmlspecialchars((string)$servico['valor_faturado']) : '' ?>" placeholder="0,00 €">
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div class="floating-action-bar">
                <button type="submit" class="btn-save"><i class="fa-solid fa-floppy-disk"></i> GUARDAR SERVIÇO</button>
            </div>
        </form>
    </div>

    <div class="modal" id="modalRedirect">
        <div class="modal-content">
            <h3 style="color:#2c3e50;"><i class="fa-solid fa-circle-check" style="color:#2ecc71;"></i> Guardar Serviço</h3>
            <p>O que deseja fazer depois de gravar?</p>
            <div class="modal-btns" style="flex-direction:column;">
                <button type="button" onclick="confirmarRedirect('voltar')" class="btn-secondary"><i class="fa-solid fa-arrow-left"></i> Gravar e voltar à lista</button>
                <button type="button" onclick="confirmarRedirect('continuar')" class="btn-primary"><i class="fa-solid fa-pen-to-square"></i> Gravar e continuar</button>
                <button type="button" onclick="confirmarRedirect('imprimir')" class="btn-secondary"><i class="fa-solid fa-print"></i> Gravar e imprimir</button>
                <button type="button" onclick="document.getElementById('modalRedirect').classList.remove('show')" class="btn-secondary" style="background:#fff; color:#7f8c8d;">Cancelar</button>
            </div>
        </div>
    </div>

    <div class="modal" id="modalImprimir">
        <div class="modal-content modal-print-content">
            <div class="modal-print-header">
                <h3><i class="fa-solid fa-print"></i> Gerar Documento</h3>
                <button type="button" class="close-btn" onclick="fecharModalImprimir()">&times;</button>
            </div>
            <div class="modal-subtitle">Serviço Nº <?= (int)($id ?? 0) ?></div>
            <button type="button" class="btn-pdf-option" onclick="gerarPDF('cliente')">
                <i class="fa-solid fa-file-pdf"></i>
                <span>Serviço Cliente (Resumo)</span>
            </button>
            <?php if ($is_admin): ?>
            <button type="button" class="btn-pdf-option" onclick="gerarPDF('completa')">
                <i class="fa-solid fa-file-pdf"></i>
                <span>Serviço Gestão (Completo)</span>
            </button>
            <?php endif; ?>
        </div>
    </div>

    <script>
        const isPostSavePrint = <?= (isset($_GET['acao']) && $_GET['acao'] === 'imprimir') ? 'true' : 'false' ?>;
        const ID_SERVICO = <?= (int)($id ?? 0) ?>;

        function abrirModalImprimir() { document.getElementById('modalImprimir').classList.add('show'); }
        function fecharModalImprimir() {
            document.getElementById('modalImprimir').classList.remove('show');
            if (isPostSavePrint) window.location.href = 'servicos.php';
        }
        function gerarPDF(tipo) {
            if (ID_SERVICO > 0) window.open('servico_pdf.php?id=' + ID_SERVICO + '&tipo=' + encodeURIComponent(tipo), '_blank');
            fecharModalImprimir();
        }

        // ---------- TIPO DE SERVIÇO (presencial / assistência remota) ----------
        function mudarTipo() {
            const remoto = document.querySelector('input[name="assistencia_remota"]:checked').value === '1';
            document.body.classList.toggle('remoto', remoto);
            document.querySelectorAll('.tipo-op').forEach(l => l.classList.toggle('ativo', l.querySelector('input').checked));
            // Morada e código postal só são obrigatórios no serviço presencial
            document.querySelectorAll('.obrig-presencial').forEach(el => { if (remoto) el.removeAttribute('required'); else el.setAttribute('required', 'required'); });
            const ref = document.getElementById('chk_refeicao');
            if (remoto && ref.checked) { ref.checked = false; toggleSec('refeicao', ref); }
        }

        function toggleNovoCliente(val) {
            const div = document.getElementById('section_novo_cliente');
            const nomeInput = document.getElementById('nc_nome');
            if (val === 'novo') { div.style.display = 'block'; nomeInput.setAttribute('required', 'required'); }
            else { div.style.display = 'none'; nomeInput.removeAttribute('required'); }
        }

        function toggleSec(type, checkbox) {
            const s = document.getElementById('sec_' + type);
            if (!checkbox.checked) {
                s.style.display = 'none';
                if (type !== 'refeicao' && type !== 'faturacao') s.querySelectorAll('input, select').forEach(el => el.removeAttribute('required'));
                if (type === 'refeicao') document.getElementById('custo_refeicao_1').removeAttribute('required');
                if (type === 'faturacao') { document.getElementById('fatura_num').removeAttribute('required'); document.getElementById('fatura_data').removeAttribute('required'); }
            } else {
                s.style.display = 'block';
                if (type !== 'refeicao' && type !== 'faturacao') s.querySelectorAll('input, select').forEach(el => el.setAttribute('required', 'required'));
                if (type === 'refeicao') document.getElementById('custo_refeicao_1').setAttribute('required', 'required');
                if (type === 'faturacao') { document.getElementById('fatura_num').setAttribute('required', 'required'); document.getElementById('fatura_data').setAttribute('required', 'required'); }
                if (type === 'colab2') updateColab2();
            }
        }

        function updateColab2() {
            const c1 = document.getElementById('colaborador_1').value;
            const s2 = document.getElementById('colaborador_2');
            const ref2 = document.getElementById('group_ref2');
            if (!s2) return;
            for (let o of s2.options) o.style.display = (o.value === c1 && c1 !== "") ? 'none' : 'block';
            const sectionColab2 = document.getElementById('sec_colab2');
            ref2.style.display = (sectionColab2.style.display === 'block' && c1 !== "") ? 'block' : 'none';
            if (s2.value === c1) s2.value = "";
        }

        function getGPS(btn) {
            if (!navigator.geolocation) return alert("GPS não suportado no seu dispositivo.");
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
            navigator.geolocation.getCurrentPosition(function(pos) {
                fetch('https://nominatim.openstreetmap.org/reverse?format=json&lat=' + pos.coords.latitude + '&lon=' + pos.coords.longitude)
                .then(res => res.json())
                .then(data => {
                    const addr = data.address || {};
                    document.getElementById('gps_morada').value = (addr.road || '') + ' ' + (addr.house_number || '') + ', ' + (addr.suburb || addr.city || addr.town || '');
                    document.getElementById('gps_cp').value = addr.postcode || '';
                    btn.innerHTML = '<i class="fa-solid fa-crosshairs"></i> GPS';
                }).catch(() => { alert("Erro ao contactar serviço de mapas."); btn.innerHTML = '<i class="fa-solid fa-crosshairs"></i> GPS'; });
            }, function() {
                alert("Por favor, ative a localização no seu telemóvel/browser."); btn.innerHTML = '<i class="fa-solid fa-crosshairs"></i> GPS';
            });
        }

        const EH_ADMIN = <?= $is_admin ? 'true' : 'false' ?>;
        // Total de cada linha de material (qtd × €/un.) e total geral — só para a administração
        function totalMateriais() {
            if (!EH_ADMIN) return;
            const fmt = v => v.toLocaleString('pt-PT', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
            let tot = 0;
            document.querySelectorAll('#wrap_mat .dyn-row').forEach(r => {
                const q = parseFloat(r.querySelector('[name="mat_qtd[]"]').value) || 0;
                const p = parseFloat(r.querySelector('[name="mat_preco[]"]').value);
                const t = isNaN(p) ? null : q * p;
                if (t !== null) tot += t;
                const c = r.querySelector('.mat-tot'); if (c) c.textContent = t === null ? '' : fmt(t);
            });
            const el = document.getElementById('mat_total'); if (el) el.textContent = fmt(tot);
        }
        document.addEventListener('DOMContentLoaded', totalMateriais);

        function addLinha(tipo) {
            const w = document.getElementById('wrap_' + tipo);
            const d = document.createElement('div');
            if (tipo === 'mat') {
                d.className = 'dyn-row' + (EH_ADMIN ? ' dyn-row-preco' : '');
                d.innerHTML = '<input type="text" name="mat_desc[]" placeholder="Descrição"><input type="number" step="0.01" name="mat_qtd[]" placeholder="Qtd" oninput="totalMateriais()">'
                    + '<input type="' + (EH_ADMIN ? 'number' : 'hidden') + '" step="0.01" min="0" name="mat_preco[]" class="mat-preco" placeholder="€/un." title="Preço unitário sem IVA" oninput="totalMateriais()">'
                    + (EH_ADMIN ? '<span class="mat-tot"></span>' : '') + '<button type="button" class="btn-del" onclick="this.parentElement.remove()"><i class="fa-solid fa-trash-can"></i></button>';
            } else {
                d.className = 'dyn-row dyn-row-fat';
                d.innerHTML = '<input type="text" name="fat_forn[]" placeholder="Fornecedor"><input type="text" name="fat_num[]" placeholder="Nº Fatura/Talão"><button type="button" class="btn-del" onclick="this.parentElement.remove()"><i class="fa-solid fa-trash-can"></i></button>';
            }
            w.appendChild(d);
        }

        function formatCusto(el) {
            if (el.value !== "") {
                let val = parseFloat(el.value.replace(',', '.')) || 0;
                el.value = val.toFixed(2).replace('.', ',');
            }
        }

        // ---------- FOTOGRAFIAS ----------
        // «Tirar fotografia» e «Anexar fotografias» juntam-se no campo #input_fotos (o que é enviado).
        // As fotografias grandes são reduzidas no browser (máx. 1920 px, já endireitadas) antes de enviar.
        const FOTO_MAX_PX = 1920, FOTO_QUALIDADE = 0.85;
        let fotosNovas = [];
        let fotosEmPreparacao = 0;
        function estadoPreparacao(delta) {
            fotosEmPreparacao += delta;
            document.querySelectorAll('.btn-save').forEach(b => {
                if (!b.dataset.txt) b.dataset.txt = b.innerHTML;
                b.disabled = fotosEmPreparacao > 0;
                b.innerHTML = fotosEmPreparacao > 0 ? '<i class="fa-solid fa-spinner fa-spin"></i> A PREPARAR FOTOGRAFIAS...' : b.dataset.txt;
            });
        }
        async function reduzirFoto(file) {
            if (!/^image\/(jpeg|png|webp|heic|heif)$/i.test(file.type) || typeof createImageBitmap !== 'function') return file;
            try {
                const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
                const f = Math.min(1, FOTO_MAX_PX / Math.max(bmp.width, bmp.height));
                if (f === 1 && file.size < 1.5 * 1024 * 1024 && /jpeg|png/i.test(file.type)) { bmp.close && bmp.close(); return file; }
                const c = document.createElement('canvas');
                c.width = Math.round(bmp.width * f); c.height = Math.round(bmp.height * f);
                const ctx = c.getContext('2d');
                ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
                ctx.drawImage(bmp, 0, 0, c.width, c.height);
                bmp.close && bmp.close();
                const blob = await new Promise(r => c.toBlob(r, 'image/jpeg', FOTO_QUALIDADE));
                if (!blob) return file;
                return new File([blob], (file.name || 'foto').replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg', lastModified: Date.now() });
            } catch (e) { return file; }
        }
        async function juntarFotos(origem) {
            const escolhidas = Array.from(origem.files || []).filter(f => (f.type || '').startsWith('image/'));
            origem.value = '';   // permite voltar a escolher / tirar outra
            if (!escolhidas.length) return;
            estadoPreparacao(1);
            try { for (const f of escolhidas) fotosNovas.push(await reduzirFoto(f)); }
            finally { estadoPreparacao(-1); }
            desenharFotosNovas();
        }
        function desenharFotosNovas() {
            const input = document.getElementById('input_fotos');
            if (typeof DataTransfer === 'function') {
                const dt = new DataTransfer();
                fotosNovas.forEach(f => dt.items.add(f));
                input.files = dt.files;
            }
            const galeria = document.getElementById('galeria_fotos');
            galeria.querySelectorAll('.foto-nova').forEach(el => el.remove());
            fotosNovas.forEach((f, i) => {
                const div = document.createElement('div');
                div.className = 'foto-item foto-nova';
                div.innerHTML = '<img src="' + URL.createObjectURL(f) + '" style="opacity:0.8;" alt="">'
                    + '<div class="por-guardar">Por guardar</div>'
                    + '<button type="button" class="btn-rm-foto" title="Retirar"><i class="fa-solid fa-xmark"></i></button>';
                div.querySelector('button').addEventListener('click', () => { fotosNovas.splice(i, 1); desenharFotosNovas(); });
                galeria.appendChild(div);
            });
        }
        let fotosParaRemover = [];
        function marcarFotoRemocao(btn) {
            if (!confirm("Retirar esta fotografia? (fica guardada no arquivo)")) return;
            fotosParaRemover.push(btn.dataset.foto);
            document.getElementById('fotos_remover').value = JSON.stringify(fotosParaRemover);
            document.getElementById(btn.dataset.div).style.display = 'none';
        }

        // ---------- GRAVAR ----------
        let isRedirectChosen = false;
        const form = document.getElementById('formServico');
        form.addEventListener('submit', function(e) {
            if (fotosEmPreparacao > 0) { e.preventDefault(); alert('Aguarde: as fotografias ainda estão a ser preparadas.'); return; }
            if (!isRedirectChosen) {
                e.preventDefault();
                const h1i = document.getElementById('h1_entrada').value;
                const h1s = document.getElementById('h1_saida').value;
                if (h1i && h1s && h1i >= h1s) return alert("Erro: A Saída (1) tem de ser superior à Entrada (1).");
                if (document.getElementById('chk_h2').checked) {
                    const h2i = document.getElementById('h2_entrada').value;
                    const h2s = document.getElementById('h2_saida').value;
                    if (h1s && h2i && h1s >= h2i) return alert("Erro: A Entrada (2) tem de ser posterior à Saída (1).");
                    if (h2i && h2s && h2i >= h2s) return alert("Erro: A Saída (2) tem de ser superior à Entrada (2).");
                }
                document.getElementById('modalRedirect').classList.add('show');
            }
        });
        function confirmarRedirect(escolha) {
            document.getElementById('redirect_action').value = escolha;
            isRedirectChosen = true;
            document.getElementById('modalRedirect').classList.remove('show');
            const b = document.querySelector('.btn-save'); if (b) { b.disabled = true; b.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> A GRAVAR...'; }
            form.submit();
        }

        // Menu do utilizador: abre com um toque em ecrãs táteis
        (function () {
            const menu = document.querySelector('.user-menu'); if (!menu) return;
            menu.querySelector('.user-btn').addEventListener('click', function (e) { e.stopPropagation(); menu.classList.toggle('aberto'); });
            document.addEventListener('click', function () { menu.classList.remove('aberto'); });
        })();

        window.addEventListener('load', function () {
            updateColab2();
            mudarTipo();
            if (isPostSavePrint) abrirModalImprimir();
        });
    </script>
</body>
</html>
