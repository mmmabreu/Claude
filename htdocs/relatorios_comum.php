<?php
// =====================================================================
// RELATÓRIOS DE OBRA — funções comuns (relatorio_form.php e servicos.php)
// =====================================================================

// Recalcula as despesas automáticas (mão de obra, refeição e rateio de km) de TODOS os relatórios
// de uma obra num dia. Apaga as despesas antigas com origem 'Relatório' desse dia e volta a criá-las.
// Usar dentro de uma transação.
function relatoriosRecalcularDespesas($pdo, $id_obra, $data) {
    // 1. Configurações e km da obra
    $configs = $pdo->query("SELECT chave, valor FROM configuracoes WHERE chave IN ('valor_hora', 'preco_km')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $preco_km_global = (float)str_replace(',', '.', $configs['preco_km'] ?? 0);

    $stmt_ob = $pdo->prepare("SELECT km FROM obras WHERE id = ?");
    $stmt_ob->execute([$id_obra]);
    $km_obra = (float)str_replace(',', '.', $stmt_ob->fetchColumn() ?? 0);

    // 2. Apagar as despesas antigas deste dia (geradas por relatórios)
    $pdo->prepare("DELETE FROM obra_despesas WHERE obra_id = ? AND data_despesa = ? AND origem = 'Relatório'")->execute([$id_obra, $data]);

    // 3. Todos os relatórios deste dia para esta obra, com o custo/hora do colaborador
    //    (CUSTO da mão de obra = €/h da ficha do utilizador; o valor/hora das Configurações é o preço de venda ao cliente)
    $stmt_rels = $pdo->prepare("SELECT r.id, r.total_horas, r.custo_refeicao_1, r.foi_sozinho, u.valor_hora AS custo_hora
                                FROM relatorios_obra r LEFT JOIN utilizadores u ON u.id = r.colaborador_1
                                WHERE r.id_obra = ? AND r.data_relatorio = ?");
    $stmt_rels->execute([$id_obra, $data]);
    $rels_do_dia = $stmt_rels->fetchAll(PDO::FETCH_ASSOC);

    // 4. Rateio de km para quem NÃO foi sozinho (3 pessoas por carrinha)
    $count_shared = 0;
    foreach ($rels_do_dia as $r) { if ($r['foi_sozinho'] == 0) $count_shared++; }
    $km_atribuido_shared = 0;
    if ($count_shared > 0) {
        $vans_shared = ceil($count_shared / 3);
        $km_atribuido_shared = ($vans_shared * $km_obra) / $count_shared;
    }

    // 5. Criar as despesas e guardar os valores no próprio relatório (histórico)
    $stmt_ins_desp = $pdo->prepare("INSERT INTO obra_despesas (obra_id, tipo_despesa, data_despesa, descricao, quantidade, valor, origem, id_relatorio) VALUES (?, ?, ?, ?, ?, ?, 'Relatório', ?)");
    $stmt_upd_rel = $pdo->prepare("UPDATE relatorios_obra SET km_percorridos=?, valor_km=?, valor_refeicao=?, valor_hora=? WHERE id=?");
    foreach ($rels_do_dia as $r) {
        $custo_hora = (float)($r['custo_hora'] ?? 0);
        $val_mo = round($r['total_horas'] * $custo_hora, 2);
        $val_ref = (float)$r['custo_refeicao_1'];
        $meus_kms = ($r['foi_sozinho'] == 1) ? $km_obra : $km_atribuido_shared;
        $val_desloc = $meus_kms * $preco_km_global;

        if ($r['total_horas'] > 0) $stmt_ins_desp->execute([$id_obra, 'Mão de Obra', $data, 'Horas Trabalhadas', $r['total_horas'], $val_mo, $r['id']]);
        if ($val_ref > 0) $stmt_ins_desp->execute([$id_obra, 'Refeição', $data, 'Refeição Diária', 1, $val_ref, $r['id']]);
        if ($val_desloc > 0) $stmt_ins_desp->execute([$id_obra, 'Deslocação', $data, 'Rateio de Viagem', $meus_kms, $val_desloc, $r['id']]);

        $stmt_upd_rel->execute([$meus_kms, $val_desloc, $val_ref, $custo_hora, $r['id']]);
    }
}

// Total de horas (decimal) a partir de dois períodos de entrada/saída
function relatoriosTotalHoras($h1_ent, $h1_sai, $h2_ent, $h2_sai) {
    $t = 0;
    if (!empty($h1_ent) && !empty($h1_sai)) { $x = (strtotime($h1_sai) - strtotime($h1_ent)) / 3600; if ($x > 0) $t += $x; }
    if (!empty($h2_ent) && !empty($h2_sai)) { $x = (strtotime($h2_sai) - strtotime($h2_ent)) / 3600; if ($x > 0) $t += $x; }
    return $t;
}

// Dois registos (serviço ou relatório) coincidem no horário se algum período de um se sobrepõe a algum do outro.
// $a e $b: arrays com h1_entrada, h1_saida, h2_entrada, h2_saida (HH:MM ou HH:MM:SS).
function relatoriosHorarioCoincide($a, $b) {
    $per = function ($r) {
        $l = [];
        foreach ([['h1_entrada', 'h1_saida'], ['h2_entrada', 'h2_saida']] as [$e, $s]) {
            if (!empty($r[$e]) && !empty($r[$s]) && strtotime($r[$s]) > strtotime($r[$e])) $l[] = [strtotime($r[$e]), strtotime($r[$s])];
        }
        return $l;
    };
    foreach ($per($a) as [$a1, $a2]) foreach ($per($b) as [$b1, $b2]) if ($a1 < $b2 && $b1 < $a2) return true;
    return false;
}

// Correção (uma só vez): as despesas de mão de obra dos relatórios estavam a ser gravadas com o valor/hora das
// Configurações (preço de venda). Passam a ter o custo/hora da ficha de cada utilizador. Os valores antigos ficam
// guardados em obra_despesas_arquivo (acao 'custo_hora') antes de mudar.
function relatoriosCorrigirCustoHora($pdo) {
    try {
        $st = $pdo->prepare("SELECT valor FROM configuracoes WHERE chave = 'mo_custo_utilizador_ok' LIMIT 1");
        $st->execute();
        if ($st->fetchColumn()) return 0;
        $pdo->exec("CREATE TABLE IF NOT EXISTS obra_despesas_arquivo (
            id INT AUTO_INCREMENT PRIMARY KEY, id_despesa INT NOT NULL, acao VARCHAR(20) NOT NULL,
            dados_json MEDIUMTEXT NOT NULL, arquivado_por INT NULL, arquivado_em DATETIME NOT NULL, KEY idx_despesa (id_despesa)
        ) DEFAULT CHARSET=utf8mb4");
        $pdo->beginTransaction();
        $lst = $pdo->query("SELECT od.*, COALESCE(u.valor_hora, 0) AS custo_hora_novo FROM obra_despesas od
                            JOIN relatorios_obra r ON r.id = od.id_relatorio LEFT JOIN utilizadores u ON u.id = r.colaborador_1
                            WHERE od.origem = 'Relatório' AND od.tipo_despesa = 'Mão de Obra'
                              AND ROUND(od.valor, 2) <> ROUND(od.quantidade * COALESCE(u.valor_hora, 0), 2)")->fetchAll(PDO::FETCH_ASSOC);
        $arq = $pdo->prepare("INSERT INTO obra_despesas_arquivo (id_despesa, acao, dados_json, arquivado_por, arquivado_em) VALUES (?, 'custo_hora', ?, ?, NOW())");
        $upd = $pdo->prepare("UPDATE obra_despesas SET valor = ? WHERE id = ?");
        foreach ($lst as $d) {
            $novo = round((float)$d['quantidade'] * (float)$d['custo_hora_novo'], 2);
            unset($d['custo_hora_novo']);
            $arq->execute([(int)$d['id'], json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $_SESSION['user_id'] ?? null]);
            $upd->execute([$novo, (int)$d['id']]);
        }
        $pdo->exec("UPDATE relatorios_obra r LEFT JOIN utilizadores u ON u.id = r.colaborador_1 SET r.valor_hora = COALESCE(u.valor_hora, 0)");
        $pdo->prepare("INSERT INTO configuracoes (chave, valor) VALUES ('mo_custo_utilizador_ok', ?)")->execute([date('Y-m-d H:i:s')]);
        $pdo->commit();
        if ($lst && function_exists('registrarLog')) registrarLog($pdo, "Mão de obra dos relatórios recalculada com o custo/hora de cada utilizador (" . count($lst) . " despesas; valores antigos arquivados)", "Obras - Financeiro");
        return count($lst);
    } catch (Exception $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('relatoriosCorrigirCustoHora: ' . $ex->getMessage());
        return 0;
    }
}
