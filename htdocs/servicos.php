<?php
session_start();
require_once 'db.php';
require_once 'obra_rotulo_comum.php';   // obras nas listas: nº | cliente | obra (com pesquisa)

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
if (!function_exists('gerar_csrf_token')) {
    function gerar_csrf_token() { if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); return $_SESSION['csrf_token']; }
    function validar_csrf_token($t) { return !empty($_SESSION['csrf_token']) && !empty($t) && hash_equals($_SESSION['csrf_token'], (string)$t); }
}
require_once 'servicos_comum.php';
require_once 'relatorios_comum.php';
servicosMigrar($pdo);

$perfil_user = $_SESSION['perfil'] ?? '';
$user_id_atual = $_SESSION['user_id'];
$is_admin = in_array($perfil_user, ['admin', 'administrativo']);

// REGRA DE OURO 2: Acesso Restrito pela Matriz (Proteção de URL direta)
$stmt_perm = $pdo->prepare("SELECT modulo FROM permissoes WHERE grupo = :perfil AND pode_aceder = 1");
$stmt_perm->execute(['perfil' => $perfil_user]);
$meus_acessos = $stmt_perm->fetchAll(PDO::FETCH_COLUMN);

if (!$is_admin && !in_array('servicos', $meus_acessos)) {
    header("Location: index.php?erro=sem_permissao");
    exit;
}

// REGRA DE OURO 3: Obter apenas o primeiro nome para o Menu
$nome_completo = $_SESSION['nome'] ?? 'Utilizador';
$primeiro_nome = explode(' ', trim($nome_completo))[0];

$mensagem = '';
$tipo_mensagem = '';

if (isset($_GET['editado'])) {
    $mensagem = "Operação realizada com sucesso!";
    $tipo_mensagem = "sucesso";
}

// LÓGICA DE APAGAR REGISTO COM PASSWORD DE SEGURANÇA
// REGRA DE OURO 7: token CSRF; nunca perder dados: cópia em servicos_arquivo (as fotos ficam em imagens/)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apagar_id']) && !validar_csrf_token($_POST['csrf_token'] ?? '')) {
    $mensagem = "A sessão expirou ou o pedido não é válido. Atualize a página e tente de novo.";
    $tipo_mensagem = "erro";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apagar_id'])) {
    $id_apagar = (int)filter_input(INPUT_POST, 'apagar_id', FILTER_VALIDATE_INT);
    $pass_introduzida = (string)($_POST['pass_seguranca'] ?? '');

    $stmt_pass = $pdo->prepare("SELECT valor FROM configuracoes WHERE chave = 'password_apagar' LIMIT 1");
    $stmt_pass->execute();
    $pass_config = (string)$stmt_pass->fetchColumn();

    if ($pass_introduzida !== '' && $pass_config !== '' && hash_equals($pass_config, $pass_introduzida)) {
        try {
            servicosCriarArquivo($pdo);
            $pdo->beginTransaction();
            if (!servicosArquivar($pdo, $id_apagar, 'apagado')) throw new Exception('O serviço já não existe.');
            $stmt_del = $pdo->prepare("DELETE FROM servicos WHERE id = ?");
            $stmt_del->execute([$id_apagar]);
            $pdo->commit();
            registrarLog($pdo, "Apagou Serviço #$id_apagar (cópia em servicos_arquivo)", "Serviços");
            $mensagem = "Serviço apagado. Fica guardada uma cópia no arquivo.";
            $tipo_mensagem = "sucesso";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $mensagem = "Erro ao apagar serviço.";
            $tipo_mensagem = "erro";
        }
    } else {
        $mensagem = "Password de segurança incorreta!";
        $tipo_mensagem = "erro";
    }
}

