<?php
session_start();
require_once 'db.php';
require_once 'obra_rotulo_comum.php';   // obras nas listas: nº | cliente | obra (com pesquisa)
require_once 'servicos_comum.php';      // serviços: colunas novas e custo dos materiais

// REGRA DE OURO: Funções centralizadas
require_once 'functions.php';

// REGRA DE OURO 1: Validação de sessão
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

$perfil_user = $_SESSION['perfil'] ?? '';
$is_admin = in_array($perfil_user, ['admin', 'administrativo']);

// Acesso Restrito à Gestão Global
if (!$is_admin) {
    header("Location: index.php?erro=sem_permissao");
    exit;
}

$nome_completo = $_SESSION['nome'] ?? 'Utilizador';
$primeiro_nome = explode(' ', trim($nome_completo))[0];

// Funções auxiliares de formatação
function formatNumberToPT($num, $dec = 2) {
    if ($num === null || $num === '') return '';
    return number_format((float)$num, $dec, ',', ' ');
}
function formatHoras($horas_dec) {
    $horas_dec = (float)$horas_dec;
    $h = floor($horas_dec);
    $m = round(($horas_dec - $h) * 60);
    if ($m == 60) { $h++; $m = 0; }
    return $h . 'h ' . str_pad($m, 2, '0', STR_PAD_LEFT) . 'm';
}

$obra_selecionada = filter_input(INPUT_GET, 'id_obra', FILTER_VALIDATE_INT);

// --- GESTÃO DE DESPESAS MANUAIS (Material, Outras, etc.) DIRETAMENTE A PARTIR DA GESTÃO ---
// Registar, editar, duplicar e apagar. Para sincronizar despesas com os relatórios de obra,
// continua a usar-se o botão próprio no obra_despesas.php.
$mensagem_despesa = ''; $tipo_mensagem_despesa = '';

// NUNCA PERDER DADOS: antes de editar ou apagar uma despesa manual, guarda uma cópia em obra_despesas_arquivo
function arquivarDespesa($pdo, $id_despesa, $acao) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS obra_despesas_arquivo (
        id INT AUTO_INCREMENT PRIMARY KEY, id_despesa INT NOT NULL, acao VARCHAR(20) NOT NULL,
        dados_json MEDIUMTEXT NOT NULL, arquivado_por INT NULL, arquivado_em DATETIME NOT NULL, KEY idx_despesa (id_despesa)
    ) DEFAULT CHARSET=utf8mb4");
    $st = $pdo->prepare("SELECT * FROM obra_despesas WHERE id = ?");
    $st->execute([$id_despesa]);
    if ($d = $st->fetch(PDO::FETCH_ASSOC)) {
        $pdo->prepare("INSERT INTO obra_despesas_arquivo (id_despesa, acao, dados_json, arquivado_por, arquivado_em) VALUES (?, ?, ?, ?, NOW())")
            ->execute([$id_despesa, $acao, safe_json_encode($d), $_SESSION['user_id']]);
    }
}

// REGRA DE OURO 7: token CSRF em todos os formulários
$csrf_falhou = ($_SERVER['REQUEST_METHOD'] === 'POST' && !validar_csrf_token($_POST['csrf_token'] ?? ''));
if ($csrf_falhou) { $mensagem_despesa = "A sessão expirou ou o pedido não é válido. Atualize a página e tente de novo."; $tipo_mensagem_despesa = "erro"; }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $obra_selecionada && !$csrf_falhou) {

    // Registar nova despesa manual
    if (isset($_POST['add_despesa'])) {
        $tipo = $_POST['tipo_despesa'] ?? '';
        $data = $_POST['data_despesa'] ?? '';
        $valor = (float)str_replace(',', '.', $_POST['valor'] ?? '0');
        $descricao = trim($_POST['descricao'] ?? '');
        $quantidade = !empty($_POST['quantidade']) ? (float)str_replace(',', '.', $_POST['quantidade']) : 0;
        $id_utilizador_despesa = ($tipo === 'Material') ? null : $_SESSION['user_id'];

        try {
            $sql = "INSERT INTO obra_despesas (obra_id, tipo_despesa, data_despesa, descricao, quantidade, valor, origem, id_utilizador) VALUES (?, ?, ?, ?, ?, ?, 'Manual', ?)";
            $pdo->prepare($sql)->execute([$obra_selecionada, $tipo, $data, $descricao, $quantidade, $valor, $id_utilizador_despesa]);
            registrarLog($pdo, "Adicionou despesa manual ($tipo: $valor €) à Obra #$obra_selecionada", "Obras - Financeiro");
            header("Location: gestao.php?id_obra=" . $obra_selecionada . "&despesa=1");
            exit;
        } catch (Throwable $e) {
            error_log('gestao.php: ' . $e->getMessage()); $mensagem_despesa = "Não foi possível concluir a operação. Nada foi alterado.";
            $tipo_mensagem_despesa = "erro";
        }
    }

    // Editar despesa manual existente
    if (isset($_POST['edit_despesa'])) {
        $id_edit = (int)($_POST['id_despesa_edit'] ?? 0);
        $tipo = $_POST['tipo_despesa'] ?? '';
        $data = $_POST['data_despesa'] ?? '';
        $valor = (float)str_replace(',', '.', $_POST['valor'] ?? '0');
        $descricao = trim($_POST['descricao'] ?? '');
        $quantidade = !empty($_POST['quantidade']) ? (float)str_replace(',', '.', $_POST['quantidade']) : 0;

        try {
            arquivarDespesa($pdo, $id_edit, 'editado');
            $pdo->prepare("UPDATE obra_despesas SET tipo_despesa = ?, data_despesa = ?, descricao = ?, quantidade = ?, valor = ? WHERE id = ? AND obra_id = ? AND origem = 'Manual'")
                ->execute([$tipo, $data, $descricao, $quantidade, $valor, $id_edit, $obra_selecionada]);
            registrarLog($pdo, "Editou despesa manual (ID: $id_edit) na Obra #$obra_selecionada", "Obras - Financeiro");
            header("Location: gestao.php?id_obra=" . $obra_selecionada . "&despesa=2");
            exit;
        } catch (Throwable $e) {
            error_log('gestao.php: ' . $e->getMessage()); $mensagem_despesa = "Não foi possível concluir a operação. Nada foi alterado.";
            $tipo_mensagem_despesa = "erro";
        }
    }

    // Duplicar despesa manual existente (cria uma cópia com a data de hoje)
    if (isset($_POST['duplicar_despesa_id'])) {
        $id_dup = (int)$_POST['duplicar_despesa_id'];
        try {
            $stmt_dup = $pdo->prepare("SELECT * FROM obra_despesas WHERE id = ? AND obra_id = ? AND origem = 'Manual'");
            $stmt_dup->execute([$id_dup, $obra_selecionada]);
            $original = $stmt_dup->fetch(PDO::FETCH_ASSOC);
            if ($original) {
                $sql = "INSERT INTO obra_despesas (obra_id, tipo_despesa, data_despesa, descricao, quantidade, valor, origem, id_utilizador) VALUES (?, ?, ?, ?, ?, ?, 'Manual', ?)";
                $pdo->prepare($sql)->execute([
                    $obra_selecionada, $original['tipo_despesa'], date('Y-m-d'), $original['descricao'],
                    $original['quantidade'], $original['valor'], $original['id_utilizador']
                ]);
                registrarLog($pdo, "Duplicou despesa manual (ID original: $id_dup) na Obra #$obra_selecionada", "Obras - Financeiro");
            }
            header("Location: gestao.php?id_obra=" . $obra_selecionada . "&despesa=3");
            exit;
        } catch (Throwable $e) {
            error_log('gestao.php: ' . $e->getMessage()); $mensagem_despesa = "Não foi possível concluir a operação. Nada foi alterado.";
            $tipo_mensagem_despesa = "erro";
        }
    }

    // Apagar despesa manual (com a password de segurança; fica uma cópia no arquivo)
    if (isset($_POST['apagar_despesa_id'])) {
        $id_apagar = (int)$_POST['apagar_despesa_id'];
        $st_pw = $pdo->prepare("SELECT valor FROM configuracoes WHERE chave = 'password_apagar' LIMIT 1");
        $st_pw->execute();
        $pw_sistema = (string)$st_pw->fetchColumn();
        if ($pw_sistema === '' || !hash_equals($pw_sistema, (string)($_POST['pass_seguranca'] ?? ''))) {
            $mensagem_despesa = "Password de segurança incorreta. A despesa não foi apagada."; $tipo_mensagem_despesa = "erro";
        } else
        try {
            $st_ok = $pdo->prepare("SELECT id FROM obra_despesas WHERE id = ? AND obra_id = ? AND origem = 'Manual'");
            $st_ok->execute([$id_apagar, $obra_selecionada]);
            if ($st_ok->fetchColumn()) arquivarDespesa($pdo, $id_apagar, 'apagado');
            $pdo->prepare("DELETE FROM obra_despesas WHERE id = ? AND obra_id = ? AND origem = 'Manual'")
                ->execute([$id_apagar, $obra_selecionada]);
            registrarLog($pdo, "Apagou despesa manual (ID: " . $_POST['apagar_despesa_id'] . ") na Obra #$obra_selecionada", "Obras - Financeiro");
            header("Location: gestao.php?id_obra=" . $obra_selecionada . "&despesa=4");
            exit;
        } catch (Throwable $e) {
            error_log('gestao.php: ' . $e->getMessage()); $mensagem_despesa = "Não foi possível concluir a operação. Nada foi alterado.";
            $tipo_mensagem_despesa = "erro";
        }
    }
}

$msg_despesa_get = $_GET['despesa'] ?? '';
if ($msg_despesa_get !== '') {
    $mapa_msgs_despesa = [
        '1' => 'Despesa registada com sucesso!',
        '2' => 'Despesa atualizada com sucesso!',
        '3' => 'Despesa duplicada com sucesso!',
        '4' => 'Despesa removida!',
    ];
    if (isset($mapa_msgs_despesa[$msg_despesa_get])) {
        $mensagem_despesa = $mapa_msgs_despesa[$msg_despesa_get];
        $tipo_mensagem_despesa = 'sucesso';
    }
}

