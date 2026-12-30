<?php
session_start();
require_once 'db.php';

// REGRA DE OURO 1: Validação de sessão
if (!isset($_SESSION['user_id'])) { 
    header("Location: index.php"); 
    exit; 
}

if (file_exists('functions.php')) { 
    require_once 'functions.php'; 
} else { 
    function registrarLog($pdo, $acao, $modulo) { return true; } 
}

// REGRA DE OURO 7: token CSRF
if (!function_exists('gerar_csrf_token')) {
    function gerar_csrf_token() { if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); return $_SESSION['csrf_token']; }
    function validar_csrf_token($t) { return !empty($_SESSION['csrf_token']) && !empty($t) && hash_equals($_SESSION['csrf_token'], (string)$t); }
}

$perfil_user = $_SESSION['perfil'] ?? '';
$is_admin = in_array($perfil_user, ['admin', 'administrativo']);

// REGRA DE OURO 2: Acesso Restrito pela Matriz
$stmt_perm = $pdo->prepare("SELECT modulo FROM permissoes WHERE grupo = :perfil AND pode_aceder = 1");
$stmt_perm->execute(['perfil' => $perfil_user]);
$meus_acessos = $stmt_perm->fetchAll(PDO::FETCH_COLUMN);

if (!$is_admin && !in_array('clientes', $meus_acessos)) {
    header("Location: index.php?erro=sem_permissao");
    exit;
}

// REGRA DE OURO 3: 1º Nome no Avatar
$nome_completo = $_SESSION['nome'] ?? 'Utilizador';
$primeiro_nome = explode(' ', trim($nome_completo))[0];

$mensagem = '';
$tipo_mensagem = '';

if (isset($_GET['sucesso']) && $_GET['sucesso'] == 'apagado') {
    $mensagem = "Cliente removido da lista (a ficha fica guardada como inativa).";
    $tipo_mensagem = "sucesso";
}

// --- LÓGICA PARA APAGAR CLIENTE ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['btn_confirmar_apagar'])) {
    
    if (!validar_csrf_token($_POST['csrf_token'] ?? '')) {
        $mensagem = "Sessão expirada. Recarregue a página e tente de novo.";
        $tipo_mensagem = "erro";
    } elseif (!$is_admin) {
        $mensagem = "Erro: Não tem permissão para apagar clientes.";
        $tipo_mensagem = "erro";
    } else {
        $id_cliente = filter_input(INPUT_POST, 'id_cliente_apagar', FILTER_VALIDATE_INT);
        $pass_introduzida = $_POST['pass_seguranca'] ?? '';

        $stmt_pass = $pdo->prepare("SELECT valor FROM configuracoes WHERE chave = 'password_apagar' LIMIT 1");
        $stmt_pass->execute();
        $pass_config = $stmt_pass->fetchColumn();

        if (empty($pass_introduzida) || !hash_equals((string)$pass_config, (string)$pass_introduzida)) {
            $mensagem = "Password de segurança incorreta. Operação cancelada.";
            $tipo_mensagem = "erro";
        } else {
            // Verificar se o cliente está referenciado (Ex: orçamentos ou obras)
            $tabelas_verificar = ['orcamentos', 'obras'];
            $referenciado = false;

            foreach ($tabelas_verificar as $tabela) {
                try {
                    $stmt_ref = $pdo->prepare("SELECT COUNT(*) FROM $tabela WHERE id_cliente = :id");
                    $stmt_ref->execute(['id' => $id_cliente]);
                    if ($stmt_ref->fetchColumn() > 0) {
                        $referenciado = true;
                        break;
                    }
                } catch (PDOException $e) {}
            }

            if ($referenciado) {
                $mensagem = "Não é possível apagar este cliente pois possui orçamentos ou obras associadas.";
                $tipo_mensagem = "erro";
            } else {
                try {
                    // Nunca perder dados: o cliente não é apagado, fica inativo (sai da lista, a ficha continua guardada)
                    $stmt_del = $pdo->prepare("UPDATE clientes SET ativo = 0 WHERE id = :id");
                    $stmt_del->execute(['id' => $id_cliente]);
                    registrarLog($pdo, "Arquivou (desativou) cliente ID: $id_cliente", "Clientes");
                    header("Location: clientes.php?sucesso=apagado");
                    exit;
                } catch (Exception $e) {
                    $mensagem = "Erro ao apagar: " . $e->getMessage();
                    $tipo_mensagem = "erro";
                }
            }
        }
    }
}

