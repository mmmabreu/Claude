<?php
// =====================================================================
// LIMPEZA DAS TABELAS «malu_*» (sobra de outra aplicação, sem uso no site MAB)
// NUNCA PERDER DADOS: cada tabela é primeiro copiada (estrutura + todas as linhas, em JSON) para
// «arquivo_tabelas_apagadas»; só depois de confirmar que a cópia tem todas as linhas é que é apagada.
// Para recuperar uma tabela: a estrutura está em criar_sql e as linhas em dados_json (por blocos).
// =====================================================================
session_start();
require_once 'db.php';
require_once __DIR__ . '/functions.php';   // funções comuns (registo, CSRF, NIF, datas)

// REGRA DE OURO 1: Validação de sessão
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

// REGRA DE OURO 2: só admin / administrativo
$perfil_user = $_SESSION['perfil'] ?? '';
$is_admin = in_array($perfil_user, ['admin', 'administrativo']);
if (!$is_admin) {
    header("Location: index.php");
    exit;
}

// REGRA DE OURO 3: primeiro nome no menu
$primeiro_nome = explode(' ', trim($_SESSION['nome'] ?? 'Utilizador'))[0];

function maluTabelas($pdo) {
    $st = $pdo->query("SHOW TABLES LIKE 'malu\\_%'");
    $lista = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if (!preg_match('/^malu_[A-Za-z0-9_]+$/', $t)) continue;   // só nomes simples (vão para SQL)
        $lista[$t] = (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    }
    return $lista;
}

$mensagem = ''; $tipo_mensagem = ''; $relatorio = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // REGRA DE OURO 7: token CSRF
        if (!validar_csrf_token($_POST['csrf_token'] ?? '')) throw new Exception("A sessão expirou. Atualize a página e tente de novo.");
        // Apagamentos pedem a password de segurança
        $pass_config = $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'password_apagar' LIMIT 1")->fetchColumn();
        $pass = (string)($_POST['pass_seguranca'] ?? '');
        if ($pass === '' || !hash_equals((string)$pass_config, $pass)) throw new Exception("Password de segurança incorreta. Nada foi apagado.");

        $pdo->exec("CREATE TABLE IF NOT EXISTS arquivo_tabelas_apagadas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tabela VARCHAR(100) NOT NULL,
            bloco INT NOT NULL DEFAULT 1,
            total_linhas INT NOT NULL DEFAULT 0,
            criar_sql LONGTEXT NULL,
            dados_json LONGTEXT NOT NULL,
            arquivado_por INT NULL,
            arquivado_em DATETIME NOT NULL,
            INDEX (tabela)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $ins = $pdo->prepare("INSERT INTO arquivo_tabelas_apagadas (tabela, bloco, total_linhas, criar_sql, dados_json, arquivado_por, arquivado_em) VALUES (?, ?, ?, ?, ?, ?, NOW())");
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
        foreach (maluTabelas($pdo) as $t => $total) {
            $criar = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1] ?? null;
            // Lê a tabela toda de uma vez e grava por blocos de 500 linhas (não rebenta o limite de tamanho do servidor)
            $todas = $pdo->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
            $blocos = $todas ? array_chunk($todas, 500) : [[]];
            $ids = []; $copiadas = 0;
            foreach ($blocos as $n => $linhas) {
                $json = json_encode($linhas, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                if ($json === false) throw new Exception("Não foi possível copiar a tabela $t. Nada foi apagado nesta tabela.");
                $ins->execute([$t, $n + 1, count($todas), $n === 0 ? $criar : null, $json, (int)$_SESSION['user_id']]);
                $ids[] = (int)$pdo->lastInsertId();
                $copiadas += count($linhas);
            }
            // Confirma a cópia (lê de volta o que ficou gravado) antes de apagar
            $soma = 0;
            $ler = $pdo->prepare("SELECT dados_json FROM arquivo_tabelas_apagadas WHERE id = ?");
            foreach ($ids as $idb) { $ler->execute([$idb]); $soma += count(json_decode((string)$ler->fetchColumn(), true) ?: []); }
            $total = count($todas);
            if ($copiadas !== $total || $soma !== $total) {
                $relatorio[] = [$t, $total, 'NÃO apagada: a cópia não ficou completa'];
                continue;
            }
            $pdo->exec("DROP TABLE `$t`");
            $relatorio[] = [$t, $total, 'copiada para o arquivo e apagada'];
            registrarLog($pdo, "Arquivou e apagou a tabela $t ($total linhas)", "Configurações");
        }
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
        $mensagem = $relatorio ? "Limpeza concluída." : "Não há tabelas malu_ para apagar.";
        $tipo_mensagem = 'sucesso';
    } catch (Exception $e) {
        try { $pdo->exec("SET FOREIGN_KEY_CHECKS = 1"); } catch (Exception $e2) {}
        $mensagem = $e->getMessage();
        $tipo_mensagem = 'erro';
        error_log('malu_limpar.php: ' . $e->getMessage());
    }
}