// --- BUSCAR TODAS AS OBRAS PARA O DROPDOWN (ordenadas por Cliente -> Obra) ---
try {
    $stmt_obras = $pdo->query("SELECT o.id, o.referencia_obra, o.nome, o.estado, c.nome AS nome_cliente
                                FROM obras o
                                LEFT JOIN clientes c ON o.id_cliente = c.id
                                ORDER BY c.nome ASC, o.nome ASC");
    $obras_lista = $stmt_obras->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log('gestao.php (obras): ' . $e->getMessage());
    die("Não foi possível carregar as obras. Avise o administrador.");
}

// --- HISTORIAL DE OBRAS ENCERRADAS (só na página inicial, sem obra escolhida) ---
// Totais calculados pelas mesmas regras da análise de cada obra (pontos 1 a 8 abaixo), mas de uma só vez para todas.
$historico = [];
if (!$obra_selecionada) {
    try {
        foreach ($obras_lista as $o_h) {
            if (preg_match('/conclu|terminad|fechad|encerrad|cancel|anulad|arquiv/i', (string)$o_h['estado'])) {
                $historico[(int)$o_h['id']] = $o_h + ['adjudicado' => null, 'autos' => null, 'despesas' => 0.0, 'ultimo' => null];
            }
        }
        if ($historico) {
            $ids_h = array_keys($historico);
            $in_h = implode(',', array_fill(0, count($ids_h), '?'));
            // 1. Orçamento adjudicado (obra.referencia_obra = orçamento.numero_orcamento; o mais recente)
            $st = $pdo->prepare("SELECT o.id, (SELECT orc.valor_total_liquido FROM orcamentos orc WHERE orc.numero_orcamento = o.referencia_obra ORDER BY orc.id DESC LIMIT 1) AS v
                                 FROM obras o WHERE o.id IN ($in_h) AND o.referencia_obra IS NOT NULL AND o.referencia_obra <> ''");
            $st->execute($ids_h);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if ($r['v'] !== null) $historico[(int)$r['id']]['adjudicado'] = (float)$r['v'];
            // 1b. Valor acumulado do último auto de medição
            $st = $pdo->prepare("SELECT a.id_obra, SUM((ai.qtd_anterior + ai.qtd_mes) * ai.preco_unitario) AS v
                                 FROM autos a JOIN auto_itens ai ON ai.id_auto = a.id
                                 WHERE a.id_obra IN ($in_h) AND a.id = (SELECT a2.id FROM autos a2 WHERE a2.id_obra = a.id_obra ORDER BY a2.numero_auto DESC, a2.versao_auto DESC LIMIT 1)
                                 GROUP BY a.id_obra");
            $st->execute($ids_h);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if ($r['v'] !== null) $historico[(int)$r['id_obra']]['autos'] = (float)$r['v'];
            // 2-4. Refeições + horas normais (horas × €/h do funcionário) + deslocações, dos relatórios
            $st = $pdo->prepare("SELECT od.obra_id,
                                        SUM(CASE WHEN od.tipo_despesa = 'Refeição' THEN od.valor
                                                 WHEN od.tipo_despesa = 'Deslocação' THEN od.valor
                                                 WHEN od.tipo_despesa = 'Mão de Obra' AND r.trabalho_extra = 0 THEN od.quantidade * COALESCE(u.valor_hora, 0)
                                                 ELSE 0 END) AS v,
                                        MAX(od.data_despesa) AS ultimo
                                 FROM obra_despesas od
                                 INNER JOIN relatorios_obra r ON od.id_relatorio = r.id
                                 INNER JOIN utilizadores u ON r.colaborador_1 = u.id
                                 WHERE od.obra_id IN ($in_h) AND od.origem = 'Relatório'
                                 GROUP BY od.obra_id");
            $st->execute($ids_h);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $historico[(int)$r['obra_id']]['despesas'] += (float)$r['v']; $historico[(int)$r['obra_id']]['ultimo'] = $r['ultimo']; }
            // 6. Despesas manuais e compras
            $st = $pdo->prepare("SELECT obra_id, SUM(valor) AS v, MAX(data_despesa) AS ultimo FROM obra_despesas WHERE obra_id IN ($in_h) AND origem IN ('Manual', 'Compra') GROUP BY obra_id");
            $st->execute($ids_h);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $h = &$historico[(int)$r['obra_id']];
                $h['despesas'] += (float)$r['v'];
                if ($r['ultimo'] && (!$h['ultimo'] || $r['ultimo'] > $h['ultimo'])) $h['ultimo'] = $r['ultimo'];
                unset($h);
            }
            // 7. Visitas / reuniões: km da obra × €/km + 1 hora × €/h de quem visitou
            $st_pk = $pdo->prepare("SELECT valor FROM configuracoes WHERE chave = 'preco_km' LIMIT 1"); $st_pk->execute();
            $preco_km_h = (float)$st_pk->fetchColumn();
            $st = $pdo->prepare("SELECT v.id_obra, COUNT(*) AS n, SUM(COALESCE(u.valor_hora, 0)) AS mo, MAX(o.km) AS km, MAX(v.data_visita) AS ultimo
                                 FROM visitas v JOIN obras o ON o.id = v.id_obra LEFT JOIN utilizadores u ON v.colaborador_1 = u.id
                                 WHERE v.id_obra IN ($in_h) GROUP BY v.id_obra");
            $st->execute($ids_h);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $h = &$historico[(int)$r['id_obra']];
                $h['despesas'] += (int)$r['n'] * (float)$r['km'] * $preco_km_h + (float)$r['mo'];
                if ($r['ultimo'] && (!$h['ultimo'] || $r['ultimo'] > $h['ultimo'])) $h['ultimo'] = $r['ultimo'];
                unset($h);
            }
            // Mais recentes primeiro (último registo); sem registos no fim
            uasort($historico, fn($a, $b) => strcmp((string)$b['ultimo'], (string)$a['ultimo']) ?: ((int)$b['id'] <=> (int)$a['id']));
        }
    } catch (Exception $e) {
        error_log('gestao.php (historial): ' . $e->getMessage());
        $historico = [];
        $erro_historico = true;
    }
}

// --- SERVIÇOS (só na página inicial): resumo do período e serviços por faturar ---
// Custo de cada serviço = horas (h1 + h2) × €/h de cada técnico (utilizadores.valor_hora) + refeições + materiais (qtd × €/un. sem IVA).
// Resultado = valor faturado (sem IVA) − custo, só nos serviços faturados que têm o valor preenchido.
$srv_periodos = ['mes' => 'Este mês', 'mes_ant' => 'Mês anterior', 'ano' => 'Este ano', 'todos' => 'Tudo'];
$srv_periodo = $_GET['srv_periodo'] ?? 'mes';
if (!isset($srv_periodos[$srv_periodo])) $srv_periodo = 'mes';
$srv_resumo = ['n' => 0, 'realizado' => 0, 'faturado' => 0, 'garantia' => 0, 'remoto' => 0, 'horas' => 0.0, 'custo' => 0.0, 'materiais' => 0.0, 'valor_faturado' => 0.0, 'custo_faturados' => 0.0, 'fat_sem_valor' => 0];
$srv_por_faturar = [];
$srv_por_cliente = [];
$erro_servicos = false;
function gestaoHorasServico($s) {
    $min = 0;
    foreach ([['h1_entrada', 'h1_saida'], ['h2_entrada', 'h2_saida']] as [$e, $sa]) {
        if (!empty($s[$e]) && !empty($s[$sa])) { $d = strtotime($s[$sa]) - strtotime($s[$e]); if ($d > 0) $min += $d / 60; }
    }
    return $min / 60;
}
if (!$obra_selecionada) {
    servicosMigrar($pdo);   // cria as colunas novas dos serviços (valor_faturado, …) se ainda não existirem
    try {
        $sql_srv = "SELECT s.id, s.data_servico, s.h1_entrada, s.h1_saida, s.h2_entrada, s.h2_saida, s.em_garantia, s.faturado, s.assistencia_remota,
                           s.custo_refeicao_1, s.custo_refeicao_2, s.colaborador_2, s.trabalho_realizado, s.id_cliente, s.materiais, s.valor_faturado,
                           c.nome AS cliente_nome, u1.valor_hora AS vh1, u2.valor_hora AS vh2, u1.nome AS colab1_nome, u2.nome AS colab2_nome
                    FROM servicos s
                    LEFT JOIN clientes c ON c.id = s.id_cliente
                    LEFT JOIN utilizadores u1 ON u1.id = s.colaborador_1
                    LEFT JOIN utilizadores u2 ON u2.id = s.colaborador_2";
        $custoSrv = function ($s, $h) { return $h * ((float)$s['vh1'] + (!empty($s['colaborador_2']) ? (float)$s['vh2'] : 0)) + (float)$s['custo_refeicao_1'] + (float)$s['custo_refeicao_2'] + servicosCustoMateriais($s); };
        // Resumo do período escolhido
        $w = ''; $p = [];
        if ($srv_periodo === 'mes') { $w = " WHERE s.data_servico BETWEEN ? AND ?"; $p = [date('Y-m-01'), date('Y-m-t')]; }
        elseif ($srv_periodo === 'mes_ant') { $t = strtotime('first day of last month'); $w = " WHERE s.data_servico BETWEEN ? AND ?"; $p = [date('Y-m-01', $t), date('Y-m-t', $t)]; }
        elseif ($srv_periodo === 'ano') { $w = " WHERE s.data_servico BETWEEN ? AND ?"; $p = [date('Y-01-01'), date('Y-12-31')]; }
        $st = $pdo->prepare($sql_srv . $w); $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s_r) {
            $h = gestaoHorasServico($s_r); $cu = $custoSrv($s_r, $h);
            $est = !empty($s_r['em_garantia']) ? 'garantia' : (!empty($s_r['faturado']) ? 'faturado' : 'realizado');
            $srv_resumo['n']++; $srv_resumo[$est]++; $srv_resumo['horas'] += $h; $srv_resumo['custo'] += $cu;
            $srv_resumo['materiais'] += servicosCustoMateriais($s_r);
            $tem_valor = ($est === 'faturado' && $s_r['valor_faturado'] !== null);
            if ($tem_valor) { $srv_resumo['valor_faturado'] += (float)$s_r['valor_faturado']; $srv_resumo['custo_faturados'] += $cu; }
            elseif ($est === 'faturado') $srv_resumo['fat_sem_valor']++;
            if (!empty($s_r['assistencia_remota'])) $srv_resumo['remoto']++;
            $nc = trim((string)$s_r['cliente_nome']) ?: 'Sem cliente';
            if (!isset($srv_por_cliente[$nc])) $srv_por_cliente[$nc] = ['n' => 0, 'horas' => 0.0, 'custo' => 0.0, 'por_faturar' => 0, 'faturado' => 0.0, 'resultado' => null];
            if ($tem_valor) { $srv_por_cliente[$nc]['faturado'] += (float)$s_r['valor_faturado']; $srv_por_cliente[$nc]['resultado'] = ($srv_por_cliente[$nc]['resultado'] ?? 0) + (float)$s_r['valor_faturado'] - $cu; }
            $srv_por_cliente[$nc]['n']++; $srv_por_cliente[$nc]['horas'] += $h; $srv_por_cliente[$nc]['custo'] += $cu;
            if ($est === 'realizado') $srv_por_cliente[$nc]['por_faturar']++;
        }
        uasort($srv_por_cliente, fn($a, $b) => $b['n'] <=> $a['n'] ?: $b['custo'] <=> $a['custo']);
        // Serviços por faturar (de qualquer data), do mais antigo para o mais recente
        $st = $pdo->query($sql_srv . " WHERE COALESCE(s.em_garantia, 0) = 0 AND COALESCE(s.faturado, 0) = 0 ORDER BY s.data_servico ASC, s.id ASC");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s_r) { $h = gestaoHorasServico($s_r); $s_r['_horas'] = $h; $s_r['_custo'] = $custoSrv($s_r, $h); $srv_por_faturar[] = $s_r; }
    } catch (Exception $e) {
        error_log('gestao.php (serviços): ' . $e->getMessage());
        $erro_servicos = true;
    }
}

// Valores por defeito
$mensagem_erro = null;

$tem_orcamento = false;
$valor_adjudicado = 0;
$horas_orcamentadas = 0; // Horas de mão de obra previstas no orçamento

$tem_auto = false;
$valor_total_autos = 0;

$refeicoes_por_funcionario = [];
$total_refeicoes = 0;

$horas_normais_por_funcionario = [];
$total_horas_normais = 0;
$valor_horas_normais = 0;

$deslocacoes_por_funcionario = [];
$total_deslocacoes_valor = 0;

$mapa_dias = [];

$despesas_manuais = [];
$total_despesas_manuais = 0;

$visitas_obra = [];
$total_visitas = 0;

