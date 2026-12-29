<?php
// =====================================================================
// DIAGNÓSTICO DA IMPORTAÇÃO DO ORÇAMENTO PARA O AUTO (só leitura, só admin)
// Mostra, para um número de obra (AAxxxx), o que o auto vê: obras com esse número, autos já feitos,
// orçamentos com esse número (e complementares) e as linhas de cada um por tipo.
// Não altera nada.
// =====================================================================
session_start();
require_once 'db.php';

// REGRA DE OURO 1
if (!isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }
// REGRA DE OURO 2: só admin / administrativo
$perfil_user = $_SESSION['perfil'] ?? '';
if (!in_array($perfil_user, ['admin', 'administrativo'])) { header("Location: index.php?erro=sem_permissao"); exit; }
// REGRA DE OURO 3
$primeiro_nome = explode(' ', trim($_SESSION['nome'] ?? 'Utilizador'))[0];

// O número chega pelo endereço: só algarismos (REGRA DE OURO 5)
$ref = preg_replace('/\D/', '', (string)($_GET['ref'] ?? ''));
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$obras = $orcs = [];
if ($ref !== '') {
    $st = $pdo->prepare("SELECT o.id, o.nome, o.referencia_obra, o.estado, c.nome AS cliente,
                                (SELECT COUNT(*) FROM autos a WHERE a.id_obra = o.id) AS n_autos
                         FROM obras o LEFT JOIN clientes c ON c.id = o.id_cliente
                         WHERE o.referencia_obra LIKE ? ORDER BY o.id");
    $st->execute([$ref . '%']);
    $obras = $st->fetchAll(PDO::FETCH_ASSOC);

    $tem_excl = (bool)$pdo->query("SHOW COLUMNS FROM orcamento_itens LIKE 'excluida'")->fetch();
    $tem_pai = (bool)$pdo->query("SHOW COLUMNS FROM orcamentos LIKE 'id_orcamento_pai'")->fetch();
    $st = $pdo->prepare("SELECT o.id, o.numero_orcamento, o.estado, o.nome_obra, o.valor_total_liquido, " . ($tem_pai ? "o.id_orcamento_pai" : "NULL AS id_orcamento_pai") . ", c.nome AS cliente
                         FROM orcamentos o LEFT JOIN clientes c ON c.id = o.id_cliente
                         WHERE o.numero_orcamento LIKE ? ORDER BY o.id");
    $st->execute([$ref . '%']);
    $orcs = $st->fetchAll(PDO::FETCH_ASSOC);
    $st_l = $pdo->prepare("SELECT COALESCE(tipo_linha, 'Interno') AS tipo,
                                  COUNT(*) AS n,
                                  SUM(TRIM(COALESCE(designacao, '')) <> '') AS com_designacao,
                                  " . ($tem_excl ? "SUM(excluida = 1)" : "0") . " AS excluidas
                           FROM orcamento_itens WHERE orcamento_id = ? GROUP BY COALESCE(tipo_linha, 'Interno')");
    foreach ($orcs as &$o) {
        $st_l->execute([$o['id']]);
        $o['linhas'] = $st_l->fetchAll(PDO::FETCH_ASSOC);
        // O que o auto importa: as linhas «Comercial» se houver alguma com designação, senão as «Interno»
        $tem_com = false;
        foreach ($o['linhas'] as $l) if ($l['tipo'] === 'Comercial' && (int)$l['com_designacao'] > 0) $tem_com = true;
        $o['importa'] = $tem_com ? 'Comercial' : 'Interno';
    }
    unset($o);
}
?>
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Diagnóstico do auto <?= $e($ref) ?> - Gestão MAB</title>
    <!-- REGRA DE OURO 8 -->
    <link rel="icon" type="image/png" href="/mab.png">
    <link rel="apple-touch-icon" href="/mab.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, 'Segoe UI', sans-serif; background: #f7f9fc; margin: 0; color: #333; font-size: 14px; }
        .topbar { background: #fff; padding: 10px 40px; box-shadow: 0 1px 0 #e8ecf1; display: flex; justify-content: space-between; align-items: center; }
        .topbar .logo { height: 35px; display: block; }
        .btn-voltar { width: 40px; height: 40px; border-radius: 50%; background: #fff; border: 1px solid #e8ecf1; color: #576574; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
        .container { max-width: 1000px; margin: 25px auto; padding: 0 20px; }
        .card { background: #fff; border: 1px solid #e8ecf1; border-radius: 12px; padding: 20px; margin-bottom: 18px; }
        h1 { font-size: 20px; margin: 0 0 15px; color: #2c3e50; }
        h2 { font-size: 15px; margin: 0 0 12px; color: #2c3e50; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th { text-align: left; font-size: 11px; text-transform: uppercase; color: #7f8c8d; padding: 7px; border-bottom: 2px solid #f1f2f6; }
        td { padding: 7px; border-bottom: 1px solid #f1f2f6; vertical-align: top; }
        .aviso { color: #c0392b; font-weight: 700; }
        form input { padding: 9px 12px; border: 1px solid #dcdde1; border-radius: 8px; font-size: 14px; }
        form button { padding: 9px 16px; border: none; border-radius: 8px; background: #2980b9; color: #fff; font-weight: 700; cursor: pointer; }
        @media (max-width: 768px) {
            .topbar { padding: 10px 15px; }
            table thead { display: none; }
            table, tbody, tr, td { display: block; width: 100%; }
            tr { border: 1px solid #e8ecf1; border-radius: 10px; margin-bottom: 10px; padding: 6px 10px; }
            td { border: none; padding: 3px 0; }
            td::before { content: attr(data-label) ": "; font-weight: 700; color: #7f8c8d; font-size: 11px; text-transform: uppercase; }
        }
    </style>
</head>
<body>
    <header class="topbar">
        <a href="index.php" title="Página inicial"><img src="mab.png" alt="MAB" class="logo"></a>
        <div style="display:flex; align-items:center; gap:12px;">
            <a href="autos.php" class="btn-voltar" title="Voltar" aria-label="Voltar"><i class="fa-solid fa-arrow-left"></i></a>
            <strong><?= $e($primeiro_nome) ?></strong>
        </div>
    </header>
    <div class="container">
        <h1><i class="fa-solid fa-stethoscope" style="color:#2980b9;"></i> Diagnóstico da importação para o auto</h1>
        <form method="GET" class="card" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
            <label for="ref"><strong>N.º da obra</strong></label>
            <input type="text" name="ref" id="ref" value="<?= $e($ref) ?>" placeholder="ex.: 260141" inputmode="numeric">
            <button type="submit">Ver</button>
            <span style="color:#7f8c8d; font-size:12px;">Só leitura: não altera nada.</span>
        </form>

        <?php if ($ref !== ''): ?>
        <div class="card">
            <h2>Obras com o n.º <?= $e($ref) ?>…</h2>
            <?php if (!$obras): ?><p class="aviso">Nenhuma obra com este número.</p><?php else: ?>
            <table>
                <thead><tr><th>ID</th><th>N.º da obra</th><th>Nome</th><th>Cliente</th><th>Estado</th><th>Autos já feitos</th></tr></thead>
                <tbody><?php foreach ($obras as $o): ?>
                    <tr><td data-label="ID"><?= (int)$o['id'] ?></td><td data-label="N.º">«<?= $e($o['referencia_obra']) ?>»</td><td data-label="Nome"><?= $e($o['nome']) ?></td>
                        <td data-label="Cliente"><?= $e($o['cliente']) ?></td><td data-label="Estado"><?= $e($o['estado']) ?></td><td data-label="Autos"><?= (int)$o['n_autos'] ?></td></tr>
                <?php endforeach; ?></tbody>
            </table>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>Orçamentos com o n.º <?= $e($ref) ?>…</h2>
            <?php if (!$orcs): ?><p class="aviso">Nenhum orçamento com este número.</p><?php else: ?>
            <table>
                <thead><tr><th>ID</th><th>N.º</th><th>Estado</th><th>Complementar de</th><th>Cliente / obra</th><th>Total</th><th>Linhas (tipo: total · com designação · excluídas)</th><th>O auto importa</th></tr></thead>
                <tbody><?php foreach ($orcs as $o): ?>
                    <tr>
                        <td data-label="ID"><?= (int)$o['id'] ?></td>
                        <td data-label="N.º">«<?= $e($o['numero_orcamento']) ?>»</td>
                        <td data-label="Estado"><?= $e($o['estado']) ?></td>
                        <td data-label="Complementar de"><?= $o['id_orcamento_pai'] ? 'ID ' . (int)$o['id_orcamento_pai'] : '—' ?></td>
                        <td data-label="Cliente / obra"><?= $e($o['cliente']) ?><br><small><?= $e($o['nome_obra']) ?></small></td>
                        <td data-label="Total"><?= number_format((float)$o['valor_total_liquido'], 2, ',', ' ') ?> €</td>
                        <td data-label="Linhas"><?php if (!$o['linhas']): ?><span class="aviso">sem linhas</span><?php endif; ?>
                            <?php foreach ($o['linhas'] as $l): ?><?= $e($l['tipo']) ?>: <?= (int)$l['n'] ?> · <?= (int)$l['com_designacao'] ?> · <?= (int)$l['excluidas'] ?><br><?php endforeach; ?></td>
                        <td data-label="Importa"><?= $e($o['importa']) ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</body>
</html>