$tabelas = maluTabelas($pdo);
?>
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Limpar tabelas malu | MAB</title>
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
        .container { max-width: 760px; margin: 30px auto; padding: 0 16px; }
        .card { background: #fff; border-radius: 12px; padding: 24px; box-shadow: 0 4px 15px rgba(0,0,0,0.04); }
        h1 { font-size: 20px; margin: 0 0 8px; color: #b32a2a; }
        p { color: #576574; font-size: 14px; line-height: 1.5; }
        table { width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 14px; }
        th, td { padding: 10px; border-bottom: 1px solid #f1f2f6; text-align: left; }
        th { background: #f8f9fa; font-size: 12px; text-transform: uppercase; color: #576574; }
        td.num { text-align: right; }
        .alert { padding: 14px 16px; border-radius: 8px; margin-bottom: 16px; font-size: 14px; }
        .alert-sucesso { background: #e8f8f5; color: #117a65; }
        .alert-erro { background: #fdedec; color: #b32a2a; }
        input[type=password] { width: 100%; padding: 12px; border: 1px solid #dcdde1; border-radius: 8px; font-size: 14px; margin: 8px 0 14px; }
        .btn-apagar { background: #b32a2a; color: #fff; border: none; padding: 12px 20px; border-radius: 8px; font-weight: 700; cursor: pointer; font-size: 14px; }
        @media (max-width: 600px) {
            .topbar { padding: 12px 16px; }
            table, thead, tbody, tr, th, td { display: block; }
            thead { display: none; }
            tr { border: 1px solid #e1e5ea; border-radius: 10px; margin-bottom: 10px; padding: 6px 0; }
            td { border: none; display: flex; justify-content: space-between; }
            td::before { content: attr(data-label); font-weight: 700; color: #576574; font-size: 11px; text-transform: uppercase; }
        }
    </style>
</head>
<body>
    <header class="topbar">
        <a href="index.php"><img src="mab.png" alt="MAB" class="logo"></a>
        <div class="topbar-right">
            <a href="configuracoes.php" class="btn-back" title="Voltar" aria-label="Voltar"><i class="fa-solid fa-arrow-left"></i></a>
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
            <div class="alert alert-<?= htmlspecialchars($tipo_mensagem) ?>"><?= htmlspecialchars($mensagem) ?></div>
        <?php endif; ?>

        <div class="card">
            <h1><i class="fa-solid fa-broom"></i> Limpar tabelas «malu_»</h1>
            <p>Estas tabelas são de outra aplicação e não são usadas no site MAB. Ao confirmar, cada tabela é primeiro
               <strong>copiada para o arquivo</strong> (tabela <code>arquivo_tabelas_apagadas</code>) e só depois apagada.</p>

            <?php if ($relatorio): ?>
                <table>
                    <thead><tr><th>Tabela</th><th>Linhas</th><th>Resultado</th></tr></thead>
                    <tbody>
                    <?php foreach ($relatorio as [$t, $n, $r]): ?>
                        <tr><td data-label="Tabela"><?= htmlspecialchars($t) ?></td><td data-label="Linhas" class="num"><?= (int)$n ?></td><td data-label="Resultado"><?= htmlspecialchars($r) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <?php if ($tabelas): ?>
                <table>
                    <thead><tr><th>Tabela</th><th>Linhas</th></tr></thead>
                    <tbody>
                    <?php foreach ($tabelas as $t => $n): ?>
                        <tr><td data-label="Tabela"><?= htmlspecialchars($t) ?></td><td data-label="Linhas" class="num"><?= (int)$n ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <form method="POST" onsubmit="return confirm('Copiar para o arquivo e apagar as <?= count($tabelas) ?> tabela(s) malu_?');">
                    <?php /* REGRA DE OURO 7 */ ?><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(gerar_csrf_token()) ?>">
                    <label for="pass" style="font-weight:700; font-size:13px;">Password de segurança</label>
                    <input type="password" id="pass" name="pass_seguranca" required autocomplete="off">
                    <button type="submit" class="btn-apagar"><i class="fa-solid fa-box-archive"></i> Arquivar e apagar</button>
                </form>
            <?php else: ?>
                <p><strong>Não há tabelas malu_ na base de dados.</strong> Já está tudo limpo.</p>
            <?php endif; ?>
        </div>
    </div>
    <script>
        // Menu do utilizador abre com um toque e fecha ao tocar fora
        document.addEventListener('click', e => { if (!e.target.closest('.user-menu')) document.getElementById('menuUser').classList.remove('aberto'); });
    </script>
</body>
</html>