// Todos os clientes ATIVOS numa só lista, por ordem alfabética (o tipo aparece em cada linha)
$clientes = $pdo->query("SELECT * FROM clientes WHERE ativo = 1")->fetchAll(PDO::FETCH_ASSOC);
$coll = class_exists('Collator') ? new Collator('pt_PT') : null;
$sem_acentos = function ($t) { $t = trim((string)$t); $x = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t); return mb_strtolower($x !== false ? $x : $t); };
usort($clientes, fn($a, $b) => $coll ? $coll->compare(trim((string)$a['nome']), trim((string)$b['nome'])) : strcmp($sem_acentos($a['nome']), $sem_acentos($b['nome'])));
$n_obra = count(array_filter($clientes, fn($c) => ($c['tipo_cliente'] ?? '') === 'Obra'));
$n_pontual = count(array_filter($clientes, fn($c) => ($c['tipo_cliente'] ?? '') === 'Pontual'));
?>
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Clientes - Gestão MAB</title>
    <?php /* REGRA DE OURO 8 */ ?>
    <link rel="icon" type="image/png" href="/mab.png">
    <link rel="apple-touch-icon" href="/mab.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; background-color: #f7f9fc; margin: 0; color: #333; padding-bottom: 50px; }
        * { box-sizing: border-box; }
        
        /* TOPBAR MINIMALISTA REGRA DE OURO */
        .topbar { background-color: #fff; padding: 15px 40px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; z-index: 100; }
        .topbar-left .logo { height: 40px; }
        .topbar-center { display: flex; align-items: center; gap: 20px; flex: 1;}
        .topbar-right { display: flex; align-items: center; gap: 30px; }
        
        .btn-back { width: 40px; height: 40px; border-radius: 50%; background: #fff; border: 1px solid #e8ecf1; color: #576574; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; font-size: 16px; transition: 0.2s; }
        .btn-back:hover { background: #eef2f6; color: #34495e; transform: translateX(-2px); }
        
        .user-menu { position: relative; display: inline-block;}
        .user-btn { background: none; border: none; font-size: 15px; font-weight: 600; color: #2c3e50; cursor: pointer; display: flex; align-items: center; gap: 8px; }
        .user-avatar { background: #e74c3c; color: white; width: 28px; height: 28px; border-radius: 50%; display: flex; justify-content: center; align-items: center; font-size: 14px; border: 2px solid #fadbd8; }
        
        .dropdown-content { display: none; position: absolute; right: 0; top: 100%; margin-top: 10px; background: #fff; min-width: 180px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); border-radius: 8px; overflow: hidden; border: 1px solid #f1f2f6; z-index:200;}
        .dropdown-content a { color: #576574; padding: 12px 20px; text-decoration: none; display: block; font-size: 14px; }
        .dropdown-content a:hover { background: #fdf2f2; color: #3498db; }
        .user-menu.aberto .dropdown-content { display: block; }
        @media (hover: hover) { .user-menu:hover .dropdown-content { display: block; } }

        .container { max-width: 1300px; margin: 30px auto; padding: 0 15px; }
        
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; }
        .page-title { margin: 0; color: #2c3e50; font-size: 24px; font-weight: 800; display: flex; align-items: center; gap: 10px; }
        .page-title i { color: #3498db; }
        
        .btn-primary { background: #3498db; color: #fff; padding: 12px 24px; border-radius: 8px; text-decoration: none; font-weight: 700; cursor: pointer; border: none; display: inline-flex; align-items: center; gap: 8px; transition: 0.2s;}
        .btn-primary:hover { background: #2980b9; transform: translateY(-2px); }

        .alert { padding: 15px; border-radius: 8px; margin-bottom: 20px; text-align: center; font-weight: 600; }
        .alert-erro { background: #fdeded; color: #e74c3c; border: 1px solid #f9cccc; }
        .alert-sucesso { background: #ebf5fb; color: #3498db; border: 1px solid #d6eaf8; }

        /* PESQUISA E FILTRO */
        .barra { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-bottom: 15px; }
        .barra .pesq { flex: 1; min-width: 220px; position: relative; }
        .barra .pesq i { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #95a5a6; }
        .barra input { width: 100%; padding: 12px 14px 12px 40px; border: 1px solid #dcdde1; border-radius: 8px; font-size: 14px; outline: none; font-family: inherit; }
        .barra input:focus { border-color: #3498db; }
        .chips { display: flex; gap: 6px; }
        .chip { padding: 10px 14px; border: 1px solid #dcdde1; background: #fff; border-radius: 20px; font-size: 13px; font-weight: 600; color: #576574; cursor: pointer; font-family: inherit; }
        .chip.ativo { background: #ebf5fb; border-color: #3498db; color: #3498db; }
        .conta { font-size: 12px; color: #95a5a6; margin: -5px 0 12px; }
        .tipo { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .tipo-obra { background: #fef5e7; color: #d35400; }
        .tipo-pontual { background: #eafaf1; color: #1e8449; }
        .tipo-outro { background: #f1f2f6; color: #7f8c8d; }
        tr.linha-obra td:first-child { box-shadow: inset 4px 0 0 #e67e22; }
        tr.linha-pontual td:first-child { box-shadow: inset 4px 0 0 #27ae60; }

        .card { background: #fff; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); border: 1px solid #e1e5ea; overflow: hidden; }
        
        table { width: 100%; border-collapse: collapse; }
        th { padding: 15px 20px; background: #f8f9fa; color: #576574; font-size: 11px; text-transform: uppercase; text-align: left; border-bottom: 2px solid #e1e5ea; }
        td { padding: 15px 20px; border-bottom: 1px solid #f1f2f6; font-size: 14px; color: #2c3e50; vertical-align: middle; }
        tr:hover { background: #fdfcfb; }
        
        .acoes-coluna { display: flex; gap: 8px; }
        .btn-icon { color: #576574; background: #f1f2f6; padding: 8px; border-radius: 6px; text-decoration: none; transition: 0.2s; display: inline-flex; width: 32px; height: 32px; align-items: center; justify-content: center; font-size:15px; border:none; cursor:pointer;}
        .btn-edit:hover { background: #e1e5ea; color: #3498db; }
        .btn-del { color: #e74c3c; background: #fdeded; }
        .btn-del:hover { background: #fadbd8; color: #c0392b; }

        /* MODAIS */
        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1001; justify-content: center; align-items: center; backdrop-filter: blur(2px); }
        .modal-content { background: #fff; padding: 30px; border-radius: 12px; width: 90%; max-width: 400px; text-align: center; box-shadow: 0 20px 50px rgba(0,0,0,0.2); }
        .modal-content h3 { color: #e74c3c; margin-top: 0; margin-bottom: 15px; display: flex; align-items: center; justify-content: center; gap: 8px;}
        .modal-content input[type="password"] { width: 100%; padding: 12px; margin: 20px 0; border: 1px solid #dcdde1; border-radius: 6px; font-size: 15px; outline: none; transition: 0.2s;}
        .modal-content input[type="password"]:focus { border-color: #e74c3c; }
        
        .modal-btns { display: flex; gap: 10px; margin-top: 15px; }
        .modal-btns button { flex: 1; padding: 12px; border: none; border-radius: 8px; font-weight: 600; cursor: pointer; transition: 0.2s; }
        .btn-cancel { background: #f1f2f6; color: #576574; }
        .btn-cancel:hover { background: #e1e5ea; }
        .btn-danger { background: #e74c3c; color: #fff; }
        .btn-danger:hover { background: #c0392b; }

        @media (max-width: 768px) {
            .topbar { padding: 15px 20px; }
            .topbar-center { display: none; }
            .chips { width: 100%; }
            .chip { flex: 1; padding: 10px 6px; }
            tr.linha-obra { border-left: 4px solid #e67e22; }
            tr.linha-pontual { border-left: 4px solid #27ae60; }
            tr.linha-obra td:first-child, tr.linha-pontual td:first-child { box-shadow: none; }
            .card { background: transparent; border: none; box-shadow: none; }
            table, thead, tbody, th, td, tr { display: block; }
            thead tr { position: absolute; top: -9999px; left: -9999px; }
            tr { background: #fff; margin-bottom: 15px; border-radius: 12px; border: 1px solid #e1e5ea; box-shadow: 0 4px 10px rgba(0,0,0,0.03); padding: 5px 0; }
            td { border: none; border-bottom: 1px solid #f1f2f6; position: relative; padding: 12px 15px 12px 40%; text-align: right; min-height: 24px; display: flex; justify-content: flex-end; align-items: center; }
            td::before { content: attr(data-label); position: absolute; left: 15px; width: 35%; text-align: left; font-weight: 700; color: #576574; font-size: 11px; text-transform: uppercase; }
            td:last-child { border-bottom: none; }
        }
    </style>
</head>
<body>

    <header class="topbar">
        <div class="topbar-left"><a href="index.php"><img src="mab.png" alt="MAB" class="logo"></a></div>
        <div class="topbar-center">
            </div>
        <div class="topbar-right">
            <a href="index.php" class="btn-back" title="Voltar" aria-label="Voltar"><i class="fa-solid fa-arrow-left"></i></a>
            <div class="user-menu">
                <button class="user-btn">
                    <div class="user-avatar"><i class="fa-solid fa-user"></i></div>
                    <?= htmlspecialchars($primeiro_nome) ?> 
                    <i class="fa-solid fa-chevron-down" style="font-size: 10px;"></i>
                </button>
                <div class="dropdown-content">
                    <a href="perfil.php"><i class="fa-solid fa-id-badge" style="width:20px;"></i> O meu perfil</a>
                    <?php if ($is_admin): ?>
                        <a href="configuracoes.php"><i class="fa-solid fa-gear" style="width:20px;"></i> Configurações</a>
                    <?php endif; ?>
                    <a href="index.php?logout=1" style="color: #e74c3c; border-top: 1px solid #f1f2f6;"><i class="fa-solid fa-right-from-bracket" style="width:20px;"></i> Sair</a>
                </div>
            </div>
        </div>
    </header>

    <div class="container">
        <?php if ($mensagem): ?>
            <div class="alert alert-<?= htmlspecialchars($tipo_mensagem) ?>"><?= htmlspecialchars($mensagem) ?></div>
        <?php endif; ?>

        <div class="page-header">
            <h1 class="page-title"><i class="fa-solid fa-users"></i> Gestão de Clientes</h1>
            <?php if ($is_admin): ?>
                <a href="cliente_form.php" class="btn-primary"><i class="fa-solid fa-plus"></i> Novo Cliente</a>
            <?php endif; ?>
        </div>

        <div class="barra">
            <div class="pesq"><i class="fa-solid fa-magnifying-glass"></i><input type="search" id="pesquisa" placeholder="Pesquisar nome, NIF, telefone, email, localidade, nº…" autocomplete="off"></div>
            <div class="chips">
                <button type="button" class="chip ativo" data-tipo="">Todos (<?= count($clientes) ?>)</button>
                <button type="button" class="chip" data-tipo="Obra"><i class="fa-solid fa-helmet-safety"></i> Obra (<?= $n_obra ?>)</button>
                <button type="button" class="chip" data-tipo="Pontual"><i class="fa-solid fa-bolt"></i> Pontual (<?= $n_pontual ?>)</button>
            </div>
        </div>
        <div class="conta" id="conta"></div>

        <div class="card">
            <table>
                <thead>
                    <tr>
                        <th width="8%">Nº</th>
                        <th>Nome / Entidade</th>
                        <th width="11%">Tipo</th>
                        <th>NIF</th>
                        <th>Contacto</th>
                        <th width="12%">Ações</th>
                    </tr>
                </thead>
                <tbody id="lista">
                    <?php foreach ($clientes as $c):
                        $tipo = (string)($c['tipo_cliente'] ?? '');
                        $cls = $tipo === 'Obra' ? 'obra' : ($tipo === 'Pontual' ? 'pontual' : 'outro');
                        $pesq = implode(' ', [$c['id'], $c['nome'], $tipo, $c['nif'] ?? '', $c['telefone'] ?? '', $c['email'] ?? '', $c['cidade'] ?? '', $c['morada'] ?? '']);
                    ?>
                        <tr class="linha-<?= $cls ?>" data-tipo="<?= htmlspecialchars($tipo) ?>" data-pesq="<?= htmlspecialchars($pesq) ?>">
                            <td data-label="Nº" style="color: #7f8c8d; font-weight: 600;"><?= (int)$c['id'] ?></td>
                            <td data-label="Nome" style="font-weight: 700; color: #3498db;"><?= htmlspecialchars($c['nome']) ?></td>
                            <td data-label="Tipo"><span class="tipo tipo-<?= $cls ?>"><?php if ($cls === 'obra'): ?><i class="fa-solid fa-helmet-safety"></i> Obra<?php elseif ($cls === 'pontual'): ?><i class="fa-solid fa-bolt"></i> Pontual<?php else: ?><?= htmlspecialchars($tipo ?: 'Sem tipo') ?><?php endif; ?></span></td>
                            <td data-label="NIF"><?= htmlspecialchars(($c['nif'] ?? '') ?: 'N/D') ?></td>
                            <td data-label="Contacto"><?= htmlspecialchars(($c['telefone'] ?? '') ?: '-') ?></td>
                            <td data-label="Ações">
                                <div class="acoes-coluna">
                                    <a href="cliente_form.php?id=<?= (int)$c['id'] ?>" class="btn-icon btn-edit" title="Editar Ficha"><i class="fa-solid fa-pen-to-square"></i></a>
                                    <?php if ($is_admin): ?>
                                        <button type="button" class="btn-icon btn-del" title="Apagar" data-id="<?= (int)$c['id'] ?>" data-nome="<?= htmlspecialchars($c['nome']) ?>" onclick="abrirModalApagar(this.dataset.id, this.dataset.nome)"><i class="fa-solid fa-trash-can"></i></button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr id="sem-resultados" style="display:none;"><td colspan="6" style="text-align: center; padding: 40px; color:#7f8c8d;">Nenhum cliente encontrado.</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($is_admin): ?>
    <div class="modal" id="modalApagar">
        <div class="modal-content">
            <h3><i class="fa-solid fa-triangle-exclamation"></i> Confirmar Eliminação</h3>
            <p style="color:#2c3e50; font-size:14px; margin-bottom: 20px;">Deseja remover da lista o cliente:<br><strong id="nome_cliente_modal" style="color:#3498db; font-size:16px;"></strong>?<br><small style="color:#7f8c8d;">A ficha não é apagada: fica guardada como inativa.</small></p>
            <form method="POST">
                <input type="hidden" name="id_cliente_apagar" id="id_cliente_apagar">
                <?php /* REGRA DE OURO 7 */ ?><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(gerar_csrf_token()) ?>">
                <input type="password" name="pass_seguranca" required placeholder="Password de Segurança">
                <div class="modal-btns">
                    <button type="button" class="btn-cancel" onclick="fecharModais()">Cancelar</button>
                    <button type="submit" name="btn_confirmar_apagar" class="btn-danger">Apagar Cliente</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script>
        // Pesquisa (sem acentos, várias palavras) + filtro por tipo
        (function () {
            const norm = t => String(t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
            const inp = document.getElementById('pesquisa');
            const linhas = [...document.querySelectorAll('#lista tr[data-pesq]')];
            const conta = document.getElementById('conta'), vazio = document.getElementById('sem-resultados');
            let tipo = '';
            function filtrar() {
                const termos = norm(inp.value).split(/\s+/).filter(Boolean);
                let n = 0;
                linhas.forEach(tr => {
                    const ok = (!tipo || tr.dataset.tipo === tipo) && termos.every(t => norm(tr.dataset.pesq).includes(t));
                    tr.style.display = ok ? '' : 'none'; if (ok) n++;
                });
                vazio.style.display = n ? 'none' : '';
                conta.textContent = n + (n === 1 ? ' cliente' : ' clientes');
            }
            inp.addEventListener('input', filtrar);
            document.querySelectorAll('.chip').forEach(ch => ch.addEventListener('click', () => {
                document.querySelectorAll('.chip').forEach(c => c.classList.remove('ativo'));
                ch.classList.add('ativo'); tipo = ch.dataset.tipo; filtrar();
            }));
            filtrar();
        })();

        // Menu do utilizador: em ecrãs táteis abre com toque
        (function () {
            const menu = document.querySelector('.user-menu');
            const btn = menu ? menu.querySelector('.user-btn') : null;
            if (!btn) return;
            btn.addEventListener('click', function (e) { e.stopPropagation(); menu.classList.toggle('aberto'); });
            document.addEventListener('click', function () { menu.classList.remove('aberto'); });
        })();

        function abrirModalApagar(id, nome) {
            document.getElementById('id_cliente_apagar').value = id;
            document.getElementById('nome_cliente_modal').innerText = nome;
            document.getElementById('modalApagar').style.display = 'flex';
            document.querySelector('#modalApagar input[name="pass_seguranca"]').value = '';
            document.querySelector('#modalApagar input[name="pass_seguranca"]').focus();
        }
        
        function fecharModais() {
            document.querySelectorAll('.modal').forEach(m => m.style.display = 'none');
        }
        
        window.onclick = function(e) { 
            if(e.target.classList.contains('modal')) fecharModais(); 
        }
    </script>
</body>
</html>