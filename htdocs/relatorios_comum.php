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
    $valor_hora_global = (float)str_replace(',', '.', $configs['valor_hora'] ?? 0);
    $preco_km_global = (float)str_replace(',', '.', $configs['preco_km'] ?? 0);

    $stmt_ob = $pdo->prepare("SELECT km FROM obras WHERE id = ?");
    $stmt_ob->execute([$id_obra]);
    $km_obra = (float)str_replace(',', '.', $stmt_ob->fetchColumn() ?? 0);

    // 2. Apagar as despesas antigas deste dia (geradas por relatórios)
    $pdo->prepare("DELETE FROM obra_despesas WHERE obra_id = ? AND data_despesa = ? AND origem = 'Relatório'")->execute([$id_obra, $data]);

    // 3. Todos os relatórios deste dia para esta obra
    $stmt_rels = $pdo->prepare("SELECT id, total_horas, custo_refeicao_1, foi_sozinho FROM relatorios_obra WHERE id_obra = ? AND data_relatorio = ?");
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
        $val_mo = $r['total_horas'] * $valor_hora_global;
        $val_ref = (float)$r['custo_refeicao_1'];
        $meus_kms = ($r['foi_sozinho'] == 1) ? $km_obra : $km_atribuido_shared;
        $val_desloc = $meus_kms * $preco_km_global;

        if ($val_mo > 0) $stmt_ins_desp->execute([$id_obra, 'Mão de Obra', $data, 'Horas Trabalhadas', $r['total_horas'], $val_mo, $r['id']]);
        if ($val_ref > 0) $stmt_ins_desp->execute([$id_obra, 'Refeição', $data, 'Refeição Diária', 1, $val_ref, $r['id']]);
        if ($val_desloc > 0) $stmt_ins_desp->execute([$id_obra, 'Deslocação', $data, 'Rateio de Viagem', $meus_kms, $val_desloc, $r['id']]);

        $stmt_upd_rel->execute([$meus_kms, $val_desloc, $val_ref, $valor_hora_global, $r['id']]);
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