// PASSAR UM SERVIÇO A RELATÓRIO DE OBRA (quando o colaborador registou como serviço por engano)
// Só admin / administrativo, com a password de segurança. Cria um relatório por colaborador na obra escolhida,
// recalcula as despesas da obra nesse dia e retira o serviço, que fica copiado em servicos_arquivo (com as fotos).
// Pode passar vários serviços de uma vez (todos para a mesma obra).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['converter_ids'])) {
    $ids_conv = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$_POST['converter_ids'])))));
    $id_obra_conv = (int)filter_input(INPUT_POST, 'converter_obra', FILTER_VALIDATE_INT);
    $st_pass = $pdo->prepare("SELECT valor FROM configuracoes WHERE chave = 'password_apagar' LIMIT 1");
    $st_pass->execute();
    $pass_config = (string)$st_pass->fetchColumn();
    $pass = (string)($_POST['pass_seguranca'] ?? '');
    $st_o = $pdo->prepare("SELECT id, nome, referencia_obra FROM obras WHERE id = ?"); $st_o->execute([$id_obra_conv]);
    $obra_conv = $st_o->fetch(PDO::FETCH_ASSOC);

    if (!validar_csrf_token($_POST['csrf_token'] ?? '')) {
        $mensagem = "A sessão expirou ou o pedido não é válido. Atualize a página e tente de novo."; $tipo_mensagem = "erro";
    } elseif (!$is_admin) {
        $mensagem = "Só um administrador pode passar serviços a relatórios de obra."; $tipo_mensagem = "erro";
    } elseif ($pass === '' || $pass_config === '' || !hash_equals($pass_config, $pass)) {
        $mensagem = "Password de segurança incorreta. Nada foi alterado."; $tipo_mensagem = "erro";
    } elseif (!$ids_conv) {
        $mensagem = "Escolha pelo menos um serviço."; $tipo_mensagem = "erro";
    } elseif (!$obra_conv) {
        $mensagem = "Escolha a obra."; $tipo_mensagem = "erro";
    } else {
        try {
            servicosCriarArquivo($pdo);
            $pdo->beginTransaction();
            $st_s = $pdo->prepare("SELECT * FROM servicos WHERE id = ?");
            $ins = $pdo->prepare("INSERT INTO relatorios_obra (id_obra, data_relatorio, colaborador_1, h1_entrada, h1_saida, h2_entrada, h2_saida, total_horas, trabalho_realizado, materiais, faturas, custo_refeicao_1, trabalho_extra, foi_sozinho) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,?)");
            $feitos = []; $saltados = []; $ids_rel = []; $datas = []; $validos = []; $n_carrinha = 0;
            foreach ($ids_conv as $id_conv) {
                $st_s->execute([$id_conv]);
                $srv = $st_s->fetch(PDO::FETCH_ASSOC);
                if (!$srv) { $saltados[] = "#$id_conv (já não existe)"; continue; }
                if (!empty($srv['faturado'])) { $saltados[] = "#$id_conv (já faturado)"; continue; }
                $colabs = [];
                if (!empty($srv['colaborador_1'])) $colabs[] = [(int)$srv['colaborador_1'], $srv['custo_refeicao_1'] ?? null];
                if (!empty($srv['colaborador_2'])) $colabs[] = [(int)$srv['colaborador_2'], $srv['custo_refeicao_2'] ?? null];
                if (!$colabs) { $saltados[] = "#$id_conv (sem colaborador)"; continue; }
                $validos[$id_conv] = [$srv, $colabs];
            }
            // Mesma carrinha (automático): serviços do mesmo dia com horários que se sobrepõem,
            // entre si ou com relatórios que já existem nessa obra e nesse dia, contam como uma só viagem.
            $st_rel_dia = $pdo->prepare("SELECT h1_entrada, h1_saida, h2_entrada, h2_saida FROM relatorios_obra WHERE id_obra = ? AND data_relatorio = ?");
            foreach ($validos as $id_conv => [$srv, $colabs]) {
                $partilhou = count($colabs) > 1;
                foreach ($validos as $id_out => [$outro, $c2]) {
                    if ($id_out !== $id_conv && $outro['data_servico'] === $srv['data_servico'] && relatoriosHorarioCoincide($srv, $outro)) { $partilhou = true; break; }
                }
                if (!$partilhou) {
                    $st_rel_dia->execute([$id_obra_conv, $srv['data_servico']]);
                    foreach ($st_rel_dia->fetchAll(PDO::FETCH_ASSOC) as $r) if (relatoriosHorarioCoincide($srv, $r)) { $partilhou = true; break; }
                }
                if ($partilhou && count($colabs) === 1) $n_carrinha++;
                $validos[$id_conv][2] = $partilhou ? 0 : 1;
            }
            foreach ($validos as $id_conv => [$srv, $colabs, $foi_sozinho]) {

                servicosArquivar($pdo, $id_conv, 'passou_a_relatorio');
                $total_horas = relatoriosTotalHoras($srv['h1_entrada'], $srv['h1_saida'], $srv['h2_entrada'], $srv['h2_saida']);
                $trabalho = trim((string)$srv['trabalho_realizado']) . "\n(Registado inicialmente como serviço n.º $id_conv.)";
                foreach ($colabs as $i => [$colab, $refeicao]) {
                    $ins->execute([$id_obra_conv, $srv['data_servico'], $colab, $srv['h1_entrada'] ?: null, $srv['h1_saida'] ?: null, $srv['h2_entrada'] ?: null, $srv['h2_saida'] ?: null,
                        $total_horas, $trabalho,
                        $i === 0 ? ($srv['materiais'] ?: '[]') : '[]',      // material e faturas só no relatório do 1.º colaborador (não duplicar)
                        $i === 0 ? ($srv['faturas'] ?: '[]') : '[]',
                        ($refeicao !== null && $refeicao !== '' && (float)$refeicao > 0) ? $refeicao : null, $foi_sozinho]);
                    $ids_rel[] = (int)$pdo->lastInsertId();
                }
                $datas[$srv['data_servico']] = true;
                $pdo->prepare("DELETE FROM servicos WHERE id = ?")->execute([$id_conv]);
                $feitos[] = $id_conv;
            }
            foreach (array_keys($datas) as $d) relatoriosRecalcularDespesas($pdo, $id_obra_conv, $d);
            $pdo->commit();
            if ($feitos) {
                registrarLog($pdo, "Passou o(s) Serviço(s) #" . implode(', #', $feitos) . " a Relatório(s) de Obra #" . implode(', #', $ids_rel) . " (obra {$obra_conv['referencia_obra']}); cópia em servicos_arquivo", "Serviços");
                $mensagem = count($feitos) . " serviço(s) passaram a relatório de obra («{$obra_conv['nome']}»): " . count($ids_rel) . " relatório(s) criado(s). Os serviços ficam copiados no arquivo."
                          . ($n_carrinha ? " $n_carrinha com horário coincidente: contados na mesma carrinha (km divididos)." : "")
                          . ($saltados ? " Não passaram: " . implode(', ', $saltados) . "." : "");
                $tipo_mensagem = "sucesso";
            } else {
                $mensagem = "Nenhum serviço passou a relatório: " . implode(', ', $saltados) . "."; $tipo_mensagem = "erro";
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('servicos.php (converter): ' . $e->getMessage());
            $mensagem = "Não foi possível passar os serviços a relatório. Nada foi alterado."; $tipo_mensagem = "erro";
        }
    }
}

// Obras para a escolha (as do cliente do serviço aparecem primeiro)
$obras_conv = $is_admin ? $pdo->query("SELECT o.id, o.nome, o.referencia_obra, o.id_cliente, o.estado, c.nome AS cliente_nome FROM obras o LEFT JOIN clientes c ON c.id = o.id_cliente ORDER BY (o.estado = 'Concluída'), c.nome, o.nome")->fetchAll(PDO::FETCH_ASSOC) : [];