// --- BUSCAR OS DADOS FINANCEIROS DA OBRA SELECIONADA ---
if ($obra_selecionada) {
    try {
        // 1. ORÇAMENTO ADJUDICADO
        // A ligação entre obra e orçamento é feita pelo número de referência único
        // que percorre o sistema (visita -> orçamento -> obra): obras.referencia_obra = orcamentos.numero_orcamento
        $stmt_obra_ref = $pdo->prepare("SELECT referencia_obra FROM obras WHERE id = ?");
        $stmt_obra_ref->execute([$obra_selecionada]);
        $referencia_obra_atual = $stmt_obra_ref->fetchColumn();

        if (!empty($referencia_obra_atual)) {
            $stmt_orc = $pdo->prepare("SELECT id, valor_total_liquido FROM orcamentos WHERE numero_orcamento = ? ORDER BY id DESC LIMIT 1");
            $stmt_orc->execute([$referencia_obra_atual]);
            $orc_row = $stmt_orc->fetch(PDO::FETCH_ASSOC);
            if ($orc_row && $orc_row['valor_total_liquido'] !== null) {
                $tem_orcamento = true;
                $valor_adjudicado = (float)$orc_row['valor_total_liquido'];

                // 1a. HORAS DE TRABALHO ORÇAMENTADAS
                // Soma do tempo de mão de obra de todas as linhas do orçamento:
                // tempo_mao_obra é por unidade e em MINUTOS (como na tabela de preços), por isso multiplica-se
                // pela quantidade da linha e divide-se por 60
                try {
                    // Linhas excluídas do orçamento (não são da especialidade) não contam
                    $stmt_horas_orc = $pdo->prepare("SELECT * FROM orcamento_itens WHERE orcamento_id = ?");
                    $stmt_horas_orc->execute([$orc_row['id']]);
                    $min_orc = 0;
                    foreach ($stmt_horas_orc->fetchAll(PDO::FETCH_ASSOC) as $l_h) {
                        if (!empty($l_h['excluida'])) continue;
                        $min_orc += (float)($l_h['quantidade'] ?? 0) * (float)($l_h['tempo_mao_obra'] ?? 0);
                    }
                    $horas_orcamentadas = $min_orc / 60;   // minutos → horas
                } catch (Exception $e) {
                    $horas_orcamentadas = 0;
                }
            }
        }

        // 1b. VALOR TOTAL ACUMULADO DO ÚLTIMO AUTO DE MEDIÇÃO
        // Para efeitos de "Resultado da Obra", usa-se o valor acumulado (adjudicados + suplementares)
        // do auto mais recente (maior numero_auto e, dentro deste, maior versao_auto), e não o orçamento adjudicado.
        $stmt_ultimo_auto = $pdo->prepare("SELECT id FROM autos WHERE id_obra = ? ORDER BY numero_auto DESC, versao_auto DESC LIMIT 1");
        $stmt_ultimo_auto->execute([$obra_selecionada]);
        $id_ultimo_auto = $stmt_ultimo_auto->fetchColumn();

        if ($id_ultimo_auto !== false && $id_ultimo_auto !== null) {
            $stmt_valor_auto = $pdo->prepare("SELECT SUM((qtd_anterior + qtd_mes) * preco_unitario) AS total_acumulado
                                               FROM auto_itens WHERE id_auto = ?");
            $stmt_valor_auto->execute([$id_ultimo_auto]);
            $valor_acum = $stmt_valor_auto->fetchColumn();
            if ($valor_acum !== false && $valor_acum !== null) {
                $tem_auto = true;
                $valor_total_autos = (float)$valor_acum;
            }
        }

        // 2. REFEIÇÕES por funcionário, com o detalhe dia a dia
        // (valores já gravados em obra_despesas pelo relatorio_form.php, tipo_despesa = 'Refeição')
        $stmt_ref = $pdo->prepare("SELECT u.id AS id_funcionario, u.nome, od.data_despesa, od.valor
                                    FROM obra_despesas od
                                    INNER JOIN relatorios_obra r ON od.id_relatorio = r.id
                                    INNER JOIN utilizadores u ON r.colaborador_1 = u.id
                                    WHERE od.obra_id = ? AND od.tipo_despesa = 'Refeição' AND od.origem = 'Relatório'
                                    ORDER BY u.nome ASC, od.data_despesa ASC");
        $stmt_ref->execute([$obra_selecionada]);
        foreach ($stmt_ref->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            $id_f = $linha['id_funcionario'];
            if (!isset($refeicoes_por_funcionario[$id_f])) {
                $refeicoes_por_funcionario[$id_f] = ['nome' => $linha['nome'], 'n_refeicoes' => 0, 'total_valor' => 0, 'dias' => []];
            }
            $valor_dia = (float)$linha['valor'];
            $refeicoes_por_funcionario[$id_f]['n_refeicoes']++;
            $refeicoes_por_funcionario[$id_f]['total_valor'] += $valor_dia;
            $refeicoes_por_funcionario[$id_f]['dias'][] = ['data' => $linha['data_despesa'], 'valor' => $valor_dia];
            $total_refeicoes += $valor_dia;
        }

        // 3. HORAS NORMAIS DE TRABALHO por funcionário, com o detalhe dia a dia (exclui trabalho_extra)
        // O valor €/h de cada funcionário vem da tabela utilizadores, coluna valor_hora,
        // e é essa taxa (não o valor gravado em obra_despesas) que calcula o valor da mão de obra: horas × valor_hora
        $stmt_hn = $pdo->prepare("SELECT u.id AS id_funcionario, u.nome, u.valor_hora AS valor_hora_funcionario,
                                          od.data_despesa, od.quantidade AS horas
                                   FROM obra_despesas od
                                   INNER JOIN relatorios_obra r ON od.id_relatorio = r.id
                                   INNER JOIN utilizadores u ON r.colaborador_1 = u.id
                                   WHERE od.obra_id = ? AND od.tipo_despesa = 'Mão de Obra' AND od.origem = 'Relatório'
                                         AND r.trabalho_extra = 0
                                   ORDER BY u.nome ASC, od.data_despesa ASC");
        $stmt_hn->execute([$obra_selecionada]);
        foreach ($stmt_hn->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            $id_f = $linha['id_funcionario'];
            if (!isset($horas_normais_por_funcionario[$id_f])) {
                $horas_normais_por_funcionario[$id_f] = [
                    'nome' => $linha['nome'],
                    'valor_hora' => ($linha['valor_hora_funcionario'] !== null) ? (float)$linha['valor_hora_funcionario'] : null,
                    'total_horas' => 0,
                    'total_valor' => 0,
                    'dias' => [],
                ];
            }
            $horas_dia = (float)$linha['horas'];
            $valor_hora_func = $horas_normais_por_funcionario[$id_f]['valor_hora'] ?? 0;
            $valor_dia = $horas_dia * $valor_hora_func;
            $horas_normais_por_funcionario[$id_f]['total_horas'] += $horas_dia;
            $horas_normais_por_funcionario[$id_f]['total_valor'] += $valor_dia;
            $horas_normais_por_funcionario[$id_f]['dias'][] = [
                'data' => $linha['data_despesa'],
                'horas' => $horas_dia,
                'valor' => $valor_dia,
            ];
            $total_horas_normais += $horas_dia;
            $valor_horas_normais += $valor_dia;
        }

        // 4. DESLOCAÇÕES por funcionário, com o detalhe dia a dia
        // (o rateio de km entre colaboradores já vem calculado pelo relatorio_form.php)
        $stmt_desl = $pdo->prepare("SELECT u.id AS id_funcionario, u.nome, od.data_despesa, od.quantidade AS km,
                                            od.valor, r.foi_sozinho
                                     FROM obra_despesas od
                                     INNER JOIN relatorios_obra r ON od.id_relatorio = r.id
                                     INNER JOIN utilizadores u ON r.colaborador_1 = u.id
                                     WHERE od.obra_id = ? AND od.tipo_despesa = 'Deslocação' AND od.origem = 'Relatório'
                                     ORDER BY u.nome ASC, od.data_despesa ASC");
        $stmt_desl->execute([$obra_selecionada]);
        foreach ($stmt_desl->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            $id_f = $linha['id_funcionario'];
            if (!isset($deslocacoes_por_funcionario[$id_f])) {
                $deslocacoes_por_funcionario[$id_f] = ['nome' => $linha['nome'], 'n_deslocacoes' => 0, 'total_km' => 0, 'total_valor' => 0, 'dias' => []];
            }
            $km_dia = (float)$linha['km'];
            $valor_dia = (float)$linha['valor'];
            $deslocacoes_por_funcionario[$id_f]['n_deslocacoes']++;
            $deslocacoes_por_funcionario[$id_f]['total_km'] += $km_dia;
            $deslocacoes_por_funcionario[$id_f]['total_valor'] += $valor_dia;
            $deslocacoes_por_funcionario[$id_f]['dias'][] = [
                'data' => $linha['data_despesa'],
                'km' => $km_dia,
                'valor' => $valor_dia,
                // não existe uma coluna direta com o €/km: é reconstruído a partir do valor gravado e dos km desse dia
                'valor_km' => ($km_dia > 0) ? ($valor_dia / $km_dia) : null,
                'sozinho' => ((int)$linha['foi_sozinho'] === 1),
            ];
            $total_deslocacoes_valor += $valor_dia;
        }
        // Taxa €/km efetiva de cada funcionário (média ponderada: valor total / km totais)
        foreach ($deslocacoes_por_funcionario as &$dl_ref) {
            $dl_ref['valor_km_medio'] = ($dl_ref['total_km'] > 0) ? ($dl_ref['total_valor'] / $dl_ref['total_km']) : null;
        }
        unset($dl_ref);

        // 5. MAPA RESUMO DA OBRA (calendário): agregados por dia e, dentro de cada dia, por funcionário
        $stmt_mapa = $pdo->prepare("SELECT od.data_despesa, od.tipo_despesa, od.quantidade, od.valor,
                                            r.trabalho_extra, r.foi_sozinho, r.colaborador_1 AS id_funcionario, u.nome
                                     FROM obra_despesas od
                                     INNER JOIN relatorios_obra r ON od.id_relatorio = r.id
                                     INNER JOIN utilizadores u ON r.colaborador_1 = u.id
                                     WHERE od.obra_id = ? AND od.origem = 'Relatório'
                                     ORDER BY od.data_despesa ASC");
        $stmt_mapa->execute([$obra_selecionada]);
        foreach ($stmt_mapa->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            $data = $linha['data_despesa'];
            $id_f = $linha['id_funcionario'];
            $valor = (float)$linha['valor'];
            $qtd = (float)$linha['quantidade'];

            if (!isset($mapa_dias[$data])) {
                // viaturas_solo: cada colaborador que foi sozinho é uma viatura à parte.
                // tem_viatura_acompanhada: 1,2 ou 3 colaboradores "acompanhados" no mesmo dia = 1 só viatura partilhada.
                $mapa_dias[$data] = ['horas_normais' => 0, 'valor_mao_obra' => 0, 'valor_refeicoes' => 0, 'valor_deslocacoes' => 0, 'viaturas_solo' => 0, 'tem_viatura_acompanhada' => false, 'colaboradores' => []];
            }
            if (!isset($mapa_dias[$data]['colaboradores'][$id_f])) {
                $mapa_dias[$data]['colaboradores'][$id_f] = ['nome' => $linha['nome'], 'horas' => 0, 'valor_mao_obra' => 0, 'valor_refeicao' => 0, 'valor_deslocacao' => 0];
            }

            switch ($linha['tipo_despesa']) {
                case 'Mão de Obra':
                    $mapa_dias[$data]['valor_mao_obra'] += $valor;
                    $mapa_dias[$data]['colaboradores'][$id_f]['valor_mao_obra'] += $valor;
                    if ((int)$linha['trabalho_extra'] === 0) {
                        $mapa_dias[$data]['horas_normais'] += $qtd;
                        $mapa_dias[$data]['colaboradores'][$id_f]['horas'] += $qtd;
                    }
                    break;
                case 'Refeição':
                    $mapa_dias[$data]['valor_refeicoes'] += $valor;
                    $mapa_dias[$data]['colaboradores'][$id_f]['valor_refeicao'] += $valor;
                    break;
                case 'Deslocação':
                    $mapa_dias[$data]['valor_deslocacoes'] += $valor;
                    $mapa_dias[$data]['colaboradores'][$id_f]['valor_deslocacao'] += $valor;
                    if ((int)$linha['foi_sozinho'] === 1) {
                        $mapa_dias[$data]['viaturas_solo']++;
                    } else {
                        $mapa_dias[$data]['tem_viatura_acompanhada'] = true;
                    }
                    break;
            }
        }

        // 6. DESPESAS MANUAIS (Material, Outras, e entradas manuais de Mão de Obra/Deslocação/Refeição)
        $stmt_manuais = $pdo->prepare("SELECT d.*, u.nome AS nome_colaborador
                                        FROM obra_despesas d
                                        LEFT JOIN utilizadores u ON d.id_utilizador = u.id
                                        WHERE d.obra_id = ? AND d.origem IN ('Manual', 'Compra')
                                        ORDER BY d.data_despesa DESC, d.id DESC");
        $stmt_manuais->execute([$obra_selecionada]);
        $despesas_manuais = $stmt_manuais->fetchAll(PDO::FETCH_ASSOC);
        foreach ($despesas_manuais as $dm) {
            $total_despesas_manuais += (float)$dm['valor'];
        }

        // 7. VISITAS / REUNIÕES (deslocações do próprio Mário à obra, registadas em visitas.php)
        // Não há km nem valor gravados na tabela visitas — o custo é calculado aqui:
        //   Deslocação = obras.km (já é ida e volta) × configuracoes.preco_km
        //   Mão de Obra = 1 hora fixa (não há hora de entrada/saída registada) × utilizadores.valor_hora do colaborador que visitou
        $stmt_km_obra = $pdo->prepare("SELECT km FROM obras WHERE id = ?");
        $stmt_km_obra->execute([$obra_selecionada]);
        $km_obra_atual = (float)$stmt_km_obra->fetchColumn();

        // A tabela 'configuracoes' é do tipo chave/valor (colunas: id, chave, valor), não tem uma coluna 'preco_km' própria.
        $stmt_preco_km = $pdo->prepare("SELECT valor FROM configuracoes WHERE chave = 'preco_km' LIMIT 1");
        $stmt_preco_km->execute();
        $preco_km_config = (float)$stmt_preco_km->fetchColumn();

        $stmt_visitas = $pdo->prepare("SELECT v.id, v.data_visita, v.hora_visita, v.assunto,
                                               u.nome AS nome_colaborador, u.valor_hora
                                        FROM visitas v
                                        LEFT JOIN utilizadores u ON v.colaborador_1 = u.id
                                        WHERE v.id_obra = ?
                                        ORDER BY v.data_visita ASC, v.hora_visita ASC");
        $stmt_visitas->execute([$obra_selecionada]);
        foreach ($stmt_visitas->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $valor_hora_colab = ($v['valor_hora'] !== null) ? (float)$v['valor_hora'] : 0;
            $valor_deslocacao_visita = $km_obra_atual * $preco_km_config;
            $valor_mao_obra_visita = 1 * $valor_hora_colab; // sempre 1 hora fixa
            $valor_total_visita = $valor_deslocacao_visita + $valor_mao_obra_visita;

            $visitas_obra[] = [
                'id' => $v['id'],
                'data' => $v['data_visita'],
                'hora' => $v['hora_visita'],
                'assunto' => $v['assunto'],
                'nome_colaborador' => $v['nome_colaborador'],
                'km' => $km_obra_atual,
                'valor_deslocacao' => $valor_deslocacao_visita,
                'valor_mao_obra' => $valor_mao_obra_visita,
                'valor_total' => $valor_total_visita,
            ];
            $total_visitas += $valor_total_visita;
        }

    } catch (Exception $e) {
        error_log('gestao.php (dados): ' . $e->getMessage());
        $mensagem_erro = "Não foi possível carregar todos os dados financeiros desta obra.";
    }
}

// 8. RESULTADO DA OBRA: Valor Total Acumulado do Último Auto - Total de Despesas (Refeições + Horas Normais + Deslocações + Despesas Manuais + Visitas/Reuniões)
$total_despesas_obra = $total_refeicoes + $valor_horas_normais + $total_deslocacoes_valor + $total_despesas_manuais + $total_visitas;
$resultado_obra = $valor_total_autos - $total_despesas_obra;

// Contagens totais (nº de refeições / nº de deslocações) para mostrar nas KPI cards
$total_n_refeicoes = array_sum(array_column($refeicoes_por_funcionario, 'n_refeicoes'));

// Nº de Deslocações (viaturas): mesma lógica do Mapa Resumo da Obra — cada colaborador
// "sozinho" nesse dia é uma viatura à parte; os "acompanhados" desse mesmo dia (1, 2 ou 3
// colaboradores) partilham uma única viatura.
$total_n_deslocacoes = 0;
foreach ($mapa_dias as $dia_info) {
    $total_n_deslocacoes += $dia_info['viaturas_solo'] + ($dia_info['tem_viatura_acompanhada'] ? 1 : 0);
}

// --- MONTAR O MÊS DO MAPA-CALENDÁRIO (por defeito, o mês da atividade mais recente) ---
$meses_nomes_pt = [1=>'Janeiro', 2=>'Fevereiro', 3=>'Março', 4=>'Abril', 5=>'Maio', 6=>'Junho', 7=>'Julho', 8=>'Agosto', 9=>'Setembro', 10=>'Outubro', 11=>'Novembro', 12=>'Dezembro'];

$mes_mapa_get = $_GET['mes_mapa'] ?? '';
if (preg_match('/^\d{4}-\d{2}$/', $mes_mapa_get)) {
    $mes_mapa = $mes_mapa_get;
} elseif (!empty($mapa_dias)) {
    $datas_existentes = array_keys($mapa_dias);
    sort($datas_existentes);
    $mes_mapa = date('Y-m', strtotime(end($datas_existentes)));
} else {
    $mes_mapa = date('Y-m');
}

$timestamp_mes_mapa = strtotime($mes_mapa . '-01');
$nome_mes_mapa = $meses_nomes_pt[(int)date('n', $timestamp_mes_mapa)] . ' ' . date('Y', $timestamp_mes_mapa);
$dias_no_mes_mapa = (int)date('t', $timestamp_mes_mapa);
$primeiro_dia_semana_mapa = (int)date('N', $timestamp_mes_mapa); // 1=Segunda ... 7=Domingo
$mes_mapa_anterior = date('Y-m', strtotime('-1 month', $timestamp_mes_mapa));
$mes_mapa_seguinte = date('Y-m', strtotime('+1 month', $timestamp_mes_mapa));
?>
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestão Central - Gestão MAB</title>
    <?php /* REGRA DE OURO 8: ícone MAB no separador */ ?>
    <link rel="icon" type="image/png" href="/mab.png">
    <link rel="apple-touch-icon" href="/mab.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { font-family: system-ui, -apple-system, sans-serif; box-sizing: border-box; }
        body { background-color: #f7f9fc; margin: 0; color: #333; font-size: 14px; padding-bottom: 50px; }
        input, select, textarea, button { font-family: inherit; font-size: 14px; outline: none; }

        .topbar { background-color: #fff; padding: 10px 40px; box-shadow: 0 2px 15px rgba(0,0,0,0.05); display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; z-index: 100; }
        .topbar-left .logo { height: 35px; }
        .topbar-right { display: flex; align-items: center; gap: 20px; }
        .btn-voltar { width: 40px; height: 40px; border-radius: 50%; background: #fff; border: 1px solid #e8ecf1; color: #576574; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; font-size: 16px; transition: all 0.2s ease; box-shadow: 0 2px 6px rgba(0,0,0,0.04); flex-shrink: 0; }
        .btn-voltar:hover { background: #eef2f6; color: #27ae60; transform: translateX(-2px); }
        .btn-importar-compra { background: #eafaf1; color: #27ae60; border: 1px solid #a9dfbf; padding: 7px 12px; border-radius: 8px; font-size: 13px; font-weight: 700; text-decoration: none; margin-left: auto; display: inline-flex; align-items: center; gap: 6px; }
        .btn-importar-compra:hover { background: #27ae60; color: #fff; }
        .modal-pw { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.55); z-index: 1000; align-items: center; justify-content: center; }
        .modal-pw.show { display: flex; }
        .modal-pw .box { background: #fff; border-radius: 12px; padding: 22px; width: 92%; max-width: 400px; }
        .modal-pw input[type=password] { width: 100%; padding: 11px; border: 1px solid #dcdde1; border-radius: 8px; margin: 12px 0; }

        .user-menu { position: relative; }
        .user-btn { background: #fdfdfd; border: 1px solid #f1f2f6; border-radius: 30px; font-size: 14px; font-weight: 600; color: #2c3e50; cursor: pointer; display: flex; align-items: center; gap: 10px; padding: 6px 15px 6px 6px; transition: 0.2s; }
        .user-btn:hover { background: #fff; box-shadow: 0 4px 10px rgba(0,0,0,0.05); }
        .user-avatar { background: #e74c3c; color: white; width: 28px; height: 28px; border-radius: 50%; display: flex; justify-content: center; align-items: center; font-size: 14px; border: 2px solid #fadbd8; }

        .dropdown-content { display: none; position: absolute; right: 0; top: 100%; background: #fff; min-width: 180px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); border-radius: 8px; border: 1px solid #f1f2f6; overflow: hidden; margin-top: 5px; z-index: 200; }
        .user-menu:hover .dropdown-content, .user-menu.aberto .dropdown-content { display: block; }
        .dropdown-content a { color: #576574; padding: 12px 20px; text-decoration: none; display: block; font-size: 14px; }
        .dropdown-content a:hover { background: #fdf2f2; color: #27ae60; }

        .container { max-width: 1200px; margin: 25px auto; padding: 0 20px; }

        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; border-bottom: 1px solid #e1e5ea; padding-bottom: 15px; flex-wrap: wrap; gap: 15px; }
        .page-title { margin: 0; color: #2c3e50; font-size: 22px; font-weight: 800; display: flex; align-items: center; gap: 10px; }
        .page-title i { color: #27ae60; }

        .btn-acao-header { background: #fdfdfd; color: #576574; border: 1px solid #e1e5ea; padding: 8px 15px; border-radius: 30px; text-decoration: none; font-weight: 700; font-size: 13px; display: inline-flex; align-items: center; gap: 6px; transition: 0.2s; cursor: pointer; }
        .btn-acao-header:hover { background: #f1f2f6; color: #2c3e50; }
        .btn-acao-header-import { color: #7f8c8d; border-color: #dcdde1; background: #f8f9fa; }
        .btn-acao-header-import:hover { background: #e1e5ea; color: #34495e; border-color: #bdc3c7;}

        .btn-acao-jdias { color: #e67e22; border-color: #fae5d3; background: #fdf2e9; }
        .btn-acao-jdias:hover { background: #fae5d3; color: #d35400; border-color: #f5cba7; }
        .btn-acao-lsjr { color: #2471a3; border-color: #d4e6f1; background: #ebf5fb; }
        .btn-acao-lsjr:hover { background: #d4e6f1; color: #1a5276; border-color: #a9cce3; }

        .card { background: #fff; padding: 25px; border-radius: 12px; border: 1px solid #e1e5ea; box-shadow: 0 2px 10px rgba(0,0,0,0.03); margin-bottom: 20px; }
        h2 { font-size: 15px; color: #27ae60; margin: 0 0 15px 0; border-bottom: 1px solid #f1f2f6; padding-bottom: 8px; text-transform: uppercase; display: flex; align-items: center; gap: 8px; }

        /* Dropdown Obra */
        .selector-box { background: #f8f9fa; border: 1px solid #dcdde1; padding: 20px; border-radius: 8px; margin-bottom: 25px; display: flex; flex-direction: column; gap: 10px;}
        .selector-box label { font-weight: 700; color: #2c3e50; text-transform: uppercase; font-size: 12px; }
        .selector-box select { width: 100%; padding: 12px; border-radius: 8px; border: 1px solid #bdc3c7; font-size: 15px; cursor: pointer; }
        .selector-box select:focus { border-color: #27ae60; box-shadow: 0 0 0 3px rgba(39, 174, 96, 0.1); }

        /* KPI Resumo Financeiro */
        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .kpi-card { background: #fff; border-radius: 10px; padding: 20px; display: flex; align-items: center; justify-content: space-between; border: 1px solid #e1e5ea; position: relative; overflow: hidden; }
        .kpi-card::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; }
        .kpi-orcamento::before { background: #3498db; }
        .kpi-refeicoes::before { background: #16a085; }
        .kpi-horas::before { background: #e67e22; }
        .kpi-deslocacoes::before { background: #8e44ad; }
        .kpi-despesas-manuais::before { background: #c0392b; }
        .kpi-visitas::before { background: #2980b9; }

        .kpi-info { display: flex; flex-direction: column; }
        .kpi-title { font-size: 11px; color: #7f8c8d; text-transform: uppercase; font-weight: 700; margin-bottom: 5px; }
        .kpi-qtd { font-weight: 400; text-transform: none; color: #b2bec3; }
        .kpi-value { font-size: 22px; font-weight: 800; line-height: 1;}
        .kpi-value.kpi-sem-dados { font-size: 14px; color: #d35400; font-weight: 700; }
        .kpi-icon { font-size: 24px; opacity: 0.2; }

        .kpi-resultado-bar { background: #fff; border-radius: 10px; padding: 18px 25px; margin-bottom: 25px; border: 1px solid #e1e5ea; display: flex; align-items: center; justify-content: center; flex-wrap: wrap; gap: 15px; }
        .kpi-resultado-item { display: flex; flex-direction: column; align-items: center; text-align: center; }
        .kpi-resultado-label { font-size: 11px; color: #7f8c8d; text-transform: uppercase; font-weight: 700; margin-bottom: 4px; }
        .kpi-resultado-valor { font-size: 20px; font-weight: 800; line-height: 1; }
        .kpi-resultado-valor.kpi-sem-dados { font-size: 14px; color: #d35400; }
        .kpi-resultado-oper { font-size: 22px; font-weight: 800; color: #bdc3c7; }
        .kpi-resultado-item.kpi-resultado-final .kpi-resultado-label { color: #2c3e50; }
        .kpi-resultado-item.kpi-resultado-final .kpi-resultado-valor { font-size: 26px; }

        /* Tabelas por funcionário */
        .table-responsive { width: 100%; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th { padding: 12px 15px; background: #f1f2f6; color: #576574; font-size: 11px; text-transform: uppercase; text-align: left; border-bottom: 2px solid #e1e5ea; font-weight: 700; }
        td { padding: 12px 15px; vertical-align: middle; color: #2c3e50; border-bottom: 1px dashed #f1f2f6; }
        tbody tr:last-child td { border-bottom: none; }

        .text-center { text-align: center !important; }
        .text-right { text-align: right !important; }

        tfoot td { font-weight: 800; font-size: 14px; color: #2c3e50; border-top: 2px solid #bdc3c7; background: #fdfdfd; }

        /* Grupos expansíveis (clicar no funcionário mostra o detalhe dia a dia) */
        .group-header td { cursor: pointer; transition: 0.2s; }
        .group-header:hover td { background-color: #f8f9fa; }
        .icon-toggle { width: 22px; height: 22px; display: inline-flex; align-items: center; justify-content: center; background: #e1e5ea; border-radius: 4px; color: #576574; font-size: 11px; transition: 0.2s; }
        .group-header:hover .icon-toggle { background: #34495e; color: #fff; }
        .detail-row td { background-color: #fafbfc; font-size: 13px; color: #576574; }
        .detail-row:hover td { background-color: #f5f6f8; }
        .badge-sozinho { background:#eafaf1; color:#27ae60; padding:3px 10px; border-radius:12px; font-size:11px; font-weight:700; border:1px solid #a9dfbf; }
        .badge-acompanhado { background:#fef5e7; color:#e67e22; padding:3px 10px; border-radius:12px; font-size:11px; font-weight:700; border:1px solid #f8d9a0; }

        .empty-inline { color: #95a5a6; font-size: 13px; padding: 10px 0; }

        .empty-state { text-align: center; padding: 40px 20px; color: #95a5a6; }
        .empty-state i { font-size: 40px; margin-bottom: 15px; color: #dcdde1; }
        .empty-state h3 { margin: 0 0 5px; color: #7f8c8d; }

        /* Alertas (mensagens de sucesso/erro) */
        .alert { padding: 15px; border-radius: 8px; margin-bottom: 20px; text-align: center; font-weight: 600; }
        .alert-sucesso { background: #e8f5e9; color: #2e7d32; border: 1px solid #c8e6c9; }
        .alert-erro { background: #fdeded; color: #c0392b; border: 1px solid #f9cccc; }

        /* Formulário de Registar Nova Despesa Manual */
        .form-row { display: flex; gap: 15px; align-items: flex-end; flex-wrap: wrap; }
        .form-group { display: flex; flex-direction: column; flex: 1; min-width: 150px; }
        .form-group label { font-weight: 700; margin-bottom: 6px; font-size: 11px; color: #576574; text-transform: uppercase; }
        .form-group input, .form-group select { padding: 10px 12px; border: 1px solid #dcdde1; border-radius: 8px; font-size: 14px; background: #fff; }
        .form-group input:focus, .form-group select:focus { border-color: #27ae60; box-shadow: 0 0 0 3px rgba(39, 174, 96, 0.1); }
        .btn-add-despesa { background: #27ae60; color: #fff; border: none; padding: 11px 25px; border-radius: 8px; font-weight: 700; cursor: pointer; transition: 0.2s; white-space: nowrap; }
        .btn-add-despesa:hover { background: #229954; }
        .btn-secondary { background: #f1f2f6; color: #576574; border: 1px solid #dcdde1; padding: 11px 15px; border-radius: 8px; font-weight: 600; cursor: pointer; transition: 0.2s; white-space: nowrap; display: none; align-items: center; gap: 5px; }
        .btn-secondary:hover { background: #e1e5ea; }
        .btn-icon { color: #576574; border: none; background: none; font-size: 16px; cursor: pointer; transition: color 0.2s; padding: 0; }
        .btn-icon:hover { color: #27ae60; }
        .btn-icon.btn-del:hover { color: #e74c3c; }

        /* Mapa Resumo (calendário) */
        .mapa-nav { display: flex; align-items: center; justify-content: center; gap: 20px; margin-bottom: 20px; }
        .btn-mapa-nav { width: 34px; height: 34px; border-radius: 50%; background: #f1f2f6; color: #576574; display: flex; align-items: center; justify-content: center; text-decoration: none; transition: 0.2s; }
        .btn-mapa-nav:hover { background: #27ae60; color: #fff; }
        .mapa-mes-atual { font-weight: 800; color: #2c3e50; font-size: 16px; text-transform: capitalize; min-width: 160px; text-align: center; }

        .mapa-calendario { display: grid; grid-template-columns: repeat(7, 1fr); gap: 6px; }
        .mapa-dia-semana { text-align: center; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #95a5a6; padding-bottom: 6px; }
        .mapa-dia { min-height: 78px; border: 1px solid #f1f2f6; border-radius: 8px; padding: 6px 8px; display: flex; flex-direction: column; gap: 4px; background: #fdfdfd; }
        .mapa-dia-vazio { border: none; background: transparent; }
        .mapa-dia-numero { font-size: 12px; font-weight: 700; color: #bdc3c7; }
        .mapa-dia-com-dados { background: #eafaf1; border-color: #a9dfbf; cursor: help; }
        .mapa-dia-com-dados .mapa-dia-numero { color: #27ae60; }
        .mapa-dia-colaboradores { font-size: 11px; color: #576574; }
        .mapa-dia-horas { font-size: 11px; color: #e67e22; font-weight: 700; }
        .mapa-dia-valor { font-size: 12px; color: #2c3e50; font-weight: 800; margin-top: auto; }

        @media (max-width: 600px) {
            .mapa-dia { min-height: 60px; padding: 4px 5px; }
            .mapa-dia-colaboradores, .mapa-dia-horas { display: none; }
        }

        @media (max-width: 768px) {
            .topbar { padding: 10px 15px; }
            .user-nome { display: none; }
            .page-header { margin-bottom: 15px; padding-bottom: 10px; }
            .page-title { font-size: 18px; }
            .kpi-grid { grid-template-columns: 1fr 1fr; }
            .form-row { flex-direction: column; align-items: stretch; }
        }
        @media (max-width: 480px) {
            .kpi-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<?= obraPesquisaJs() ?>

    <header class="topbar">
        <div class="topbar-left"><a href="index.php"><img src="mab.png" alt="MAB" class="logo"></a></div>
        <div class="topbar-right">
            <a href="index.php" class="btn-voltar" title="Voltar" aria-label="Voltar"><i class="fa-solid fa-arrow-left"></i></a>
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

        <?php if ($mensagem_erro): ?>
            <div style="background: #fdeded; color: #c0392b; padding: 15px; border-radius: 8px; margin-bottom: 20px; text-align: center; font-weight: bold; border: 1px solid #f9cccc;">
                <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars($mensagem_erro) ?>
            </div>
        <?php endif; ?>

        <?php if ($mensagem_despesa): ?>
            <div class="alert alert-<?= $tipo_mensagem_despesa ?>"><?= htmlspecialchars($mensagem_despesa) ?></div>
        <?php endif; ?>

        <div class="page-header">
            <h1 class="page-title"><i class="fa-solid fa-coins"></i> Gestão Central</h1>
            <div class="header-actions">
                <?php if ($obra_selecionada): ?>
                    <a href="gestao.php" class="btn-acao-header"><i class="fa-solid fa-table-cells-large"></i> Todas as opções</a>
                    <a href="gestao_relatorio.php?id_obra=<?= $obra_selecionada ?>" target="_blank" class="btn-acao-header" style="color:#27ae60; border-color:#a9dfbf; background:#eafaf1;"><i class="fa-solid fa-print"></i> Imprimir Relatório</a>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!$obra_selecionada): ?>
        <!-- PÁGINA INICIAL DA GESTÃO: todas as opções em cartões (como no índice) -->
        <style>
            .gc-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 16px; margin-bottom: 25px; }
            .gc-card { background: #fff; border-radius: 12px; padding: 20px; text-decoration: none; color: #333; border: 1px solid #e1e5ea; box-shadow: 0 4px 15px rgba(0,0,0,0.03); transition: all .2s; display: block; position: relative; }
            .gc-card:hover { transform: translateY(-3px); box-shadow: 0 8px 25px rgba(0,0,0,0.08); border-color: var(--c); }
            .gc-ico { width: 44px; height: 44px; border-radius: 10px; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 19px; margin-bottom: 12px; background: var(--c); }
            .gc-card h3 { margin: 0 0 6px; font-size: 16px; color: #2c3e50; font-weight: 800; }
            .gc-card p { margin: 0; font-size: 12px; color: #7f8c8d; line-height: 1.5; }
            .gc-badge { position: absolute; top: 16px; right: 16px; background: #fdf2f2; color: #b32a2a; border: 1px solid #f5c6cb; border-radius: 12px; padding: 3px 10px; font-size: 11px; font-weight: 700; }
            @media (max-width: 768px) { .gc-grid { grid-template-columns: 1fr 1fr; gap: 10px; } .gc-card { padding: 14px; } .gc-card p { display: none; } .gc-badge { position: static; display: inline-block; margin-top: 6px; } }
        </style>
        <div class="gc-grid">
            <a href="#analise" class="gc-card" style="--c:#8e44ad;" onclick="setTimeout(() => { const s = document.querySelector('.selector-box input, #select_obra'); if (s) s.focus(); }, 300)">
                <div class="gc-ico"><i class="fa-solid fa-magnifying-glass-chart"></i></div>
                <h3>Análise de Obra</h3><p>Orçamento, autos, horas, refeições, deslocações, despesas e resultado de uma obra.</p>
            </a>
            <a href="#servicos" class="gc-card" style="--c:#b32a2a;">
                <div class="gc-ico"><i class="fa-solid fa-screwdriver-wrench"></i></div>
                <h3>Serviços</h3><p>Resumo do período, horas e custo, e serviços por faturar.</p>
                <?php if ($srv_por_faturar): ?><span class="gc-badge"><?= count($srv_por_faturar) ?> por faturar</span><?php endif; ?>
            </a>
            <a href="#historial" class="gc-card" style="--c:#7f8c8d;">
                <div class="gc-ico"><i class="fa-solid fa-box-archive"></i></div>
                <h3>Obras Encerradas</h3><p>Historial com o resultado final de cada obra concluída.</p>
                <?php if ($historico): ?><span class="gc-badge" style="background:#f1f2f6; color:#576574; border-color:#dcdde1;"><?= count($historico) ?></span><?php endif; ?>
            </a>
            <a href="funcionarios.php" class="gc-card" style="--c:#16a085;">
                <div class="gc-ico"><i class="fa-solid fa-users-gear"></i></div>
                <h3>Funcionários</h3><p>Análise da equipa: horas, custos e produtividade de cada funcionário.</p>
            </a>
            <a href="jdias.php" class="gc-card" style="--c:#2980b9;">
                <div class="gc-ico"><i class="fa-solid fa-file-invoice"></i></div>
                <h3>Faturação J. Dias</h3><p>Módulo de faturação J. Dias.</p>
            </a>
            <a href="lsjr.php" class="gc-card" style="--c:#e67e22;">
                <div class="gc-ico"><i class="fa-solid fa-file-invoice"></i></div>
                <h3>Faturação LSJR</h3><p>Módulo de faturação LSJR.</p>
            </a>
        </div>
        <?php endif; ?>

        <div class="selector-box" id="analise" style="scroll-margin-top: 90px;">
            <label for="select_obra"><i class="fa-solid fa-helmet-safety"></i> Selecione a Obra para Análise Financeira</label>
            <form method="GET" action="gestao.php">
                <select name="id_obra" id="select_obra" data-pesquisa-obra onchange="this.form.submit()">
                    <option value="">-- Escolha uma Obra --</option>
                    <?php foreach ($obras_lista as $obra): ?>
                        <option value="<?= $obra['id'] ?>" <?= ($obra_selecionada == $obra['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars(obraRotulo($obra['referencia_obra'] ?? '', $obra['nome_cliente'] ?: 'Sem Cliente', $obra['nome'])) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>

        <?php if ($obra_selecionada): ?>

            <div class="kpi-grid">
                <div class="kpi-card kpi-orcamento">
                    <div class="kpi-info">
                        <span class="kpi-title">Orçamento Adjudicado</span>
                        <?php if ($tem_orcamento): ?>
                            <span class="kpi-value" style="color:#3498db;"><?= formatNumberToPT($valor_adjudicado) ?> €
                                <span style="font-size:13px; font-weight:700; color:#7f8c8d; margin-left:6px; white-space:nowrap;" title="Horas de trabalho orçamentadas (soma de quantidade × tempo de mão de obra de cada linha do orçamento)"><i class="fa-regular fa-clock"></i> <?= formatHoras($horas_orcamentadas) ?></span>
                            </span>
                        <?php else: ?>
                            <span class="kpi-value kpi-sem-dados"><i class="fa-solid fa-circle-info"></i> Sem orçamento adjudicado</span>
                        <?php endif; ?>
                    </div>
                    <i class="fa-solid fa-file-signature kpi-icon" style="color:#3498db;"></i>
                </div>

                <div class="kpi-card kpi-refeicoes">
                    <div class="kpi-info">
                        <span class="kpi-title">Refeições <span class="kpi-qtd">(<?= $total_n_refeicoes ?>)</span></span>
                        <span class="kpi-value" style="color:#16a085;"><?= formatNumberToPT($total_refeicoes) ?> €</span>
                    </div>
                    <i class="fa-solid fa-utensils kpi-icon" style="color:#16a085;"></i>
                </div>

                <div class="kpi-card kpi-horas">
                    <div class="kpi-info">
                        <span class="kpi-title">Horas Normais de Trabalho <span class="kpi-qtd">(<?= formatHoras($total_horas_normais) ?>)</span></span>
                        <span class="kpi-value" style="color:#e67e22;"><?= formatNumberToPT($valor_horas_normais) ?> €</span>
                    </div>
                    <i class="fa-solid fa-clock kpi-icon" style="color:#e67e22;"></i>
                </div>

                <div class="kpi-card kpi-deslocacoes">
                    <div class="kpi-info">
                        <span class="kpi-title">Deslocações <span class="kpi-qtd">(<?= $total_n_deslocacoes ?>)</span></span>
                        <span class="kpi-value" style="color:#8e44ad;"><?= formatNumberToPT($total_deslocacoes_valor) ?> €</span>
                    </div>
                    <i class="fa-solid fa-route kpi-icon" style="color:#8e44ad;"></i>
                </div>

                <div class="kpi-card kpi-despesas-manuais">
                    <div class="kpi-info">
                        <span class="kpi-title">Despesas Manuais</span>
                        <span class="kpi-value" style="color:#c0392b;"><?= formatNumberToPT($total_despesas_manuais) ?> €</span>
                    </div>
                    <i class="fa-solid fa-receipt kpi-icon" style="color:#c0392b;"></i>
                </div>

                <div class="kpi-card kpi-visitas">
                    <div class="kpi-info">
                        <span class="kpi-title">Visitas / Reuniões <span class="kpi-qtd">(<?= count($visitas_obra) ?>)</span></span>
                        <span class="kpi-value" style="color:#2980b9;"><?= formatNumberToPT($total_visitas) ?> €</span>
                    </div>
                    <i class="fa-solid fa-people-arrows kpi-icon" style="color:#2980b9;"></i>
                </div>

            </div>

            <div class="kpi-resultado-bar" title="Valor total acumulado (adjudicados + suplementares) do último auto de medição, menos o total de despesas (refeições + horas normais + deslocações + despesas manuais + visitas/reuniões).">
                <?php if ($tem_auto): ?>
                    <div class="kpi-resultado-item">
                        <span class="kpi-resultado-label">Valor dos Autos</span>
                        <span class="kpi-resultado-valor" style="color:#27ae60;"><?= formatNumberToPT($valor_total_autos) ?> €</span>
                    </div>
                    <span class="kpi-resultado-oper">−</span>
                    <div class="kpi-resultado-item">
                        <span class="kpi-resultado-label">Despesas</span>
                        <span class="kpi-resultado-valor" style="color:#c0392b;"><?= formatNumberToPT($total_despesas_obra) ?> €</span>
                    </div>
                    <span class="kpi-resultado-oper">=</span>
                    <div class="kpi-resultado-item kpi-resultado-final">
                        <span class="kpi-resultado-label">Resultado da Obra</span>
                        <span class="kpi-resultado-valor" style="color:<?= $resultado_obra >= 0 ? '#27ae60' : '#c0392b' ?>;"><?= formatNumberToPT($resultado_obra) ?> €</span>
                    </div>
                <?php else: ?>
                    <div class="kpi-resultado-item kpi-resultado-final">
                        <span class="kpi-resultado-label">Resultado da Obra</span>
                        <span class="kpi-resultado-valor kpi-sem-dados"><i class="fa-solid fa-circle-info"></i> Sem autos de medição</span>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card" id="form_despesa_card">
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:5px;">
                    <h2 id="form_despesa_title" style="margin:0;"><i class="fa-solid fa-plus-circle"></i> Registar Nova Despesa Manual</h2>
                    <a href="obra_compras.php?id_obra=<?= (int)$obra_selecionada ?>" class="btn-importar-compra" title="Importar a fatura / encomenda linha a linha, associar aos artigos do orçamento e comparar horas"><i class="fa-solid fa-file-import"></i> Importar fatura / encomenda</a>
                </div>
                <form method="POST" action="gestao.php?id_obra=<?= $obra_selecionada ?>" class="form-row" id="formDespesaGestao"><?php /* REGRA DE OURO 7 */ ?><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(gerar_csrf_token()) ?>">
                    <input type="hidden" name="add_despesa" id="add_despesa_flag_gestao" value="1">
                    <input type="hidden" name="id_despesa_edit" id="id_despesa_edit_gestao" value="">

                    <div class="form-group" style="flex: 0.8;">
                        <label>Tipo</label>
                        <select name="tipo_despesa" id="tipo_despesa_gestao" onchange="adaptarFormularioDespesa()" required>
                            <option value="Material">Compra Material</option>
                            <option value="Mão de Obra">Mão de Obra (Normal)</option>
                            <option value="Mão de Obra (Extra)">Mão de Obra (Extra)</option>
                            <option value="Deslocação">Deslocação / KM</option>
                            <option value="Refeição">Refeição</option>
                            <option value="Outras">Outras Despesas</option>
                        </select>
                    </div>

                    <div class="form-group" style="flex: 0.8;">
                        <label>Data</label>
                        <input type="date" name="data_despesa" id="data_despesa_gestao" value="<?= date('Y-m-d') ?>" required>
                    </div>

                    <div class="form-group" style="flex: 2;">
                        <label id="lbl_descricao_gestao">Fornecedor / Loja *</label>
                        <input type="text" name="descricao" id="input_descricao_gestao" placeholder="Ex: Leroy Merlin" required>
                    </div>

                    <div class="form-group" style="flex: 0.8; display:none;" id="box_quantidade_gestao">
                        <label id="lbl_quantidade_gestao">Qtd</label>
                        <input type="text" name="quantidade" id="input_quantidade_gestao" placeholder="0">
                    </div>

                    <div class="form-group" style="flex: 0.8;">
                        <label>Valor Total (€) *</label>
                        <input type="text" name="valor" id="input_valor_gestao" placeholder="0,00" required>
                    </div>

                    <div style="display:flex; gap:10px; align-items:flex-end;">
                        <button type="button" class="btn-secondary" id="btn_cancel_edit_gestao" onclick="cancelarEdicaoDespesa()"><i class="fa-solid fa-xmark"></i> Cancelar</button>
                        <button type="submit" class="btn-add-despesa" id="btn_submit_despesa_gestao"><i class="fa-solid fa-check"></i> Adicionar</button>
                    </div>
                </form>
                <p style="margin: 12px 0 0; font-size: 12px; color: #95a5a6;">
                    Para sincronizar despesas com os relatórios de obra, usa o botão na página
                    <a href="obra_despesas.php?id=<?= $obra_selecionada ?>" style="color:#27ae60; font-weight:700;">Despesas da Obra</a>.
                </p>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-receipt"></i> Despesas Manuais Registadas</h2>
                <?php if (empty($despesas_manuais)): ?>
                    <p class="empty-inline">Ainda não existem despesas manuais registadas nesta obra.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th style="width:100px;">Data</th>
                                    <th style="width:150px;">Tipo</th>
                                    <th>Descrição</th>
                                    <th style="width:140px;">Colaborador</th>
                                    <th class="text-right" style="width:120px;">Valor (€)</th>
                                    <th class="text-center" style="width:110px;">Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($despesas_manuais as $dm): ?>
                                    <tr>
                                        <td><?= date('d/m/Y', strtotime($dm['data_despesa'])) ?></td>
                                        <td><?= htmlspecialchars($dm['tipo_despesa']) ?></td>
                                        <td><?= htmlspecialchars($dm['descricao']) ?><?= ($dm['origem'] ?? '') === 'Compra' ? ' <span style="font-size:10px; font-weight:800; color:#27ae60; background:#eafaf1; padding:2px 6px; border-radius:8px;">IMPORTADA</span>' : '' ?></td>
                                        <td style="color:#16a085; font-weight:600; font-size:13px;"><?= htmlspecialchars($dm['nome_colaborador'] ?? '-') ?></td>
                                        <td class="text-right" style="font-weight:700;"><?= formatNumberToPT($dm['valor']) ?> €</td>
                                        <td class="text-center">
                                            <?php if (($dm['origem'] ?? '') === 'Compra'): ?>
                                            <a href="obra_compras.php?id_obra=<?= (int)$obra_selecionada ?>#compra-<?= (int)($dm['id_compra'] ?? 0) ?>" class="btn-icon" title="Compra importada: ver as linhas / anular em Compras da obra"><i class="fa-solid fa-file-import" style="color:#27ae60;"></i></a>
                                            <?php else: ?>
                                            <div style="display:flex; gap:8px; justify-content:center; align-items:center;">
                                                <button type="button" class="btn-icon" onclick='editarDespesaGestao(<?= json_encode($dm, JSON_HEX_APOS | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)' title="Editar"><i class="fa-solid fa-pen-to-square"></i></button>
                                                <form method="POST" action="gestao.php?id_obra=<?= $obra_selecionada ?>" style="margin:0;" onsubmit="return confirm('Duplicar esta despesa com a data de hoje?');"><?php /* REGRA DE OURO 7 */ ?><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(gerar_csrf_token()) ?>">
                                                    <input type="hidden" name="duplicar_despesa_id" value="<?= $dm['id'] ?>">
                                                    <button type="submit" class="btn-icon" title="Duplicar"><i class="fa-solid fa-copy"></i></button>
                                                </form>
                                                <button type="button" class="btn-icon btn-del" title="Apagar" onclick="abrirApagarDespesa(<?= (int)$dm['id'] ?>)"><i class="fa-solid fa-trash-can"></i></button>
                                            </div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td colspan="4">Total</td>
                                    <td class="text-right"><?= formatNumberToPT($total_despesas_manuais) ?> €</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-people-arrows"></i> Visitas / Reuniões Registadas</h2>
                <?php if (empty($visitas_obra)): ?>
                    <p class="empty-inline">Ainda não existem visitas registadas nesta obra.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th style="width:100px;">Data</th>
                                    <th>Assunto</th>
                                    <th style="width:140px;">Colaborador</th>
                                    <th class="text-right" style="width:100px;">Deslocação</th>
                                    <th class="text-right" style="width:100px;">Mão de Obra (1h)</th>
                                    <th class="text-right" style="width:110px;">Total (€)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($visitas_obra as $vt): ?>
                                    <tr>
                                        <td><?= date('d/m/Y', strtotime($vt['data'])) ?></td>
                                        <td><?= htmlspecialchars($vt['assunto']) ?></td>
                                        <td style="color:#16a085; font-weight:600; font-size:13px;"><?= htmlspecialchars($vt['nome_colaborador'] ?? '-') ?></td>
                                        <td class="text-right"><?= formatNumberToPT($vt['valor_deslocacao']) ?> €</td>
                                        <td class="text-right"><?= formatNumberToPT($vt['valor_mao_obra']) ?> €</td>
                                        <td class="text-right" style="font-weight:700;"><?= formatNumberToPT($vt['valor_total']) ?> €</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td colspan="5">Total</td>
                                    <td class="text-right"><?= formatNumberToPT($total_visitas) ?> €</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-utensils"></i> Refeições por Funcionário <span style="font-size:11px; color:#95a5a6; text-transform:none; font-weight:400; margin-left:auto;">(clique num funcionário para ver o detalhe por dia)</span></h2>
                <?php if (empty($refeicoes_por_funcionario)): ?>
                    <p class="empty-inline">Sem refeições registadas para esta obra.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th style="width:30px;"></th>
                                    <th>Funcionário</th>
                                    <th class="text-center" style="width:140px;">Nº Refeições</th>
                                    <th class="text-right" style="width:140px;">Valor (€)</th>
                                </tr>
                            </thead>
                            <?php foreach ($refeicoes_por_funcionario as $id_f => $rf): ?>
                                <tbody class="group-header" onclick="toggleGroup('ref-<?= $id_f ?>')">
                                    <tr>
                                        <td class="text-center"><span class="icon-toggle" id="icon-ref-<?= $id_f ?>"><i class="fa-solid fa-plus"></i></span></td>
                                        <td><?= htmlspecialchars($rf['nome']) ?></td>
                                        <td class="text-center"><?= (int)$rf['n_refeicoes'] ?></td>
                                        <td class="text-right"><?= formatNumberToPT($rf['total_valor']) ?> €</td>
                                    </tr>
                                </tbody>
                                <tbody class="group-details" id="details-ref-<?= $id_f ?>" style="display:none;">
                                    <?php foreach ($rf['dias'] as $dia): ?>
                                        <tr class="detail-row">
                                            <td></td>
                                            <td><i class="fa-regular fa-calendar" style="color:#bdc3c7; margin-right:6px;"></i><?= date('d/m/Y', strtotime($dia['data'])) ?></td>
                                            <td class="text-center">—</td>
                                            <td class="text-right"><?= formatNumberToPT($dia['valor']) ?> €</td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            <?php endforeach; ?>
                            <tfoot>
                                <tr>
                                    <td></td>
                                    <td>Total</td>
                                    <td class="text-center"><?= array_sum(array_column($refeicoes_por_funcionario, 'n_refeicoes')) ?></td>
                                    <td class="text-right"><?= formatNumberToPT($total_refeicoes) ?> €</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-clock"></i> Horas Normais de Trabalho por Funcionário <span style="font-size:11px; color:#95a5a6; text-transform:none; font-weight:400; margin-left:auto;">(clique num funcionário para ver o detalhe por dia)</span></h2>
                <?php if (empty($horas_normais_por_funcionario)): ?>
                    <p class="empty-inline">Sem horas normais registadas para esta obra.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th style="width:30px;"></th>
                                    <th>Funcionário</th>
                                    <th class="text-center" style="width:110px;">€/h</th>
                                    <th class="text-center" style="width:140px;">Horas</th>
                                    <th class="text-right" style="width:140px;">Valor (€)</th>
                                </tr>
                            </thead>
                            <?php foreach ($horas_normais_por_funcionario as $id_f => $hn): ?>
                                <tbody class="group-header" onclick="toggleGroup('hn-<?= $id_f ?>')">
                                    <tr>
                                        <td class="text-center"><span class="icon-toggle" id="icon-hn-<?= $id_f ?>"><i class="fa-solid fa-plus"></i></span></td>
                                        <td><?= htmlspecialchars($hn['nome']) ?></td>
                                        <td class="text-center"><?= ($hn['valor_hora'] !== null) ? formatNumberToPT($hn['valor_hora']) . ' €' : '—' ?></td>
                                        <td class="text-center"><?= formatHoras($hn['total_horas']) ?></td>
                                        <td class="text-right"><?= formatNumberToPT($hn['total_valor']) ?> €</td>
                                    </tr>
                                </tbody>
                                <tbody class="group-details" id="details-hn-<?= $id_f ?>" style="display:none;">
                                    <?php foreach ($hn['dias'] as $dia): ?>
                                        <tr class="detail-row">
                                            <td></td>
                                            <td><i class="fa-regular fa-calendar" style="color:#bdc3c7; margin-right:6px;"></i><?= date('d/m/Y', strtotime($dia['data'])) ?></td>
                                            <td class="text-center"><?= ($hn['valor_hora'] !== null) ? formatNumberToPT($hn['valor_hora']) . ' €' : '—' ?></td>
                                            <td class="text-center"><?= formatHoras($dia['horas']) ?></td>
                                            <td class="text-right"><?= formatNumberToPT($dia['valor']) ?> €</td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            <?php endforeach; ?>
                            <tfoot>
                                <tr>
                                    <td></td>
                                    <td>Total</td>
                                    <td class="text-center">—</td>
                                    <td class="text-center"><?= formatHoras($total_horas_normais) ?></td>
                                    <td class="text-right"><?= formatNumberToPT($valor_horas_normais) ?> €</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-route"></i> Deslocações por Funcionário <span style="font-size:11px; color:#95a5a6; text-transform:none; font-weight:400; margin-left:auto;">(clique num funcionário para ver o detalhe por dia)</span></h2>
                <?php if (empty($deslocacoes_por_funcionario)): ?>
                    <p class="empty-inline">Sem deslocações registadas para esta obra.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th style="width:30px;"></th>
                                    <th>Funcionário</th>
                                    <th class="text-center" style="width:140px;">Nº Deslocações</th>
                                    <th class="text-center" style="width:120px;">Km Atribuídos</th>
                                    <th class="text-center" style="width:110px;">€/km</th>
                                    <th class="text-right" style="width:140px;">Valor (€)</th>
                                </tr>
                            </thead>
                            <?php foreach ($deslocacoes_por_funcionario as $id_f => $dl): ?>
                                <tbody class="group-header" onclick="toggleGroup('desl-<?= $id_f ?>')">
                                    <tr>
                                        <td class="text-center"><span class="icon-toggle" id="icon-desl-<?= $id_f ?>"><i class="fa-solid fa-plus"></i></span></td>
                                        <td><?= htmlspecialchars($dl['nome']) ?></td>
                                        <td class="text-center"><?= (int)$dl['n_deslocacoes'] ?></td>
                                        <td class="text-center"><?= formatNumberToPT($dl['total_km']) ?></td>
                                        <td class="text-center"><?= ($dl['valor_km_medio'] !== null) ? formatNumberToPT($dl['valor_km_medio']) . ' €' : '—' ?></td>
                                        <td class="text-right"><?= formatNumberToPT($dl['total_valor']) ?> €</td>
                                    </tr>
                                </tbody>
                                <tbody class="group-details" id="details-desl-<?= $id_f ?>" style="display:none;">
                                    <?php foreach ($dl['dias'] as $dia): ?>
                                        <tr class="detail-row">
                                            <td></td>
                                            <td><i class="fa-regular fa-calendar" style="color:#bdc3c7; margin-right:6px;"></i><?= date('d/m/Y', strtotime($dia['data'])) ?></td>
                                            <td class="text-center">
                                                <?php if ($dia['sozinho']): ?>
                                                    <span class="badge-sozinho"><i class="fa-solid fa-user"></i> Sozinho</span>
                                                <?php else: ?>
                                                    <span class="badge-acompanhado"><i class="fa-solid fa-user-group"></i> Acompanhado</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center"><?= formatNumberToPT($dia['km']) ?></td>
                                            <td class="text-center"><?= ($dia['valor_km'] !== null) ? formatNumberToPT($dia['valor_km']) . ' €' : '—' ?></td>
                                            <td class="text-right"><?= formatNumberToPT($dia['valor']) ?> €</td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            <?php endforeach; ?>
                            <tfoot>
                                <tr>
                                    <td></td>
                                    <td>Total</td>
                                    <td class="text-center"><?= array_sum(array_column($deslocacoes_por_funcionario, 'n_deslocacoes')) ?></td>
                                    <td class="text-center"><?= formatNumberToPT(array_sum(array_column($deslocacoes_por_funcionario, 'total_km'))) ?></td>
                                    <td class="text-center">—</td>
                                    <td class="text-right"><?= formatNumberToPT($total_deslocacoes_valor) ?> €</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card">
                <h2><i class="fa-solid fa-calendar-days"></i> Mapa Resumo da Obra</h2>
                <div class="mapa-nav">
                    <a href="?id_obra=<?= $obra_selecionada ?>&mes_mapa=<?= $mes_mapa_anterior ?>" class="btn-mapa-nav" title="Mês anterior"><i class="fa-solid fa-chevron-left"></i></a>
                    <span class="mapa-mes-atual"><?= htmlspecialchars($nome_mes_mapa) ?></span>
                    <a href="?id_obra=<?= $obra_selecionada ?>&mes_mapa=<?= $mes_mapa_seguinte ?>" class="btn-mapa-nav" title="Mês seguinte"><i class="fa-solid fa-chevron-right"></i></a>
                </div>

                <?php if (empty($mapa_dias)): ?>
                    <p class="empty-inline">Sem atividade registada nesta obra.</p>
                <?php else: ?>
                    <div class="mapa-calendario">
                        <?php foreach (['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'] as $dia_semana_nome): ?>
                            <div class="mapa-dia-semana"><?= $dia_semana_nome ?></div>
                        <?php endforeach; ?>

                        <?php for ($i = 0; $i < ($primeiro_dia_semana_mapa - 1); $i++): ?>
                            <div class="mapa-dia mapa-dia-vazio"></div>
                        <?php endfor; ?>

                        <?php for ($dia = 1; $dia <= $dias_no_mes_mapa; $dia++):
                            $data_str_mapa = $mes_mapa . '-' . str_pad($dia, 2, '0', STR_PAD_LEFT);
                            $info_dia = $mapa_dias[$data_str_mapa] ?? null;
                        ?>
                            <?php if ($info_dia): ?>
                                <?php
                                    $tooltip_linhas = [];
                                    foreach ($info_dia['colaboradores'] as $colab) {
                                        $tooltip_linhas[] = $colab['nome'] . ': ' . formatHoras($colab['horas']) . ' | Mão de obra ' . formatNumberToPT($colab['valor_mao_obra']) . ' € | Refeição ' . formatNumberToPT($colab['valor_refeicao']) . ' € | Deslocação ' . formatNumberToPT($colab['valor_deslocacao']) . ' €';
                                    }
                                    // Nº de viaturas: cada colaborador "sozinho" é uma viatura à parte; os "acompanhados"
                                    // desse dia (1, 2 ou 3 colaboradores) partilham uma única viatura.
                                    $n_viaturas_dia = $info_dia['viaturas_solo'] + ($info_dia['tem_viatura_acompanhada'] ? 1 : 0);
                                    if ($n_viaturas_dia > 0) {
                                        $tooltip_linhas[] = '';
                                        $tooltip_linhas[] = 'Viaturas: ' . $n_viaturas_dia;
                                    }
                                    $tooltip_texto = implode("\n", $tooltip_linhas);
                                    $total_dia_valor = $info_dia['valor_mao_obra'] + $info_dia['valor_refeicoes'] + $info_dia['valor_deslocacoes'];
                                ?>
                                <div class="mapa-dia mapa-dia-com-dados" title="<?= htmlspecialchars($tooltip_texto) ?>">
                                    <span class="mapa-dia-numero"><?= $dia ?></span>
                                    <span class="mapa-dia-colaboradores">
                                        <i class="fa-solid fa-user"></i> <?= count($info_dia['colaboradores']) ?>
                                        <?php if ($n_viaturas_dia > 0): ?>
                                            <i class="fa-solid fa-car-side" style="margin-left:6px;"></i> <?= $n_viaturas_dia ?>
                                        <?php endif; ?>
                                    </span>
                                    <span class="mapa-dia-horas"><?= formatHoras($info_dia['horas_normais']) ?></span>
                                    <span class="mapa-dia-valor"><?= formatNumberToPT($total_dia_valor) ?> €</span>
                                </div>
                            <?php else: ?>
                                <div class="mapa-dia">
                                    <span class="mapa-dia-numero"><?= $dia ?></span>
                                </div>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php
                            $celulas_preenchidas_mapa = ($primeiro_dia_semana_mapa - 1) + $dias_no_mes_mapa;
                            $celulas_finais_mapa = (7 - ($celulas_preenchidas_mapa % 7)) % 7;
                        ?>
                        <?php for ($i = 0; $i < $celulas_finais_mapa; $i++): ?>
                            <div class="mapa-dia mapa-dia-vazio"></div>
                        <?php endfor; ?>
                    </div>
                <?php endif; ?>
            </div>

        <?php endif; ?>

        <?php if (!$obra_selecionada): ?>
            <?php
                $h_tot = ['adj' => 0, 'aut' => 0, 'desp' => 0, 'res' => 0];
                foreach ($historico as $h) { $h_tot['adj'] += (float)$h['adjudicado']; $h_tot['aut'] += (float)$h['autos']; $h_tot['desp'] += $h['despesas']; if ($h['autos'] !== null) $h_tot['res'] += $h['autos'] - $h['despesas']; }
            ?>
            <div class="historial" id="servicos" style="scroll-margin-top: 90px;">
                <h2 style="flex-wrap:wrap;"><i class="fa-solid fa-screwdriver-wrench" style="color:#b32a2a;"></i> Serviços
                    <span class="srv-periodos">
                        <?php foreach ($srv_periodos as $k_p => $l_p): ?>
                            <a href="gestao.php?srv_periodo=<?= $k_p ?>#servicos" class="<?= $k_p === $srv_periodo ? 'ativo' : '' ?>"><?= htmlspecialchars($l_p) ?></a>
                        <?php endforeach; ?>
                    </span>
                </h2>
                <?php if ($erro_servicos): ?>
                    <p class="h-vazio">Não foi possível carregar os serviços. Avise o administrador.</p>
                <?php else: ?>
                    <div class="srv-kpis">
                        <div><span>Serviços</span><strong><?= $srv_resumo['n'] ?></strong><?php if ($srv_resumo['remoto']): ?><small><?= $srv_resumo['remoto'] ?> remoto(s)</small><?php endif; ?></div>
                        <div><span>Por faturar</span><strong style="color:#b32a2a;"><?= $srv_resumo['realizado'] ?></strong></div>
                        <div><span>Faturados</span><strong style="color:#27ae60;"><?= $srv_resumo['faturado'] ?></strong></div>
                        <div><span>Garantia</span><strong style="color:#e67e22;"><?= $srv_resumo['garantia'] ?></strong></div>
                        <div><span>Horas</span><strong><?= formatHoras($srv_resumo['horas']) ?></strong></div>
                        <div><span>Custo total</span><strong style="color:#c0392b;"><?= formatNumberToPT($srv_resumo['custo']) ?> €</strong><small>dos quais materiais <?= formatNumberToPT($srv_resumo['materiais']) ?> €</small></div>
                        <div><span>Valor faturado (s/IVA)</span><strong style="color:#27ae60;"><?= formatNumberToPT($srv_resumo['valor_faturado']) ?> €</strong><?php if ($srv_resumo['fat_sem_valor']): ?><small style="color:#e67e22;"><?= $srv_resumo['fat_sem_valor'] ?> faturado(s) sem valor</small><?php endif; ?></div>
                        <?php $srv_res = $srv_resumo['valor_faturado'] - $srv_resumo['custo_faturados']; ?>
                        <div><span>Resultado (faturados)</span><strong style="color:<?= $srv_res >= 0 ? '#27ae60' : '#c0392b' ?>;"><?= formatNumberToPT($srv_res) ?> €</strong><small>faturado − custo desses serviços</small></div>
                    </div>

                    <?php if ($srv_por_cliente): ?>
                    <h3 class="srv-sub">Por cliente (<?= htmlspecialchars(mb_strtolower($srv_periodos[$srv_periodo])) ?>)</h3>
                    <div class="h-tabela"><table>
                        <thead><tr><th>Cliente</th><th class="num">Serviços</th><th class="num">Por faturar</th><th class="num">Horas</th><th class="num">Custo</th><th class="num">Faturado</th><th class="num">Resultado</th></tr></thead>
                        <tbody>
                        <?php foreach ($srv_por_cliente as $nc => $pc): ?>
                            <tr><td data-label="Cliente"><strong><?= htmlspecialchars($nc) ?></strong></td>
                                <td data-label="Serviços" class="num"><?= $pc['n'] ?></td>
                                <td data-label="Por faturar" class="num"><?= $pc['por_faturar'] ? '<strong style="color:#b32a2a;">' . $pc['por_faturar'] . '</strong>' : '<span class="h-nd">0</span>' ?></td>
                                <td data-label="Horas" class="num"><?= formatHoras($pc['horas']) ?></td>
                                <td data-label="Custo" class="num"><?= formatNumberToPT($pc['custo']) ?> €</td>
                                <td data-label="Faturado" class="num"><?= $pc['faturado'] ? formatNumberToPT($pc['faturado']) . ' €' : '<span class="h-nd">—</span>' ?></td>
                                <td data-label="Resultado" class="num"><?php if ($pc['resultado'] === null): ?><span class="h-nd">—</span><?php else: ?><strong style="color:<?= $pc['resultado'] >= 0 ? '#27ae60' : '#c0392b' ?>;"><?= formatNumberToPT($pc['resultado']) ?> €</strong><?php endif; ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                    <?php else: ?>
                        <p class="h-vazio">Sem serviços neste período.</p>
                    <?php endif; ?>

                    <h3 class="srv-sub" style="color:#b32a2a;"><i class="fa-solid fa-file-invoice-dollar"></i> Serviços por faturar (todas as datas) · <?= count($srv_por_faturar) ?></h3>
                    <?php if (!$srv_por_faturar): ?>
                        <p class="h-vazio">Não há serviços por faturar.</p>
                    <?php else: ?>
                    <div class="h-tabela"><table>
                        <thead><tr><th>Data</th><th>Cliente</th><th>Técnico(s)</th><th>Trabalho</th><th class="num">Horas</th><th class="num">Custo</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($srv_por_faturar as $sf): $dias = (int)floor((time() - strtotime($sf['data_servico'])) / 86400); ?>
                            <tr class="srv-linha" onclick="location.href='servico_form.php?id=<?= (int)$sf['id'] ?>'">
                                <td data-label="Data"><?= date('d/m/Y', strtotime($sf['data_servico'])) ?><?php if ($dias > 30): ?> <small style="color:#b32a2a; font-weight:700;" title="Há mais de 30 dias por faturar">há <?= $dias ?> dias</small><?php endif; ?></td>
                                <td data-label="Cliente"><strong><?= htmlspecialchars($sf['cliente_nome'] ?: 'Sem cliente') ?></strong></td>
                                <td data-label="Técnico(s)"><?= htmlspecialchars(trim(($sf['colab1_nome'] ?? '') . (!empty($sf['colab2_nome']) ? ' + ' . $sf['colab2_nome'] : '')) ?: '—') ?></td>
                                <td data-label="Trabalho"><span class="srv-trab"><?= htmlspecialchars($sf['trabalho_realizado'] ?? '') ?></span></td>
                                <td data-label="Horas" class="num"><?= formatHoras($sf['_horas']) ?></td>
                                <td data-label="Custo" class="num"><?= formatNumberToPT($sf['_custo']) ?> €</td>
                                <td class="h-ir"><a href="servico_form.php?id=<?= (int)$sf['id'] ?>" title="Abrir serviço"><i class="fa-solid fa-chevron-right"></i></a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                    <?php endif; ?>
                    <p class="h-nota">Custo = horas × €/h de cada técnico + refeições + materiais (qtd × €/un. sem IVA). Resultado = valor faturado (sem IVA) − custo, só nos serviços faturados com o valor preenchido. <a href="servicos.php">Abrir a lista de serviços</a>.</p>
                <?php endif; ?>
            </div>
            <style>
                .srv-periodos { margin-left: auto; display: flex; gap: 6px; flex-wrap: wrap; }
                .srv-periodos a { font-size: 12px; font-weight: 600; text-decoration: none; color: #576574; border: 1px solid #dcdde1; border-radius: 16px; padding: 5px 12px; background: #fff; }
                .srv-periodos a.ativo { background: #fdf2f2; color: #b32a2a; border-color: #b32a2a; }
                .srv-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 10px; margin-bottom: 18px; }
                .srv-kpis div { background: #f8f9fa; border: 1px solid #eef0f3; border-radius: 10px; padding: 12px; display: flex; flex-direction: column; gap: 4px; }
                .srv-kpis span { font-size: 11px; font-weight: 700; color: #7f8c8d; text-transform: uppercase; }
                .srv-kpis strong { font-size: 20px; color: #2c3e50; }
                .srv-kpis small { font-size: 11px; color: #95a5a6; }
                .srv-sub { font-size: 13px; color: #2c3e50; margin: 18px 0 10px; text-transform: uppercase; }
                .srv-trab { display: inline-block; max-width: 280px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; vertical-align: bottom; }
                @media (max-width: 768px) { .srv-periodos { margin-left: 0; width: 100%; } .srv-trab { max-width: 180px; } }
            </style>

            <div class="historial" id="historial" style="scroll-margin-top: 90px;">
                <h2><i class="fa-solid fa-box-archive"></i> Historial de obras encerradas <span class="h-n"><?= count($historico) ?></span></h2>
                <?php if (!empty($erro_historico)): ?>
                    <p class="h-vazio">Não foi possível carregar o historial. Avise o administrador.</p>
                <?php elseif (!$historico): ?>
                    <p class="h-vazio">Ainda não há obras encerradas (estado «Concluída»).</p>
                <?php else: ?>
                    <div class="barra-h">
                        <div class="pesq"><i class="fa-solid fa-magnifying-glass"></i><input type="search" id="pesq_hist" placeholder="Pesquisar nº, cliente ou obra…" autocomplete="off"></div>
                        <span class="conta-h" id="conta_hist"></span>
                    </div>
                    <div class="h-tabela">
                    <table>
                        <thead><tr>
                            <th>Nº</th><th>Cliente</th><th>Obra</th><th>Último registo</th>
                            <th class="num">Adjudicado</th><th class="num">Autos</th><th class="num">Despesas</th><th class="num">Resultado</th><th></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($historico as $h):
                            $res = $h['autos'] !== null ? $h['autos'] - $h['despesas'] : null;
                            $pesq = implode(' ', [$h['referencia_obra'], $h['nome_cliente'], $h['nome'], $h['estado']]);
                        ?>
                            <tr data-pesq="<?= htmlspecialchars($pesq) ?>" onclick="location.href='gestao.php?id_obra=<?= (int)$h['id'] ?>'">
                                <td data-label="Nº"><span class="h-ref"><?= htmlspecialchars($h['referencia_obra'] ?: '—') ?></span></td>
                                <td data-label="Cliente"><?= htmlspecialchars($h['nome_cliente'] ?: 'Sem cliente') ?></td>
                                <td data-label="Obra"><strong><?= htmlspecialchars($h['nome']) ?></strong><?php if (!preg_match('/conclu/i', (string)$h['estado'])): ?> <small class="h-est"><?= htmlspecialchars($h['estado']) ?></small><?php endif; ?></td>
                                <td data-label="Último registo"><?= $h['ultimo'] ? date('d/m/Y', strtotime($h['ultimo'])) : '—' ?></td>
                                <td data-label="Adjudicado" class="num"><?= $h['adjudicado'] !== null ? formatNumberToPT($h['adjudicado']) . ' €' : '<span class="h-nd">—</span>' ?></td>
                                <td data-label="Autos" class="num"><?= $h['autos'] !== null ? formatNumberToPT($h['autos']) . ' €' : '<span class="h-nd">—</span>' ?></td>
                                <td data-label="Despesas" class="num" style="color:#c0392b;"><?= formatNumberToPT($h['despesas']) ?> €</td>
                                <td data-label="Resultado" class="num"><?php if ($res === null): ?><span class="h-nd" title="Sem autos de medição">sem autos</span><?php else: ?><strong style="color:<?= $res >= 0 ? '#27ae60' : '#c0392b' ?>;"><?= formatNumberToPT($res) ?> €</strong><?php endif; ?></td>
                                <td class="h-ir"><a href="gestao.php?id_obra=<?= (int)$h['id'] ?>" title="Abrir análise da obra"><i class="fa-solid fa-chevron-right"></i></a></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr id="hist_vazio" style="display:none;"><td colspan="9" class="h-vazio">Nenhuma obra encontrada.</td></tr>
                        </tbody>
                        <tfoot><tr>
                            <td colspan="4" data-label="">Total (<?= count($historico) ?> obras)</td>
                            <td class="num" data-label="Adjudicado"><?= formatNumberToPT($h_tot['adj']) ?> €</td>
                            <td class="num" data-label="Autos"><?= formatNumberToPT($h_tot['aut']) ?> €</td>
                            <td class="num" data-label="Despesas"><?= formatNumberToPT($h_tot['desp']) ?> €</td>
                            <td class="num" data-label="Resultado"><strong style="color:<?= $h_tot['res'] >= 0 ? '#27ae60' : '#c0392b' ?>;"><?= formatNumberToPT($h_tot['res']) ?> €</strong></td>
                            <td></td>
                        </tr></tfoot>
                    </table>
                    </div>
                    <p class="h-nota">Resultado = valor do último auto de medição − despesas (refeições, horas normais, deslocações, despesas manuais e visitas), como na análise de cada obra; o resultado total só soma as obras com autos. Toque numa obra para ver o detalhe.</p>
                <?php endif; ?>
            </div>
            <style>
                .historial { margin-top: 30px; background: #fff; border: 1px solid #e1e5ea; border-radius: 12px; padding: 20px; }
                .historial h2 { margin: 0 0 15px; font-size: 16px; color: #2c3e50; display: flex; align-items: center; gap: 8px; }
                .historial h2 i { color: #7f8c8d; }
                .h-n { background: #f1f2f6; color: #576574; border-radius: 10px; padding: 2px 9px; font-size: 12px; }
                .barra-h { display: flex; gap: 10px; align-items: center; margin-bottom: 12px; flex-wrap: wrap; }
                .barra-h .pesq { flex: 1; min-width: 220px; position: relative; }
                .barra-h .pesq i { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #95a5a6; }
                .barra-h input { width: 100%; padding: 11px 14px 11px 40px; border: 1px solid #dcdde1; border-radius: 8px; font-size: 14px; outline: none; font-family: inherit; }
                .conta-h { font-size: 12px; color: #95a5a6; }
                .h-tabela { overflow-x: auto; }
                .historial table { width: 100%; border-collapse: collapse; }
                .historial th { text-align: left; font-size: 11px; text-transform: uppercase; color: #576574; background: #f8f9fa; padding: 10px 12px; border-bottom: 2px solid #e1e5ea; white-space: nowrap; }
                .historial td { padding: 10px 12px; border-bottom: 1px solid #f1f2f6; font-size: 13px; color: #2c3e50; }
                .historial tbody tr[data-pesq], .historial tbody tr.srv-linha { cursor: pointer; }
                .historial tbody tr[data-pesq]:hover, .historial tbody tr.srv-linha:hover { background: #fafbfc; }
                .historial .num { text-align: right; white-space: nowrap; }
                .historial tfoot td { font-weight: 700; background: #f8f9fa; border-top: 2px solid #e1e5ea; }
                .h-ref { background: #f1f2f6; border-radius: 6px; padding: 3px 8px; font-weight: 700; font-size: 12px; }
                .h-est { color: #95a5a6; }
                .h-nd { color: #bdc3c7; font-style: italic; }
                .h-ir a { color: #95a5a6; }
                .h-vazio { text-align: center; color: #7f8c8d; padding: 25px; margin: 0; }
                .h-nota { font-size: 11px; color: #95a5a6; margin: 10px 0 0; }
                @media (max-width: 768px) {
                    .historial { padding: 14px; }
                    .historial table, .historial tbody, .historial tfoot, .historial tr, .historial td { display: block; width: 100%; }
                    .historial thead { display: none; }
                    .historial tbody tr, .historial tfoot tr { border: 1px solid #e1e5ea; border-radius: 10px; margin-bottom: 10px; padding: 6px 0; }
                    .historial td { border: none; padding: 5px 12px; display: flex; justify-content: space-between; gap: 10px; text-align: right; }
                    .historial td::before { content: attr(data-label); font-size: 11px; font-weight: 700; color: #576574; text-transform: uppercase; text-align: left; }
                    .historial td.h-ir { display: none; }
                    .historial tfoot td:last-child { display: none; }
                    .historial tfoot td:first-child { justify-content: flex-start; }
                    #hist_vazio td { justify-content: center; }
                    #hist_vazio td::before { content: none; }
                }
            </style>
            <script>
            (function () {
                const inp = document.getElementById('pesq_hist'); if (!inp) return;
                const norm = t => String(t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
                const linhas = [...document.querySelectorAll('.historial tr[data-pesq]')];
                const conta = document.getElementById('conta_hist'), vazio = document.getElementById('hist_vazio');
                function filtrar() {
                    const termos = norm(inp.value).split(/\s+/).filter(Boolean); let n = 0;
                    linhas.forEach(tr => { const ok = termos.every(t => norm(tr.dataset.pesq).includes(t)); tr.style.display = ok ? '' : 'none'; if (ok) n++; });
                    vazio.style.display = n ? 'none' : '';
                    conta.textContent = n + (n === 1 ? ' obra' : ' obras');
                }
                inp.addEventListener('input', filtrar); filtrar();
            })();
            </script>
        <?php endif; ?>

    </div>

    <script>
        function adaptarFormularioDespesa() {
            const tipo = document.getElementById('tipo_despesa_gestao').value;
            const lblDesc = document.getElementById('lbl_descricao_gestao');
            const inpDesc = document.getElementById('input_descricao_gestao');
            const boxQtd = document.getElementById('box_quantidade_gestao');
            const lblQtd = document.getElementById('lbl_quantidade_gestao');

            boxQtd.style.display = 'none';
            inpDesc.required = true;

            if (tipo === 'Material') {
                lblDesc.innerText = 'Fornecedor / Loja *';
                inpDesc.placeholder = 'Ex: Leroy Merlin';
            } else if (tipo.includes('Mão de Obra')) {
                lblDesc.innerText = 'Descrição (Opcional)';
                inpDesc.placeholder = 'Ex: Trabalhos extra...';
                inpDesc.required = false;
                boxQtd.style.display = 'flex';
                lblQtd.innerText = 'Horas';
            } else if (tipo === 'Deslocação') {
                lblDesc.innerText = 'Origem - Destino *';
                inpDesc.placeholder = 'Ex: Sede - Obra';
                boxQtd.style.display = 'flex';
                lblQtd.innerText = 'KM';
            } else if (tipo === 'Refeição') {
                lblDesc.innerText = 'Restaurante / Colaborador *';
                inpDesc.placeholder = 'Ex: Restaurante O Manuel';
            } else {
                lblDesc.innerText = 'Descrição da Despesa *';
                inpDesc.placeholder = 'Ex: Portagens';
            }
        }

        // MODO EDIÇÃO da despesa manual
        function editarDespesaGestao(d) {
            document.getElementById('id_despesa_edit_gestao').value = d.id;
            document.getElementById('tipo_despesa_gestao').value = d.tipo_despesa;
            document.getElementById('data_despesa_gestao').value = d.data_despesa;
            document.getElementById('input_descricao_gestao').value = d.descricao;
            document.getElementById('input_quantidade_gestao').value = d.quantidade > 0 ? parseFloat(d.quantidade).toString().replace('.', ',') : '';
            document.getElementById('input_valor_gestao').value = parseFloat(d.valor).toString().replace('.', ',');

            adaptarFormularioDespesa();

            document.getElementById('form_despesa_title').innerHTML = '<i class="fa-solid fa-pen-to-square"></i> Editar Despesa Manual';
            document.getElementById('btn_submit_despesa_gestao').innerHTML = '<i class="fa-solid fa-floppy-disk"></i> Atualizar';
            document.getElementById('add_despesa_flag_gestao').name = 'edit_despesa';
            document.getElementById('btn_cancel_edit_gestao').style.display = 'inline-flex';

            window.scrollTo({ top: document.getElementById('form_despesa_card').offsetTop - 80, behavior: 'smooth' });
        }

        function cancelarEdicaoDespesa() {
            document.getElementById('id_despesa_edit_gestao').value = '';
            document.getElementById('tipo_despesa_gestao').value = 'Material';
            document.getElementById('data_despesa_gestao').value = '<?= date('Y-m-d') ?>';
            document.getElementById('input_descricao_gestao').value = '';
            document.getElementById('input_quantidade_gestao').value = '';
            document.getElementById('input_valor_gestao').value = '';

            adaptarFormularioDespesa();

            document.getElementById('form_despesa_title').innerHTML = '<i class="fa-solid fa-plus-circle"></i> Registar Nova Despesa Manual';
            document.getElementById('btn_submit_despesa_gestao').innerHTML = '<i class="fa-solid fa-check"></i> Adicionar';
            document.getElementById('add_despesa_flag_gestao').name = 'add_despesa';
            document.getElementById('btn_cancel_edit_gestao').style.display = 'none';
        }

        // Apagar despesa manual: pede a password de segurança (verificada no servidor)
        function abrirApagarDespesa(id) {
            document.getElementById('apagar_despesa_id_input').value = id;
            const m = document.getElementById('modalApagarDespesa');
            m.querySelector('input[type=password]').value = '';
            m.classList.add('show');
            m.querySelector('input[type=password]').focus();
        }

        // Menu do utilizador (toque em ecrãs táteis)
        (function () {
            const menu = document.querySelector('.user-menu'); if (!menu) return;
            menu.querySelector('.user-btn').addEventListener('click', e => { e.stopPropagation(); menu.classList.toggle('aberto'); });
            document.addEventListener('click', () => menu.classList.remove('aberto'));
        })();

        function toggleGroup(id) {
            const details = document.getElementById('details-' + id);
            const icon = document.getElementById('icon-' + id).querySelector('i');

            if (details.style.display === 'none' || details.style.display === '') {
                details.style.display = 'table-row-group';
                icon.classList.replace('fa-plus', 'fa-minus');
            } else {
                details.style.display = 'none';
                icon.classList.replace('fa-minus', 'fa-plus');
            }
        }
    </script>

    <div class="modal-pw" id="modalApagarDespesa">
        <div class="box">
            <h3 style="margin-top:0; color:#c0392b;"><i class="fa-solid fa-trash-can"></i> Apagar despesa</h3>
            <p style="color:#576574; margin:0;">A despesa sai do resultado da obra (fica uma cópia no arquivo). Introduza a password de segurança:</p>
            <form method="POST" action="gestao.php?id_obra=<?= (int)$obra_selecionada ?>"><?php /* REGRA DE OURO 7 */ ?><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(gerar_csrf_token()) ?>">
                <input type="hidden" name="apagar_despesa_id" id="apagar_despesa_id_input">
                <input type="password" name="pass_seguranca" placeholder="Password de segurança" required autocomplete="off">
                <div style="display:flex; gap:10px;">
                    <button type="button" class="btn-secondary" style="flex:1; justify-content:center; display:inline-flex;" onclick="document.getElementById('modalApagarDespesa').classList.remove('show')">Cancelar</button>
                    <button type="submit" class="btn-add-despesa" style="flex:1; justify-content:center; background:#c0392b;">Apagar</button>
                </div>
            </form>
        </div>
    </div>
</body>
</html>