// GERAR LISTA DE MESES (Atual + 12 anteriores)
$meses_nomes = [1=>'Janeiro', 2=>'Fevereiro', 3=>'Março', 4=>'Abril', 5=>'Maio', 6=>'Junho', 7=>'Julho', 8=>'Agosto', 9=>'Setembro', 10=>'Outubro', 11=>'Novembro', 12=>'Dezembro'];
$lista_meses = [];
for ($i = 0; $i <= 12; $i++) {
    $time = strtotime("-$i months", strtotime(date('Y-m-01')));
    $val = date('Y-m', $time);
    $label = $meses_nomes[(int)date('m', $time)] . ' ' . date('Y', $time);
    $lista_meses[$val] = $label;
}

// FILTRAGEM INTELIGENTE
$mes_selecionado = $_GET['mes_filtro'] ?? date('Y-m'); // Mês atual por defeito
$params = [];
$where = "1=1";

if ($mes_selecionado !== 'todos') {
    $data_inicio_sql = $mes_selecionado . '-01';
    $data_fim_sql = date('Y-m-t', strtotime($data_inicio_sql));
    
    $where .= " AND s.data_servico >= :data_inicio AND s.data_servico <= :data_fim";
    $params['data_inicio'] = $data_inicio_sql;
    $params['data_fim'] = $data_fim_sql;
}

// SE NÃO FOR ADMIN, MOSTRA SÓ OS SERVIÇOS ONDE PARTICIPOU
if (!$is_admin) {
    $where .= " AND (s.colaborador_1 = :user_id OR s.colaborador_2 = :user_id)";
    $params['user_id'] = $user_id_atual;
}

// BUSCAR SERVIÇOS
$sql = "SELECT s.id, s.id_cliente, s.data_servico, s.trabalho_realizado, s.em_garantia, s.faturado, s.fatura_num, s.assistencia_remota, s.fotos, 
               c.nome AS cliente_nome, u1.nome AS colab1_nome, u2.nome AS colab2_nome
        FROM servicos s 
        LEFT JOIN clientes c ON s.id_cliente = c.id 
        LEFT JOIN utilizadores u1 ON s.colaborador_1 = u1.id 
        LEFT JOIN utilizadores u2 ON s.colaborador_2 = u2.id
        WHERE $where
        ORDER BY s.data_servico DESC, s.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$todos_servicos = $stmt->fetchAll(PDO::FETCH_ASSOC);
// Todos juntos, por ordem alfabética do cliente (acentos tratados) e, dentro do cliente, do mais recente para o mais antigo
$coll = class_exists('Collator') ? new Collator('pt_PT') : null;
$sem_acentos = function ($t) { $t = trim((string)$t); $x = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t); return mb_strtolower($x !== false ? $x : $t); };
usort($todos_servicos, function ($a, $b) use ($coll, $sem_acentos) {
    $na = trim((string)($a['cliente_nome'] ?? '')); $nb = trim((string)($b['cliente_nome'] ?? ''));
    $c = $coll ? $coll->compare($na, $nb) : strcmp($sem_acentos($na), $sem_acentos($nb));
    if ($c !== 0) return $c;
    return [$b['data_servico'], (int)$b['id']] <=> [$a['data_servico'], (int)$a['id']];
});

$n_estado = ['realizado' => 0, 'faturado' => 0, 'garantia' => 0];
foreach ($todos_servicos as $s_c) $n_estado[servicoEstado($s_c)]++;
// SEPARAR POR CATEGORIAS
$srv_nao_faturados = [];
$srv_faturados = [];
$srv_garantia = [];

foreach ($todos_servicos as $s) {
    if ($s['em_garantia'] == 1) {
        $srv_garantia[] = $s;
    } elseif ($s['faturado'] == 1) {
        $srv_faturados[] = $s;
    } else {
        $srv_nao_faturados[] = $s;
    }
}

// Função auxiliar para renderizar a tabela
// Estado de cada serviço (uma só lista; a linha mostra o estado com etiqueta e cor)
function servicoEstado($s) {
    if (!empty($s['em_garantia'])) return 'garantia';
    if (!empty($s['faturado'])) return 'faturado';
    return 'realizado';
}

function renderizarTabela($servicos_lista) {
    global $is_admin;
    if (count($servicos_lista) === 0) return ''; 
    $ESTADOS = ['realizado' => ['Realizado', 'fa-screwdriver-wrench'], 'faturado' => ['Faturado', 'fa-file-invoice-dollar'], 'garantia' => ['Garantia', 'fa-shield-halved']];
    
    $html = "<div class='tabela-section'>";
    $html .= "<div class='card'><div class='table-responsive'><table>";
    $html .= "<thead><tr>
                <th class='col-pc' style='width: 100px;'>Data</th>
                <th>Cliente</th>
                <th style='width: 110px;'>Estado</th>
                <th class='col-colab'>Colaborador</th>
                <th class='col-pc'>Trabalho Realizado</th>
                <th class='col-pc' style='width: 130px;'>Info</th>
                <th style='width: 140px; text-align: center;'>Ações</th>
              </tr></thead><tbody>";
    
    foreach ($servicos_lista as $s) {
        $data_formatada = date('d/m/Y', strtotime($s['data_servico']));
        $cliente = htmlspecialchars($s['cliente_nome'] ?? 'Cliente Removido');
        
        $colab = htmlspecialchars($s['colab1_nome'] ?? 'N/D');
        if (!empty($s['colab2_nome'])) $colab .= "<br><span style='font-size:11px; color:#7f8c8d;'>" . htmlspecialchars($s['colab2_nome']) . "</span>";
        
        $trabalho = "<span class='truncate' title='" . htmlspecialchars($s['trabalho_realizado']) . "'>" . htmlspecialchars($s['trabalho_realizado']) . "</span>";
        
        $info = "<div class='badge-container'>";
        if (!empty($s['assistencia_remota'])) $info .= "<span class='badge badge-remoto'><i class='fa-solid fa-headset'></i> Remoto</span>";
        $n_fotos = count(servicosFotos($s));
        if ($n_fotos) $info .= "<span class='badge badge-fotos' title='Fotografias'><i class='fa-solid fa-camera'></i> " . $n_fotos . "</span>";
        if (!empty($s['em_garantia'])) $info .= "<span class='badge badge-garantia'><i class='fa-solid fa-shield-halved'></i> Garantia</span>";
        if (!empty($s['faturado'])) $info .= "<span class='badge badge-fatura'><i class='fa-solid fa-file-invoice-dollar'></i> " . htmlspecialchars($s['fatura_num'] ?: 'Faturado') . "</span>";
        if (empty($s['em_garantia']) && empty($s['faturado']) && empty($s['assistencia_remota']) && !$n_fotos) $info .= "<span style='color: #bdc3c7; font-size: 12px; font-style: italic;'>---</span>";
        $info .= "</div>";

        $acoes = "<div class='acoes' style='justify-content: center;'>
                    <button type='button' class='btn-print-action' title='Imprimir PDF' onclick='abrirModalImprimir({$s['id']})'><i class='fa-solid fa-print'></i></button>
                    <a href='servico_form.php?id={$s['id']}' class='btn-edit' title='Editar'><i class='fa-solid fa-pen-to-square'></i></a>
                    " . (($is_admin && empty($s['faturado'])) ? "<button type='button' class='btn-converter' title='Passar a relatório de obra (associar à obra do cliente)' onclick='abrirModalConverter([{$s['id']}], " . (int)$s['id_cliente'] . ")'><i class='fa-solid fa-helmet-safety'></i></button>" : "") . "
                    <button type='button' class='btn-delete' title='Apagar' onclick='abrirModalApagar({$s['id']})'><i class='fa-solid fa-trash-can'></i></button>
                  </div>";

        $est = servicoEstado($s);
        $pesq = implode(' ', [$s['id'], $data_formatada, $s['cliente_nome'] ?? '', $s['colab1_nome'] ?? '', $s['colab2_nome'] ?? '', $s['trabalho_realizado'] ?? '', $s['fatura_num'] ?? '', $ESTADOS[$est][0], !empty($s['assistencia_remota']) ? 'remoto' : '']);
        $html .= "<tr class='linha-{$est}' data-estado='{$est}' data-pesq='" . htmlspecialchars($pesq, ENT_QUOTES) . "'>";
        $html .= "<td class='col-pc' style='font-weight:600;'>{$data_formatada}</td>";
        $chk = ($is_admin && empty($s['faturado'])) ? "<input type='checkbox' class='chk-srv' value='" . (int)$s['id'] . "' data-cliente='" . (int)$s['id_cliente'] . "' title='Selecionar para passar a relatório de obra' onchange='atualizarSelecao()'> " : "";
        $html .= "<td style='font-weight: 600;'><div class='col-mobile mobile-data'>{$data_formatada}</div>{$chk}{$cliente}</td>";
        $html .= "<td><span class='estado estado-{$est}'><i class='fa-solid {$ESTADOS[$est][1]}'></i> {$ESTADOS[$est][0]}</span></td>";
        $html .= "<td class='col-colab'>{$colab}</td>";
        $html .= "<td class='col-pc'>{$trabalho}</td>";
        $html .= "<td class='col-pc'>{$info}</td>";
        $html .= "<td>{$acoes}</td>";
        $html .= "</tr>";
    }
    
    $html .= "<tr id='sem-resultados' style='display:none;'><td colspan='7' style='text-align:center; padding:40px; color:#7f8c8d;'>Nenhum serviço encontrado.</td></tr>";
    $html .= "</tbody></table></div></div></div>";
    return $html;
}
?>
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Lista de Serviços - Gestão MAB</title>
    <!-- REGRA DE OURO 8: ícone MAB no separador -->
    <link rel="icon" type="image/png" href="/mab.png">
    <link rel="apple-touch-icon" href="/mab.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { font-family: system-ui, -apple-system, sans-serif; box-sizing: border-box; }
        body { background-color: #f7f9fc; margin: 0; color: #333; font-size: 14px; padding-bottom: 50px; }
        
        .topbar { background-color: #fff; padding: 10px 40px; box-shadow: 0 2px 15px rgba(0,0,0,0.05); display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; z-index: 100; }
        .topbar-left .logo { height: 35px; }
        .topbar-center { display: flex; align-items: center; gap: 20px; }
        .nav-icon { color: #95a5a6; font-size: 20px; text-decoration: none; transition: 0.2s; padding: 5px; border-radius: 6px; }
        .nav-icon:hover { background: #f1f2f6; }
        
        .nav-icon.i-clientes.active, .nav-icon.i-clientes:hover { color: #3498db; }
        .nav-icon.i-visitas.active, .nav-icon.i-visitas:hover { color: #e84393; }
        .nav-icon.i-servicos.active, .nav-icon.i-servicos:hover { color: #b32a2a; } /* Vermelho Serviços */
        .nav-icon.i-obras.active, .nav-icon.i-obras:hover { color: #2ecc71; }
        .nav-icon.i-relatorios.active, .nav-icon.i-relatorios:hover { color: #16a085; }
        .nav-icon.i-orcamentos.active, .nav-icon.i-orcamentos:hover { color: #f39c12; }
        .nav-icon.i-termos.active, .nav-icon.i-termos:hover { color: #9b59b6; }
        .nav-icon.i-equipa.active, .nav-icon.i-equipa:hover { color: #7f8c8d; }
        .nav-icon.i-config.active, .nav-icon.i-config:hover { color: #2c3e50; }
        
        .topbar-right { display: flex; align-items: center; gap: 20px; }
        .btn-back { color: #576574; text-decoration: none; font-size: 20px; transition: color 0.2s; }
        .btn-back:hover { color: #b32a2a; }
        
        .user-menu { position: relative; }
        .user-btn { background: #fdfdfd; border: 1px solid #f1f2f6; border-radius: 30px; font-size: 14px; font-weight: 600; color: #2c3e50; cursor: pointer; display: flex; align-items: center; gap: 10px; padding: 6px 15px 6px 6px; transition: 0.2s; }
        .user-btn:hover { background: #fff; box-shadow: 0 4px 10px rgba(0,0,0,0.05); }
        .user-avatar { background: #e74c3c; color: white; width: 28px; height: 28px; border-radius: 50%; display: flex; justify-content: center; align-items: center; font-size: 14px; border: 2px solid #fadbd8; }
        
        .dropdown-content { display: none; position: absolute; right: 0; top: 100%; background: #fff; min-width: 180px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); border-radius: 8px; border: 1px solid #f1f2f6; overflow: hidden; margin-top: 5px; z-index: 200;}
        .user-menu.aberto .dropdown-content { display: block; }
        @media (hover: hover) { .user-menu:hover .dropdown-content { display: block; } }
        .topbar-right { gap: 12px !important; }
        .btn-voltar { width: 40px; height: 40px; border-radius: 50%; background: #fff; border: 1px solid #e8ecf1; color: #576574; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; font-size: 16px; transition: all 0.2s ease; box-shadow: 0 2px 6px rgba(0,0,0,0.04); flex-shrink: 0; }
        .btn-voltar:hover { background: #eef2f6; color: #34495e; transform: translateX(-2px); }
        .badge-remoto { background: #eaf4fc; color: #2471a3; border: 1px solid #d6eaf8; }
        .badge-fotos { background: #f4f6f7; color: #576574; border: 1px solid #e5e8e8; }
        .dropdown-content a { color: #576574; padding: 12px 20px; text-decoration: none; display: block; font-size: 14px; }
        .dropdown-content a:hover { background: #fdf2f2; color: #b32a2a; }
        
        .container { max-width: 1300px; margin: 20px auto; padding: 0 15px; }
        
        .header-box { display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; border-bottom: 1px solid #e1e5ea; padding-bottom: 15px; }
        h1 { margin: 0; color: #2c3e50; font-size: 22px; font-weight: 800; }
        
        .btn-novo { background: #fff; color: #b32a2a; border: 1px solid #b32a2a; padding: 8px 15px; border-radius: 30px; text-decoration: none; font-weight: 700; font-size: 13px; display: inline-flex; align-items: center; gap: 6px; transition: 0.2s; }
        .btn-novo:hover { background: #b32a2a; color: #fff; }

        /* Estilos do Filtro */
        .filter-box { background: #fff; padding: 20px; border-radius: 12px; border: 1px solid #e1e5ea; box-shadow: 0 2px 10px rgba(0,0,0,0.02); margin-bottom: 30px; }
        .filter-group { display: flex; flex-direction: column; flex: 1; min-width: 200px; }
        .filter-group label { font-size: 11px; font-weight: bold; color: #576574; text-transform: uppercase; margin-bottom: 5px; }
        .filter-group select { padding: 10px; border-radius: 8px; border: 1px solid #dcdde1; outline: none; font-family: inherit; font-size: 14px; background: #fff; height: 41px; cursor: pointer; transition: 0.2s; }
        .filter-group select:focus { border-color: #b32a2a; }
        
        .alert { padding: 15px; border-radius: 8px; margin-bottom: 20px; text-align: center; font-weight: 600; }
        .alert-erro { background: #fdeded; color: #b32a2a; border: 1px solid #f9cccc; }
        .alert-sucesso { background: #e8f5e9; color: #2e7d32; border: 1px solid #c8e6c9; }

        .tabela-section { margin-bottom: 40px; }
        /* PESQUISA E FILTRO (igual aos Clientes) */
        .barra { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-bottom: 15px; }
        .barra .pesq { flex: 1; min-width: 220px; position: relative; }
        .barra .pesq i { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #95a5a6; }
        .barra input { width: 100%; padding: 12px 14px 12px 40px; border: 1px solid #dcdde1; border-radius: 8px; font-size: 14px; outline: none; font-family: inherit; }
        .barra input:focus { border-color: #b32a2a; }
        .chips { display: flex; gap: 6px; flex-wrap: wrap; }
        .chip { padding: 10px 14px; border: 1px solid #dcdde1; background: #fff; border-radius: 20px; font-size: 13px; font-weight: 600; color: #576574; cursor: pointer; font-family: inherit; }
        .chip.ativo { background: #fdf2f2; border-color: #b32a2a; color: #b32a2a; }
        .conta { font-size: 12px; color: #95a5a6; margin: -5px 0 12px; }
        .estado { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 700; white-space: nowrap; }
        .estado-realizado { background: #fdf2f2; color: #b32a2a; }
        .estado-faturado { background: #eafaf1; color: #1e8449; }
        .estado-garantia { background: #fef5e7; color: #d35400; }
        tr.linha-realizado td:first-child { box-shadow: inset 4px 0 0 #b32a2a; }
        tr.linha-faturado td:first-child { box-shadow: inset 4px 0 0 #27ae60; }
        tr.linha-garantia td:first-child { box-shadow: inset 4px 0 0 #e67e22; }
        .section-title { font-size: 16px; text-transform: uppercase; padding-bottom: 5px; margin-bottom: 15px; margin-top: 0; }
        
        .card { background: #fff; border-radius: 12px; border: 1px solid #e1e5ea; box-shadow: 0 2px 10px rgba(0,0,0,0.02); overflow: hidden; }
        .table-responsive { width: 100%; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; min-width: 850px; }
        th { background: #f8f9fa; padding: 12px 15px; text-align: left; font-size: 11px; text-transform: uppercase; color: #576574; border-bottom: 2px solid #e1e5ea; }
        td { padding: 12px 15px; border-bottom: 1px solid #f1f2f6; color: #2c3e50; vertical-align: middle; }
        tr:hover { background: #fcfcfc; }
        
        .badge-container { display: flex; flex-direction: column; gap: 5px; align-items: flex-start; }
        .badge { display: inline-flex; align-items: center; gap: 5px; padding: 4px 8px; border-radius: 6px; font-size: 11px; font-weight: 700; text-transform: uppercase; }
        .badge-garantia { background: #fff3e0; color: #d35400; border: 1px solid #ffe0b2; }
        .badge-fatura { background: #e8f5e9; color: #27ae60; border: 1px solid #c8e6c9; }

        .acoes { display: flex; gap: 8px; }
        .btn-print-action { color: #3498db; background: #f0f8ff; padding: 8px; border: none; border-radius: 6px; cursor: pointer; transition: 0.2s; display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; font-size: 15px; text-decoration: none; }
        .btn-print-action:hover { background: #d6eaf8; color: #2980b9; }
        .btn-edit { color: #576574; background: #f1f2f6; padding: 8px; border-radius: 6px; text-decoration: none; transition: 0.2s; display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; }
        .btn-edit:hover { background: #e1e5ea; color: #2c3e50; }
        .btn-converter { color: #16a085; background: #e8f8f5; padding: 8px; border: none; border-radius: 6px; cursor: pointer; transition: 0.2s; display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; }
        .btn-converter:hover { background: #d1f2eb; }
        .chk-srv { width: 17px; height: 17px; vertical-align: -3px; margin-right: 6px; cursor: pointer; accent-color: #16a085; }
        .barra-selecao { display: none; position: fixed; left: 50%; transform: translateX(-50%); bottom: 20px; z-index: 900; background: #fff; border: 1px solid #d1f2eb; box-shadow: 0 8px 30px rgba(0,0,0,0.15); border-radius: 12px; padding: 12px 16px; align-items: center; gap: 12px; flex-wrap: wrap; max-width: calc(100% - 30px); }
        .barra-selecao.show { display: flex; }
        .barra-selecao .b-conv { background: #16a085; color: #fff; border: none; border-radius: 8px; padding: 10px 16px; font-weight: 700; cursor: pointer; font-family: inherit; }
        .barra-selecao .b-limpar { background: #f1f2f6; color: #576574; border: none; border-radius: 8px; padding: 10px 14px; font-weight: 600; cursor: pointer; font-family: inherit; }
        .btn-delete { color: #e74c3c; background: #fdeded; padding: 8px; border: none; border-radius: 6px; cursor: pointer; transition: 0.2s; display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; }
        .btn-delete:hover { background: #fadbd8; color: #c0392b; }

        .truncate { max-width: 250px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: inline-block; }
        .col-mobile { display: none; }

        /* Modais */
        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1001; justify-content: center; align-items: center; padding: 20px; }
        .modal.show { display: flex; }
        .modal-content { background: #fff; padding: 30px; border-radius: 12px; width: 100%; max-width: 400px; text-align: center; }
        
        .modal-content input[type="password"] { width: 100%; padding: 12px; border: 1px solid #dcdde1; border-radius: 8px; margin: 15px 0; outline: none; }
        .modal-content input[type="password"]:focus { border-color: #b32a2a; }
        .modal-btns { display: flex; gap: 10px; }
        .modal-btns button { flex: 1; padding: 12px; border: none; border-radius: 8px; font-weight: 600; cursor: pointer; }
        .btn-cancelar { background: #f1f2f6; color: #576574; }
        .btn-confirmar { background: #b32a2a; color: #fff; }

        .modal-print-content { max-width: 450px; text-align: left; padding: 20px 25px; }
        .modal-print-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #f1f2f6; padding-bottom: 15px; margin-bottom: 15px; }
        .modal-print-header h3 { margin: 0; color: #b32a2a; font-size: 16px; display: flex; align-items: center; gap: 8px; }
        .close-btn { color: #95a5a6; font-size: 22px; cursor: pointer; font-weight: bold; background: none; border: none; padding: 0; line-height: 1; transition: 0.2s; }
        .close-btn:hover { color: #333; }
        .modal-subtitle { color: #576574; font-size: 14px; font-weight: 700; margin-bottom: 15px; text-align: left; }
        
        .btn-pdf-option { display: flex; align-items: center; gap: 15px; width: 100%; padding: 15px; background: #fdfdfd; border: 1px solid #e1e5ea; border-radius: 8px; cursor: pointer; text-align: left; transition: all 0.2s; margin-bottom: 10px; font-family: inherit; }
        .btn-pdf-option:hover { background: #f9f9f9; border-color: #b32a2a; box-shadow: 0 2px 5px rgba(0,0,0,0.02); }
        .btn-pdf-option i { color: #b32a2a; font-size: 22px; }
        .btn-pdf-option span { color: #2c3e50; font-weight: 600; font-size: 14px; }

        @media (max-width: 768px) {
            .topbar { padding: 10px 15px; }
            .topbar-center { display: none; }
            
            .header-box { flex-direction: row; justify-content: space-between; border-bottom: none; margin-bottom: 10px; }
            .btn-novo { padding: 6px 12px; font-size: 12px; }
            
            table { min-width: 100%; }
            .col-pc { display: none; }
            .col-mobile { display: block; }
            
            .mobile-data { font-size: 11px; color: #7f8c8d; margin-bottom: 2px; font-weight: normal; }
            td { padding: 12px 10px; }
            .col-colab { font-size: 12px; }
            .chips { width: 100%; }
            .chip { flex: 1 1 45%; padding: 9px 6px; }
            /* Telemóvel: cada serviço passa a cartão */
            .tabela-section .card { background: transparent; border: none; box-shadow: none; }
            .tabela-section table, .tabela-section tbody, .tabela-section tr, .tabela-section td { display: block; width: 100%; }
            .tabela-section thead { display: none; }
            .tabela-section tr { background: #fff; border: 1px solid #e1e5ea; border-radius: 12px; margin-bottom: 12px; padding: 8px 0; box-shadow: 0 2px 8px rgba(0,0,0,0.03); }
            .tabela-section td { border: none; padding: 5px 14px; }
            .tabela-section td.col-pc { display: none; }
            .tabela-section td:first-child { box-shadow: none !important; }
            .tabela-section .acoes { justify-content: flex-start !important; padding-top: 6px; border-top: 1px solid #f1f2f6; margin-top: 4px; }
            tr.linha-realizado { border-left: 4px solid #b32a2a !important; }
            tr.linha-faturado { border-left: 4px solid #27ae60 !important; }
            tr.linha-garantia { border-left: 4px solid #e67e22 !important; }
            #sem-resultados td { text-align: center; }
        }
    </style>
</head>
<body>
<?= obraPesquisaJs() ?>

    <header class="topbar">
        <div class="topbar-left"><a href="index.php" title="Página inicial"><img src="mab.png" alt="MAB" class="logo"></a></div>
        <div class="topbar-right">
            <a href="index.php" class="btn-voltar" title="Voltar" aria-label="Voltar"><i class="fa-solid fa-arrow-left"></i></a>
            <div class="user-menu">
                <button type="button" class="user-btn">
                    <div class="user-avatar"><i class="fa-solid fa-user"></i></div>
                    <?= htmlspecialchars($primeiro_nome) ?>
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

        <div class="header-box">
            <h1>Serviços</h1>
            <a href="servico_form.php" class="btn-novo"><i class="fa-solid fa-plus"></i> Novo</a>
        </div>

        <div class="filter-box">
            <form method="GET" id="formFiltros">
                <div style="display: flex; gap: 15px; align-items: flex-end; flex-wrap: wrap;">
                    <div class="filter-group">
                        <label>Mês / Período</label>
                        <select name="mes_filtro" onchange="document.getElementById('formFiltros').submit()">
                            <option value="todos" <?= $mes_selecionado === 'todos' ? 'selected' : '' ?>>-- Listar Todos --</option>
                            <?php foreach($lista_meses as $val => $label): ?>
                                <option value="<?= $val ?>" <?= $mes_selecionado === $val ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </form>
        </div>

        <?php if (count($todos_servicos) === 0): ?>
            <div class="card" style="text-align: center; padding: 40px; color: #7f8c8d;">Nenhum serviço registado para o período selecionado.</div>
        <?php else: ?>
            
            <div class="barra">
                <div class="pesq"><i class="fa-solid fa-magnifying-glass"></i><input type="search" id="pesquisa" placeholder="Pesquisar cliente, colaborador, trabalho, nº fatura, data…" autocomplete="off"></div>
                <div class="chips">
                    <button type="button" class="chip ativo" data-estado="">Todos (<?= count($todos_servicos) ?>)</button>
                    <button type="button" class="chip" data-estado="realizado"><i class="fa-solid fa-screwdriver-wrench"></i> Realizados (<?= $n_estado['realizado'] ?>)</button>
                    <button type="button" class="chip" data-estado="faturado"><i class="fa-solid fa-file-invoice-dollar"></i> Faturados (<?= $n_estado['faturado'] ?>)</button>
                    <button type="button" class="chip" data-estado="garantia"><i class="fa-solid fa-shield-halved"></i> Garantia (<?= $n_estado['garantia'] ?>)</button>
                </div>
            </div>
            <div class="conta" id="conta"></div>
            <?= renderizarTabela($todos_servicos) ?>

        <?php endif; ?>
    </div>

    <div class="modal" id="modalImprimir">
        <div class="modal-content modal-print-content">
            <div class="modal-print-header">
                <h3><i class="fa-solid fa-print"></i> Gerar Documento</h3>
                <button type="button" class="close-btn" onclick="fecharModalImprimir()">&times;</button>
            </div>
            <div class="modal-subtitle">Serviço Nº <span id="display_id_print"></span></div>
            <input type="hidden" id="input_print_id">
            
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

    <?php if ($is_admin): ?>
    <div class="barra-selecao" id="barraSelecao">
        <span><strong id="n_selecionados">0</strong> serviço(s) selecionado(s)</span>
        <button type="button" class="b-conv" onclick="converterSelecionados()"><i class="fa-solid fa-helmet-safety"></i> Passar a relatório de obra</button>
        <button type="button" class="b-limpar" onclick="limparSelecao()">Limpar</button>
    </div>
    <div class="modal" id="modalConverter">
        <div class="modal-content" style="max-width: 460px; text-align: left;">
            <h3 style="color:#16a085; margin-top:0;"><i class="fa-solid fa-helmet-safety"></i> Passar a relatório de obra</h3>
            <p style="color:#576574; font-size:13px;"><span id="display_conv_txt"></span> passa a relatório de obra (um relatório por colaborador), com as mesmas horas, trabalho, material, faturas e refeições. As despesas da obra nesse dia são recalculadas; serviços do mesmo dia com horários coincidentes contam como a mesma carrinha (km divididos). Os serviços saem da lista e ficam copiados no arquivo, com as fotos.</p>
            <form method="POST" onsubmit="return validarConverter()">
                <?php /* REGRA DE OURO 7 */ ?><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(gerar_csrf_token()) ?>">
                <input type="hidden" name="converter_ids" id="input_converter_ids">
                <label style="font-weight:700; font-size:12px; color:#576574;">Obra</label>
                <select name="converter_obra" id="sel_converter_obra" data-pesquisa-obra required style="width:100%; padding:11px; border:1px solid #dcdde1; border-radius:8px; margin:6px 0 4px; font-size:14px;">
                    <option value="">-- Escolha a obra --</option>
                    <optgroup label="Obras do cliente do serviço" id="og_cliente"></optgroup>
                    <optgroup label="Outras obras" id="og_outras"></optgroup>
                </select>
                <input type="password" name="pass_seguranca" placeholder="Password de Segurança" required>
                <div class="modal-btns">
                    <button type="button" class="btn-cancelar" onclick="document.getElementById('modalConverter').classList.remove('show')">Cancelar</button>
                    <button type="submit" class="btn-confirmar" style="background:#16a085;">Passar a relatório</button>
                </div>
            </form>
        </div>
    </div>
    <script>
        const OBRAS_CONV = <?= json_encode(array_map(fn($o) => ['id' => (int)$o['id'], 'c' => (int)$o['id_cliente'], 't' => obraRotulo($o['referencia_obra'] ?? '', $o['cliente_nome'] ?? '', $o['nome']) . ($o['estado'] === 'Concluída' ? ' (concluída)' : '')], $obras_conv), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        function abrirModalConverter(ids, idCliente) {
            document.getElementById('display_conv_txt').innerText = ids.length === 1 ? 'O serviço #' + ids[0] : 'Os ' + ids.length + ' serviços selecionados (#' + ids.join(', #') + ')';
            document.getElementById('input_converter_ids').value = ids.join(',');
            const ogC = document.getElementById('og_cliente'), ogO = document.getElementById('og_outras');
            ogC.innerHTML = ''; ogO.innerHTML = '';
            OBRAS_CONV.forEach(o => { const op = new Option(o.t, o.id); (o.c === idCliente ? ogC : ogO).appendChild(op); });
            ogC.style.display = ogC.children.length ? '' : 'none';
            const sel = document.getElementById('sel_converter_obra');
            sel.value = ogC.children.length === 1 ? ogC.children[0].value : '';
            document.getElementById('modalConverter').classList.add('show');
        }
        function validarConverter() {
            if (!document.getElementById('sel_converter_obra').value) { alert('Escolha a obra.'); return false; }
            return true;
        }
        window.addEventListener('click', e => { if (e.target && e.target.id === 'modalConverter') e.target.classList.remove('show'); });

        // Seleção de vários serviços → barra «Passar a relatório de obra»
        function selecionados() { return [...document.querySelectorAll('.chk-srv:checked')]; }
        function atualizarSelecao() {
            const sel = selecionados();
            document.getElementById('barraSelecao').classList.toggle('show', sel.length > 0);
            document.getElementById('n_selecionados').innerText = sel.length;
        }
        function converterSelecionados() {
            const sel = selecionados(); if (!sel.length) return;
            const clientes = [...new Set(sel.map(c => +c.dataset.cliente))];
            abrirModalConverter(sel.map(c => +c.value), clientes.length === 1 ? clientes[0] : 0);
        }
        function limparSelecao() { selecionados().forEach(c => c.checked = false); atualizarSelecao(); }
    </script>
    <?php endif; ?>

    <div class="modal" id="modalApagar">
        <div class="modal-content">
            <h3 style="color:#b32a2a; margin-top:0;"><i class="fa-solid fa-triangle-exclamation"></i> Apagar Serviço</h3>
            <p>Tem a certeza que deseja apagar o serviço <strong>#<span id="display_id_apagar"></span></strong>?</p>
            <form method="POST">
                <?php /* REGRA DE OURO 7 */ ?><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(gerar_csrf_token()) ?>">
                <input type="hidden" name="apagar_id" id="input_apagar_id">
                <input type="password" name="pass_seguranca" placeholder="Insira a Password de Segurança" required>
                <div class="modal-btns">
                    <button type="button" class="btn-cancelar" onclick="fecharModalApagar()">Cancelar</button>
                    <button type="submit" class="btn-confirmar">Apagar</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function abrirModalApagar(id) {
            document.getElementById('display_id_apagar').innerText = id;
            document.getElementById('input_apagar_id').value = id;
            document.getElementById('modalApagar').classList.add('show');
        }
        function fecharModalApagar() {
            document.getElementById('modalApagar').classList.remove('show');
        }
        function abrirModalImprimir(id) {
            document.getElementById('display_id_print').innerText = id;
            document.getElementById('input_print_id').value = id;
            document.getElementById('modalImprimir').classList.add('show');
        }
        function fecharModalImprimir() {
            document.getElementById('modalImprimir').classList.remove('show');
        }
        function gerarPDF(tipo) {
            const id = document.getElementById('input_print_id').value;
            window.open(`servico_pdf.php?id=${id}&tipo=${tipo}`, '_blank');
            fecharModalImprimir();
        }

        window.onclick = function(e) {
            if (e.target && e.target.id === 'modalApagar') fecharModalApagar();
            else if (e.target && e.target.id === 'modalImprimir') fecharModalImprimir();
        };

        // Menu do utilizador: abre com um toque em ecrãs táteis
        (function () {
            const menu = document.querySelector('.user-menu'); if (!menu) return;
            menu.querySelector('.user-btn').addEventListener('click', function (e) { e.stopPropagation(); menu.classList.toggle('aberto'); });
            document.addEventListener('click', function () { menu.classList.remove('aberto'); });
        })();
    </script>
<script>
// Pesquisa (sem acentos, várias palavras) + filtro por estado
(function () {
    const inp = document.getElementById('pesquisa'); if (!inp) return;
    const norm = t => String(t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const linhas = [...document.querySelectorAll('tr[data-pesq]')];
    const conta = document.getElementById('conta'), vazio = document.getElementById('sem-resultados');
    let estado = '';
    function filtrar() {
        const termos = norm(inp.value).split(/\s+/).filter(Boolean);
        let n = 0;
        linhas.forEach(tr => {
            const ok = (!estado || tr.dataset.estado === estado) && termos.every(t => norm(tr.dataset.pesq).includes(t));
            tr.style.display = ok ? '' : 'none'; if (ok) n++;
        });
        if (vazio) vazio.style.display = n ? 'none' : '';
        conta.textContent = n + (n === 1 ? ' serviço' : ' serviços');
    }
    inp.addEventListener('input', filtrar);
    document.querySelectorAll('.chip').forEach(ch => ch.addEventListener('click', () => {
        document.querySelectorAll('.chip').forEach(c => c.classList.remove('ativo'));
        ch.classList.add('ativo'); estado = ch.dataset.estado; filtrar();
    }));
    filtrar();
})();
</script>
</body>
</html>