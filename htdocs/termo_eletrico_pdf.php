<?php
// 1. REGRA DE OURO: Prevenir a corrupção do PDF por espaços em branco ou erros indesejados
ob_start();
session_start();
require_once 'db.php';

// INCLUIR AS BIBLIOTECAS
require_once('fpdf/fpdf.php'); 
require_once('fpdi/src/autoload.php');
use setasign\Fpdi\Fpdi;

// 2. REGRA DE OURO: Validação estrita de sessão
if (!isset($_SESSION['user_id'])) { 
    ob_end_clean();
    die("Acesso negado."); 
}

// REGRA DE OURO 2: Acesso restrito pela matriz de permissões (os mesmos módulos da lista de termos)
$perfil_acesso = $_SESSION['perfil'] ?? '';
if (!in_array($perfil_acesso, ['admin', 'administrativo'])) {
    $st_perm = $pdo->prepare("SELECT modulo FROM permissoes WHERE grupo = ? AND pode_aceder = 1");
    $st_perm->execute([$perfil_acesso]);
    $mods = $st_perm->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('termos', $mods) && !in_array('termos_eletrico', $mods)) { ob_end_clean(); die("Acesso negado."); }
}

// 3. REGRA DE OURO: Validação rigorosa dos parâmetros de entrada (GET)
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$tipo = $_GET['tipo'] ?? 'termo_execucao';

if (!$id) { 
    ob_end_clean();
    die("Erro: ID de documento inválido ou não fornecido."); 
}

try {
    // --- BUSCAR DADOS (COMUNS A TODOS OS PDFS) ---
    $sql = "SELECT t.*, 
                   c.nome as cliente_nome, c.telefone as cliente_telefone, c.email as cliente_email, 
                   c.nif as cliente_nif, c.morada as cliente_morada, c.codigo_postal as cliente_cp, c.cidade as cliente_cidade,
                   o.nome as obra_nome 
            FROM termos_eletrico t
            JOIN clientes c ON t.id_cliente = c.id
            JOIN obras o ON t.id_obra = o.id
            WHERE t.id = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$id]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc) { 
        ob_end_clean();
        die("Erro: Documento não encontrado na base de dados."); 
    }

    // CARREGAR AS VÁRIAS INSTALAÇÕES
    $stmt_insts = $pdo->prepare("SELECT * FROM termos_eletrico_instalacoes WHERE id_termo = ?");
    $stmt_insts->execute([$id]);
    $instalacoes = $stmt_insts->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {
    ob_end_clean();
    die("Erro na base de dados: " . htmlspecialchars($e->getMessage()));
}

// 4. REGRA DE OURO: Funções de processamento
function pt($texto) {
    $texto = (string)($texto ?? '');
    return iconv('UTF-8', 'windows-1252//TRANSLIT', $texto);
}

// --- FUNÇÃO PARA DETETAR MASCULINO/FEMININO DO NOME DA OBRA ---
function obterPreposicao($nome) {
    $nome = trim(mb_strtolower($nome, 'UTF-8'));
    $palavras = explode(' ', $nome);
    $p1 = preg_replace('/[^a-z0-9à-ú]/i', '', $palavras[0]); // Limpar pontuação
    
    $masculinos = ['centro', 'instituto', 'edificio', 'edifício', 'armazem', 'armazém', 'hospital', 'pavilhao', 'pavilhão', 'lar', 'ginasio', 'ginásio', 'parque', 'supermercado', 'mercado', 'talho', 'cafe', 'café', 'restaurante', 'hotel', 'stand', 'condominio', 'condomínio', 'agrupamento', 'colegio', 'colégio', 'clube', 'departamento', 'complexo', 'museu', 'estadio', 'estádio', 'banco', 'posto', 'teatro', 'cinema', 'aeroporto', 'terminal', 'jardim', 'infantario', 'infantário', 'campo'];
    
    $femininos = ['casa', 'escola', 'loja', 'clinica', 'clínica', 'fabrica', 'fábrica', 'quinta', 'herdade', 'oficina', 'farmacia', 'farmácia', 'associacao', 'associação', 'fundacao', 'fundação', 'junta', 'igreja', 'pensao', 'pensão', 'papelaria', 'pastelaria', 'padaria', 'creche', 'universidade', 'faculdade', 'sede', 'obra', 'habitacao', 'habitação', 'moradia', 'residencia', 'residência', 'instalacao', 'instalação', 'empresa', 'maternidade', 'biblioteca', 'piscina', 'garagem'];

    if (in_array($p1, $masculinos)) return "do ";
    if (in_array($p1, $femininos)) return "da ";

    // Deteção pela última letra se a palavra for desconhecida
    $ultima_letra = mb_substr($p1, -1);
    if ($ultima_letra === 'o') return "do ";
    if ($ultima_letra === 'a') return "da ";

    return "de "; // Fallback neutro (Ex: "de Braga")
}

// --- MAGIA ANTI-PESO: OTIMIZAÇÃO DE IMAGENS ---
function otimizarImagem($ficheiro) {
    if (!file_exists($ficheiro)) return false;
    $nome_otimizado = 'min_' . $ficheiro;
    if (file_exists($nome_otimizado)) return $nome_otimizado;
    
    $info = @getimagesize($ficheiro);
    if (!$info) return $ficheiro;
    
    $largura = $info[0];
    $altura = $info[1];
    $tipo = $info[2];
    $max_largura = 350;
    
    if ($largura <= $max_largura) return $ficheiro; 
    
    $nova_largura = $max_largura;
    $nova_altura = floor(($altura / $largura) * $nova_largura);
    $nova_img = imagecreatetruecolor($nova_largura, $nova_altura);
    
    if ($tipo == IMAGETYPE_PNG) {
        imagealphablending($nova_img, false);
        imagesavealpha($nova_img, true);
        $transparente = imagecolorallocatealpha($nova_img, 255, 255, 255, 127);
        imagefilledrectangle($nova_img, 0, 0, $nova_largura, $nova_altura, $transparente);
        $origem = @imagecreatefrompng($ficheiro);
    } elseif ($tipo == IMAGETYPE_JPEG) {
        $origem = @imagecreatefromjpeg($ficheiro);
    } else {
        return $ficheiro;
    }
    
    if ($origem) {
        if ($tipo == IMAGETYPE_PNG) imagealphablending($origem, true);
        imagecopyresampled($nova_img, $origem, 0, 0, 0, 0, $nova_largura, $nova_altura, $largura, $altura);
        if ($tipo == IMAGETYPE_PNG) imagepng($nova_img, $nome_otimizado, 9);
        else imagejpeg($nova_img, $nome_otimizado, 80);
        imagedestroy($nova_img);
        imagedestroy($origem);
        return $nome_otimizado;
    }
    return $ficheiro;
}

// INICIALIZAR PDF
$pdf = new Fpdi();
$pdf->AddPage();
$pdf->SetFont('Arial', '', 9);
$pdf->SetTextColor(0, 0, 0);

$data_formatada = "Braga, " . date('d/m/Y', strtotime($doc['data_emissao']));
$data_simples = date('d/m/Y', strtotime($doc['data_emissao'])); 

// =========================================================================
// DOCUMENTO 1: TERMO DE EXECUÇÃO NORMAL
// =========================================================================
if ($tipo === 'termo_execucao') {
    
    $pdf->setSourceFile('trexec.pdf'); 
    $templateId = $pdf->importPage(1);
    $pdf->useTemplate($templateId, 0, 0, 210);

    $nips = array_filter(array_column($instalacoes, 'nip'));
    $cpes = array_filter(array_column($instalacoes, 'cpe'));
    
    $pdf->SetXY(45, 52.5); $pdf->Write(0, pt($doc['cliente_nome']));
    $pdf->SetXY(45, 58);   $pdf->Write(0, pt($doc['cliente_telefone']));
    $pdf->SetXY(80, 58);   $pdf->Write(0, pt($doc['cliente_email']));
    $pdf->SetXY(166, 58);  $pdf->Write(0, pt($doc['cliente_nif']));

    $pdf->SetXY(45, 113.5); $pdf->Write(0, pt($doc['morada']));
    $pdf->SetXY(45, 119);   $pdf->Write(0, pt($doc['freguesia']));
    $pdf->SetXY(45, 124);   $pdf->Write(0, pt($doc['concelho']));
    $pdf->SetXY(125, 124);  $pdf->Write(0, pt($doc['distrito']));
    $pdf->SetXY(72, 129.5); $pdf->Write(0, pt($doc['tipo_estabelecimento']));

    $pdf->SetXY(45, 144);   $pdf->Write(0, pt(!empty($nips) ? implode(", ", $nips) : ''));
    $pdf->SetXY(45, 149.5); $pdf->Write(0, pt(!empty($cpes) ? implode(", ", $cpes) : ''));

    if ($doc['com_projeto'] === 'Sim') { $pdf->SetXY(137, 144); $pdf->Write(0, 'X'); }
    if ($doc['instalacao_nova_existente'] === 'Nova') { $pdf->SetXY(179, 144); $pdf->Write(0, 'X'); }
    if ($doc['instalacao_nova_existente'] === 'Existente') { $pdf->SetXY(179, 149.5); $pdf->Write(0, 'X'); }

    $pdf->SetXY(110, 200); $pdf->Write(0, pt($data_formatada));

    ob_end_clean();
    $pdf->Output('I', 'TRExec_' . pt($doc['obra_nome']) . '.pdf');

} 
// =========================================================================
// DOCUMENTO 2: TERMO DE EXECUÇÃO DE OBRAS
// =========================================================================
elseif ($tipo === 'termo_execucao_obras') {
    
    $pdf->setSourceFile('trexec_obras.pdf'); 
    $templateId = $pdf->importPage(1);
    $pdf->useTemplate($templateId, 0, 0, 210);

    $pdf->SetXY(40, 75);  $pdf->Write(0, pt($doc['cliente_nome']));
    $pdf->SetXY(175, 75); $pdf->Write(0, pt($doc['cliente_nif']));
    $pdf->SetXY(40, 80);  $pdf->Write(0, pt($doc['cliente_telefone']));
    $pdf->SetXY(80, 80);  $pdf->Write(0, pt($doc['cliente_email']));
    
    $morada_completa = $doc['cliente_morada'] . ($doc['cliente_cidade'] ? ' - ' . $doc['cliente_cidade'] : '');
    $pdf->SetXY(40, 86);  $pdf->Write(0, pt($morada_completa));
    $pdf->SetXY(40, 91);  $pdf->Write(0, pt($doc['cliente_cp']));

    $tipo_inst = (!empty($instalacoes) && isset($instalacoes[0])) ? $instalacoes[0]['tipo_instalacao'] : '';
    $pdf->SetXY(190, 121); $pdf->Write(0, pt($tipo_inst));

    $pdf->SetXY(40, 131.5); $pdf->Write(0, pt($doc['morada']));
    $pdf->SetXY(40, 136.5); $pdf->Write(0, pt($doc['freguesia']));
    $pdf->SetXY(128, 136.5); $pdf->Write(0, pt($doc['concelho']));
    $pdf->SetXY(40, 141.5); $pdf->Write(0, pt($doc['distrito']));
    $pdf->SetXY(138, 141.5); $pdf->Write(0, pt($doc['coordenadas']));
    $pdf->SetXY(64, 152.5); $pdf->Write(0, pt($doc['tipo_estabelecimento']));
    
    if ($doc['instalacao_nova_existente'] === 'Nova') {
        $pdf->SetXY(169.5, 152); $pdf->Write(0, 'x'); 
    } elseif ($doc['instalacao_nova_existente'] === 'Existente') {
        $pdf->SetXY(192, 152); $pdf->Write(0, 'x'); 
    }

    $linha_y = 168; 
    $soma_potencia = 0;

    foreach ($instalacoes as $inst) {
        $andar_fracao = trim($inst['andar'] . ' ' . $inst['fracao']);
        
        $pdf->SetXY(20, $linha_y);  $pdf->Write(0, pt($andar_fracao));
        $pdf->SetXY(40, $linha_y);  $pdf->Write(0, pt($inst['tipo_utilizacao']));
        $pdf->SetXY(128, $linha_y); $pdf->Write(0, pt($inst['entrada_imovel']));
        $pdf->SetXY(170, $linha_y); $pdf->Write(0, pt($inst['potencia']));

        $soma_potencia += (float)$inst['potencia_alimentar'];
        $linha_y += 6; 
    }

    $pdf->SetXY(170, 173); 
    $pdf->Write(0, pt(number_format($soma_potencia, 2)));

    $pdf->SetXY(110, 213); 
    $pdf->Write(0, pt($data_formatada));

    ob_end_clean();
    $pdf->Output('I', 'TRExec_Obras_' . pt($doc['obra_nome']) . '.pdf');

}
// =========================================================================
// DOCUMENTO 3: FICHA ELETROTÉCNICA
// =========================================================================
elseif ($tipo === 'ficha_eletrotecnica') {
    // Base: FE.pdf na raiz do servidor (versão com 20 linhas na secção 5; a secção 2 — técnico
    // responsável — já vem preenchida no modelo). Coordenadas em mm, medidas na grelha do FE.pdf.
    try {
        $pdf->setSourceFile('FE.pdf');
        $templateId = $pdf->importPage(1);
    } catch (Exception $e) {
        ob_end_clean();
        die("Erro: não foi possível abrir o modelo FE.pdf. Confirme que está na raiz do servidor.");
    }
    $pdf->useTemplate($templateId, 0, 0, 210);
    $pdf->SetTextColor(0, 0, 0);

    // Tipo de letra igual ao do modelo: Calibri (fonte Carlito, com as mesmas medidas, em fpdf/font/).
    // O Calibri 12 do Excel sai impresso a 6,85 pt (o modelo foi impresso com ajuste à página):
    // é esse o tamanho medido no texto já preenchido do modelo (dados do técnico).
    $fonte_fe = 'Arial';
    if (is_file(__DIR__ . '/fpdf/font/carlito.php')) {
        try { $pdf->AddFont('Calibri', '', 'carlito.php'); $pdf->AddFont('Calibri', 'B', 'carlitob.php'); $fonte_fe = 'Calibri'; }
        catch (Exception $e) { error_log('FE: fonte Calibri: ' . $e->getMessage()); }
    }
    $tam_fe = 6.85;

    // O rodapé do modelo traz a data em que a folha de cálculo foi impressa: fica tapada
    $pdf->SetFillColor(255, 255, 255);
    $pdf->Rect(98.8, 285.3, 12.2, 4.2, 'F');

    // Texto numa célula do formulário, centrado na vertical: encolhe até 5 pt e, se ainda não couber,
    // divide em duas linhas
    $celula = function ($x, $y, $w, $h, $texto, $alinh = 'L', $tam = null) use ($pdf, $fonte_fe, $tam_fe) {
        $tam = $tam ?? $tam_fe;
        $txt = pt(trim(preg_replace('/\s+/', ' ', (string)$texto)));
        if ($txt === '') return;
        if ($alinh === 'L') { $x -= 0.75; $w += 0.75; }   // mesma margem do texto já preenchido no modelo
        $pdf->SetFont($fonte_fe, '', $tam);
        while ($tam > 5 && $pdf->GetStringWidth($txt) > $w - 1.2) { $tam -= 0.25; $pdf->SetFont($fonte_fe, '', $tam); }
        if ($pdf->GetStringWidth($txt) <= $w - 1.2) {
            $pdf->SetXY($x, $y); $pdf->Cell($w, $h, $txt, 0, 0, $alinh);
        } else {
            $pdf->SetFont($fonte_fe, '', 5);
            $pdf->SetXY($x, $y + max(0, ($h - 4.4) / 2)); $pdf->MultiCell($w, 2.2, $txt, 0, $alinh);
        }
    };

    // 1 — Requerente / Entidade exploradora (o cliente do termo)
    $celula(27.4, 37.0, 125.6, 4.6, $doc['cliente_nome']);
    $celula(174.1, 37.0, 24.4, 4.6, $doc['cliente_nif']);
    $celula(27.4, 41.6, 40.3, 4.4, $doc['cliente_telefone']);
    $celula(78.9, 41.6, 119.6, 4.4, $doc['cliente_email']);
    $celula(27.4, 46.0, 171.1, 4.5, trim($doc['cliente_morada'] . ($doc['cliente_cidade'] ? ', ' . $doc['cliente_cidade'] : '')));
    $celula(27.4, 50.5, 171.1, 4.4, $doc['cliente_cp']);

    // 3 — Localização do imóvel
    $celula(27.4, 81.6, 61.4, 4.4, $doc['freguesia']);
    $celula(105.1, 81.6, 47.9, 4.4, $doc['concelho']);
    $celula(174.1, 81.6, 24.4, 4.4, $doc['distrito']);
    $celula(55.9, 86.0, 97.1, 4.6, $doc['morada']);
    $celula(174.1, 86.0, 24.4, 4.6, $doc['coordenadas']);

    // 4 — Caraterização do imóvel
    $ramais = array_values(array_unique(array_filter(array_map('trim', array_column($instalacoes, 'ramal')), 'strlen')));
    $celula(50.5, 102.4, 102.5, 4.5, $doc['descricao_imovel']);
    $celula(174.1, 102.4, 24.4, 4.5, $doc['instalacao_nova_existente']);
    $celula(50.5, 106.9, 102.5, 4.5, $doc['classificacao_instalacao']);
    if ($ramais) $celula(174.1, 106.9, 24.4, 4.5, (string)count($ramais));

    // 5 — Instalação elétrica (uma linha por instalação; colunas da grelha do modelo)
    $cols = [[15.1, 12.0, 'C'], [27.1, 9.7, 'C'], [36.8, 8.5, 'C'], [45.3, 13.6, 'C'], [58.9, 30.1, 'C'], [89.0, 7.6, 'C'],
             [96.6, 8.3, 'C'], [104.9, 48.3, 'L'], [153.2, 9.2, 'C'], [162.4, 11.5, 'C'], [173.9, 10.4, 'C'], [184.3, 14.4, 'C']];
    $linhas_y = [129.5, 133.9, 138.4, 142.8, 147.1, 151.5, 155.9, 160.2, 164.6, 169.0, 173.3, 177.7, 182.1, 186.4, 190.8, 195.1, 199.5, 203.8, 208.2, 212.5];
    $soma = ['A' => 0.0, 'B' => 0.0, 'C' => 0.0];
    $valoresLinha = function ($inst) {
        $fase = $inst['entrada_fases'] ?? '';
        if ($fase === 'Monofásica') $fase = 'Mono'; elseif ($fase === 'Trifásica') $fase = 'Tri';
        // potências sem «kVA» e com vírgula decimal (6.90 → 6,90)
        $num = fn($v) => preg_replace('/(\d)\.(\d)/', '$1,$2', trim(str_ireplace([' kVA', 'kVA'], '', (string)$v)));
        $pot_alim = $num($inst['potencia_alimentar'] ?? '');
        $pot = $num($inst['potencia'] ?? '');
        return [$inst['tipo_instalacao'] ?? '', $inst['entrada_imovel'] ?? '', $inst['ramal'] ?? '', $inst['nip'] ?? '', $inst['cpe'] ?? '',
                $inst['andar'] ?? '', $inst['fracao'] ?? '', $inst['tipo_utilizacao'] ?? '', $fase, $pot, $inst['fator_simultaneidade'] ?? '', $pot_alim];
    };
    foreach ($instalacoes as $n => $inst) {
        $v = $valoresLinha($inst);
        $tipo_i = strtoupper(trim((string)$v[0]));
        if (isset($soma[$tipo_i])) $soma[$tipo_i] += (float)str_replace(',', '.', $v[11]);
        if ($n >= count($linhas_y)) continue;            // as restantes vão para a folha de continuação
        foreach ($cols as $c => [$x, $w, $al]) $celula($x + 0.2, $linhas_y[$n], $w - 0.4, 4.35, $v[$c], $al);
    }

    // Potência total instalada por tipo (kVA)
    foreach (['A' => 236.2, 'B' => 243.0, 'C' => 250.1] as $t => $yy) {
        if ($soma[$t] > 0) $celula(68.1, $yy, 20.7, 4.4, number_format($soma[$t], 2, ',', ' '), 'C');
    }

    // «Declaro que a informação apresentada caracteriza a instalação elétrica.» — data e assinatura
    $pdf->SetFont($fonte_fe, '', 8);   // o mesmo tamanho da frase «Declaro que…» do modelo
    $pdf->SetXY(108, 237.4); $pdf->Cell(40, 5, pt($data_formatada), 0, 0, 'L');
    if (file_exists('assina.png')) {
        try { $pdf->Image('assina.png', 150, 232.1, 38); } catch (Exception $e) { error_log('FE: assinatura: ' . $e->getMessage()); }
    }

    // Mais de 20 instalações: folha de continuação da secção 5 (mesmas colunas)
    if (count($instalacoes) > count($linhas_y)) {
        $pdf->AddPage();
        $pdf->SetFont($fonte_fe, 'B', 11);
        $pdf->SetXY(15.3, 15); $pdf->Cell(183, 6, pt('FICHA ELETROTÉCNICA - 5. Instalação Elétrica (continuação)'), 0, 1, 'L');
        $pdf->SetFont($fonte_fe, '', 8);
        $pdf->SetX(15.3); $pdf->Cell(183, 5, pt('Requerente: ' . $doc['cliente_nome'] . '   |   Local: ' . $doc['morada']), 0, 1, 'L');
        $cab = ['Tipo', 'Entrada', 'Ramal', 'NIP', 'CPE', 'Andar', 'Fração', 'Tipo utilização individual', 'Entrada', 'kVA', 'F. sim.', 'Alim. kVA'];
        $y = 28;
        $pdf->SetFont($fonte_fe, 'B', 6.5); $pdf->SetFillColor(230, 230, 230);
        foreach ($cols as $c => [$x, $w, $al]) { $pdf->SetXY($x, $y); $pdf->Cell($w, 6, pt($cab[$c]), 1, 0, 'C', true); }
        $y += 6;
        for ($n = count($linhas_y); $n < count($instalacoes); $n++) {
            if ($y > 280) { $pdf->AddPage(); $y = 15; }
            $v = $valoresLinha($instalacoes[$n]);
            foreach ($cols as $c => [$x, $w, $al]) { $pdf->Rect($x, $y, $w, 4.5); $celula($x + 0.2, $y, $w - 0.4, 4.5, $v[$c], $al); }
            $y += 4.5;
        }
    }

    ob_end_clean();
    $pdf->Output('I', 'FE_' . pt($doc['obra_nome']) . '.pdf');
}
// =========================================================================
// DOCUMENTO 4: DECLARAÇÃO DE AUTORIZAÇÃO A TERCEIROS (DAT)
// =========================================================================
elseif ($tipo === 'declaracao_autorizacao') {
    
    $pdf->setSourceFile('dat.pdf'); 
    
    $templateId = $pdf->importPage(1);
    $pdf->useTemplate($templateId, 0, 0, 210);

    $pdf->SetFont('Arial', '', 8);

    if ($doc['instalacao_nova_existente'] === 'Nova') {
        $pdf->SetXY(64, 46); $pdf->Write(0, 'X'); 
    } elseif ($doc['instalacao_nova_existente'] === 'Existente') {
        $pdf->SetXY(104, 46); $pdf->Write(0, 'X'); 
    }

    $cpe_dat = (!empty($instalacoes) && isset($instalacoes[0])) ? $instalacoes[0]['cpe'] : '';
    $pdf->SetXY(125, 46); $pdf->Write(0, pt($cpe_dat)); 

    $pdf->SetXY(64, 53.5);  $pdf->Write(0, pt($doc['morada']));
    $pdf->SetXY(64, 60.5);  $pdf->Write(0, pt($doc['freguesia']));
    $pdf->SetXY(64, 67.5); $pdf->Write(0, pt($doc['concelho']));
    $pdf->SetXY(150, 67.5);  $pdf->Write(0, pt($doc['coordenadas']));

    $pdf->SetXY(39, 87.5);  $pdf->Write(0, pt($doc['cliente_nome']));
    $pdf->SetXY(39, 94.5); $pdf->Write(0, pt($doc['cliente_telefone']));
    $pdf->SetXY(39, 101.7);  $pdf->Write(0, pt($doc['cliente_morada']));
    
    $pdf->SetXY(39, 109);  $pdf->Write(0, pt($doc['cliente_cp']));
    $pdf->SetXY(92, 94.5);  $pdf->Write(0, pt($doc['cliente_email']));
    $pdf->SetXY(154, 87.5); $pdf->Write(0, pt($doc['cliente_nif'])); 

    $pdf->SetXY(89.50, 251); $pdf->Write(0, pt($data_simples)); 

    ob_end_clean();
    $pdf->Output('I', 'DAT_' . pt($doc['obra_nome']) . '.pdf');
}
// =========================================================================
// DOCUMENTO 5: TERMO DE EXPLORAÇÃO EDIFÍCIOS RECEBENDO PÚBLICO (NATIVO)
// =========================================================================
elseif ($tipo === 'exploracao_edificios_publico') {

    $meses_nome = [1=>'janeiro', 2=>'fevereiro', 3=>'março', 4=>'abril', 5=>'maio', 6=>'junho', 7=>'julho', 8=>'agosto', 9=>'setembro', 10=>'outubro', 11=>'novembro', 12=>'dezembro'];

    $pdf->SetMargins(20, 20, 20);
    $pdf->SetAutoPageBreak(true, 20);

    $logo = otimizarImagem('mab.png');
    if ($logo && file_exists($logo)) {
        $pdf->Image($logo, 20, 15, 25);
    }
    
    $pdf->SetY(45); 

    $pdf->SetFont('Arial', 'B', 14);
    $pdf->Cell(0, 10, pt('TERMO DE RESPONSABILIDADE'), 0, 1, 'C');
    $pdf->Ln(6); 

    $prep_obra = obterPreposicao($doc['obra_nome']);

    $pdf->SetFont('Arial', 'B', 11);
    $pdf->Cell(45, 7, pt('Obra:'), 0, 0);
    $pdf->SetFont('Arial', '', 11);
    $pdf->Cell(0, 7, pt($doc['obra_nome']), 0, 1);

    $pdf->SetFont('Arial', 'B', 11);
    $pdf->Cell(45, 7, pt('Processo nº:'), 0, 0);
    $pdf->SetFont('Arial', '', 11);
    $pdf->Cell(0, 7, pt($doc['referencia_termo']), 0, 1);

    $pdf->SetFont('Arial', '', 11);
    $pdf->SetX(65); 
    $pdf->Cell(0, 7, pt('Instalação elétrica ' . $prep_obra . $doc['obra_nome']), 0, 1);
    $pdf->Ln(2);

    $pdf->SetFont('Arial', 'B', 11);
    $pdf->Cell(45, 7, pt('Cliente/Requerente:'), 0, 0);
    $pdf->SetFont('Arial', '', 11);
    $pdf->Cell(0, 7, pt($doc['cliente_nome']), 0, 1);

    $pdf->SetFont('Arial', 'B', 11);
    $pdf->Cell(45, 7, pt('Local da Obra:'), 0, 0);
    
    $pdf->SetFont('Arial', '', 11);
    $local_linha1 = trim($doc['morada']);
    $local_linha2 = trim($doc['concelho'] . ' - ' . $doc['distrito']);

    $pdf->Cell(0, 7, pt($local_linha1), 0, 1);
    $pdf->SetX(65); 
    $pdf->Cell(0, 7, pt($local_linha2), 0, 1);

    $pdf->Ln(8); 

    $texto_1 = "Eu Mário Manuel Martins Abreu, inscrito no colégio de Engenharia Eletrotécnica com o número 60930 e na Direção Geral de Energia e Geologia com o número 56678, portador do cartão de cidadão número 10607554 3ZV6 e contribuinte número 216363217, residente na Rua Damião de Góis, 205 em Braga, declaro que assumo toda a responsabilidade pela exploração da instalação elétrica " . $prep_obra . $doc['obra_nome'] . ".";

    $texto_2 = "Declaro ainda que esta instalação respeita a atual regulamentação - Decreto-Lei nº 226/2005, de 28 de dezembro (Regras Técnicas das Instalações Elétricas de Baixa Tensão) aprovado pela Portaria nº 949A/2006 de 11 de setembro e as demais normas aplicáveis.";

    $pdf->SetFont('Arial', '', 11);
    $pdf->MultiCell(0, 6, pt($texto_1), 0, 'J'); 
    $pdf->Ln(4);
    $pdf->MultiCell(0, 6, pt($texto_2), 0, 'J');

    $pdf->Ln(10); 

    $data_time = strtotime($doc['data_emissao']);
    $dia = date('d', $data_time);
    $mes_extenso = $meses_nome[(int)date('m', $data_time)];
    $ano = date('Y', $data_time);

    $pdf->SetFont('Arial', '', 11);
    $pdf->Cell(0, 6, pt("Braga, $dia de $mes_extenso de $ano"), 0, 1, 'L');
    $pdf->Ln(10); 

    $pdf->SetFont('Arial', 'B', 11);
    $pdf->Cell(0, 6, pt('O Técnico responsável:'), 0, 1, 'C');
    $pdf->Ln(12); 
    
    $y_assinatura = $pdf->GetY();

    $pdf->SetDrawColor(0, 0, 0); 
    $pdf->SetLineWidth(0.3);
    $pdf->Line(60, $y_assinatura, 150, $y_assinatura);

    $assina = otimizarImagem('assina.png');
    if ($assina && file_exists($assina)) {
        $img_width = 40;
        $img_height = 15;
        $x_center = (210 - $img_width) / 2; 
        $y_img = $y_assinatura - $img_height + 2; 
        
        $pdf->Image($assina, $x_center, $y_img, $img_width, $img_height);
    }

    $pdf->SetY($y_assinatura + 2);
    $pdf->Cell(0, 6, pt('(Técnico Responsável)'), 0, 1, 'C');

    $pdf->SetAutoPageBreak(false); 
    $pdf->SetY(-22); 
    
    $pdf->SetDrawColor(180, 180, 180);
    $pdf->SetLineWidth(0.3);
    $pdf->Line(20, $pdf->GetY(), 190, $pdf->GetY());
    $pdf->Ln(2);

    $pdf->SetFont('Arial', '', 8);
    $pdf->SetTextColor(100, 100, 100);

    $pdf->Cell(75, 4, pt('Nome: Mário Manuel Martins Abreu'), 0, 0, 'L');
    $pdf->Cell(40, 4, pt('DGEG: 56678'), 0, 0, 'C');
    $pdf->Cell(55, 4, pt('email: geral@mabreu.pt'), 0, 1, 'R');

    $pdf->Cell(75, 4, pt('NIF/CCidadão: 216 363 217 / 10 607 554'), 0, 0, 'L');
    $pdf->Cell(40, 4, pt('NIPC: 514 414 120'), 0, 0, 'C');
    $pdf->Cell(55, 4, pt('tlm. 912 854 950'), 0, 1, 'R');

    ob_end_clean();
    $pdf->Output('I', 'TermoExploracaoERP_' . pt($doc['obra_nome']) . '.pdf');
}
// =========================================================================
// DOCUMENTO 6 E 7: DECLARAÇÃO ALTERAÇÃO MONOFÁSICO / TRIFÁSICO (NATIVO)
// =========================================================================
elseif ($tipo === 'declaracao_mono_tri' || $tipo === 'declaracao_tri_mono') {

    $is_mono_tri = ($tipo === 'declaracao_mono_tri');
    $meses_nome = [1=>'janeiro', 2=>'fevereiro', 3=>'março', 4=>'abril', 5=>'maio', 6=>'junho', 7=>'julho', 8=>'agosto', 9=>'setembro', 10=>'outubro', 11=>'novembro', 12=>'dezembro'];

    $pdf->SetMargins(20, 20, 20);
    $pdf->SetAutoPageBreak(true, 20);

    // LOGÓTIPO a 80% (16mm)
    $logo = otimizarImagem('mab.png');
    if ($logo && file_exists($logo)) {
        $pdf->Image($logo, 20, 15, 16);
    }
    
    $pdf->SetY(45);

    // Título Principal
    $pdf->SetFont('Arial', 'B', 14);
    $pdf->Cell(0, 10, pt('- DECLARAÇÃO -'), 0, 1, 'C');
    $pdf->Ln(10);

    // Buscar o CPE à primeira instalação do termo
    $cpe = (!empty($instalacoes) && isset($instalacoes[0]['cpe'])) ? $instalacoes[0]['cpe'] : '';
    
    // Construir Morada exata da Obra para encaixar no texto
    $morada_obra = trim($doc['morada']);
    if (!empty($doc['freguesia'])) $morada_obra .= ' - ' . trim($doc['freguesia']);
    if (!empty($doc['concelho'])) $morada_obra .= ' - ' . trim($doc['concelho']);

    // Gerar o texto dinâmico dependendo da escolha
    $texto_alteracao = $is_mono_tri 
        ? "alteração da entrada da instalação de Monofásico para Trifásico, em que foi observada a Repartição de Cargas da Instalação" 
        : "alteração da entrada da instalação de Trifásico para Monofásico, em que foi observada a Repartição de Cargas da Coluna do Edifício";

    $texto = "Eu abaixo-assinado, Mário Manuel Martins Abreu, inscrito na Direção Geral de Energia e Geologia com o n°. 56678 portador do Cartão de Cidadão n°. 10607554 com validade até 25/1/2028, domiciliado na Rua António da Rocha, 22 4700-860 Braga ao serviço da empresa m.Abreu - Instalações Técnicas, Lda., declaro que tomo toda a responsabilidade pela execução das alterações das instalações elétricas da " . $texto_alteracao . ", que " . $doc['cliente_nome'] . " pretende levar a efeito na " . $morada_obra . " CPE " . $cpe . " de acordo com as disposições regulamentares em vigor.";

    $pdf->SetFont('Arial', '', 11);
    // Espaçamento entre linhas a 7 para ficar bonito e legível
    $pdf->MultiCell(0, 7, pt($texto), 0, 'J'); 
    
    $pdf->Ln(15);

    // Data por extenso
    $data_time = strtotime($doc['data_emissao']);
    $dia = date('d', $data_time);
    $mes_extenso = $meses_nome[(int)date('m', $data_time)];
    $ano = date('Y', $data_time);

    $pdf->Cell(0, 6, pt("Braga, $dia de $mes_extenso de $ano"), 0, 1, 'L');
    $pdf->Ln(20);

    // Bloco de Assinaturas e Carimbo
    $y_assinatura = $pdf->GetY();
    
    // Dados da Empresa (Esquerda)
    $pdf->SetFont('Arial', 'B', 10);
    $pdf->Cell(0, 5, pt('m.Abreu - Instalações Técnicas, Lda'), 0, 1, 'L');
    $pdf->SetFont('Arial', '', 9);
    $pdf->Cell(0, 5, pt('Rua Damião de Góis, 205'), 0, 1, 'L');
    $pdf->Cell(0, 5, pt('4700-028 Braga'), 0, 1, 'L');
    $pdf->Cell(0, 5, pt('NIPC: 514 414 120'), 0, 1, 'L');
    
    // Linha de assinatura
    $pdf->Ln(10);
    $y_linha = $pdf->GetY();
    $pdf->SetDrawColor(0, 0, 0); 
    $pdf->SetLineWidth(0.3);
    $pdf->Line(20, $y_linha, 80, $y_linha);

    // Imagem da Assinatura
    $assina = otimizarImagem('assina.png');
    if ($assina && file_exists($assina)) {
        // Encostar a assinatura em cima da linha
        $pdf->Image($assina, 30, $y_linha - 13, 35, 12);
    }

    // Identificação do Técnico
    $pdf->SetY($y_linha + 2);
    $pdf->SetFont('Arial', 'B', 10);
    $pdf->Cell(60, 5, pt('Técnico Responsável'), 0, 1, 'C');
    $pdf->SetFont('Arial', '', 9);
    $pdf->Cell(60, 5, pt('(Eng. Mário Abreu)'), 0, 1, 'C');
    $pdf->Cell(60, 5, pt('(DGEG 56678)'), 0, 1, 'C');

    ob_end_clean();
    $nome_doc = $is_mono_tri ? 'Mono_Tri' : 'Tri_Mono';
    $pdf->Output('I', 'Declaracao_' . $nome_doc . '_' . pt($doc['obra_nome']) . '.pdf');
}
// =========================================================================
// DECLARAÇÃO DE CONFORMIDADE DA EXECUÇÃO (Anexo 2, DGEG — art.º 7.º do DL 96/2017)
// Base: DC.pdf na raiz do servidor (secções 2a e 2b já vêm preenchidas no modelo, com as assinaturas).
// Preenchem-se por cima: 1 Promotor, 3 Imóvel, 4 Instalação (NIP, CPE, com projeto, nova) e as datas.
// Coordenadas em mm, medidas no próprio DC.pdf (A4 vertical).
// =========================================================================
elseif ($tipo === 'declaracao_conformidade') {

    try {
        $pdf->setSourceFile('DC.pdf');
        $templateId = $pdf->importPage(1);
    } catch (Exception $e) {
        ob_end_clean();
        die("Erro: não foi possível abrir o modelo DC.pdf. Confirme que está na raiz do servidor e que é a versão compatível "
          . "(os PDFs criados com «Microsoft Print to PDF» têm de ser convertidos para poderem ser usados como modelo).");
    }
    $pdf->useTemplate($templateId, 0, 0, 210);

    // Escreve o texto numa célula do formulário (centrado na vertical). Se não couber, reduz a letra
    // até 6 pt; se mesmo assim não couber, divide em duas linhas.
    $celula = function ($x, $y, $w, $texto, $alinh = 'L') use ($pdf) {
        $txt = pt(trim(preg_replace('/\s+/', ' ', (string)$texto)));
        if ($txt === '') return;
        $tam = 9;
        $pdf->SetFont('Arial', '', $tam);
        while ($tam > 6 && $pdf->GetStringWidth($txt) > $w - 1.5) { $tam -= 0.5; $pdf->SetFont('Arial', '', $tam); }
        if ($pdf->GetStringWidth($txt) <= $w - 1.5) {
            $pdf->SetXY($x, $y); $pdf->Cell($w, 5.2, $txt, 0, 0, $alinh);
        } else {
            $pdf->SetFont('Arial', '', 6);
            $pdf->SetXY($x, $y + 0.1); $pdf->MultiCell($w, 2.5, $txt, 0, $alinh);
        }
        $pdf->SetFont('Arial', '', 9);
    };

    // 1 — Promotor / Entidade Exploradora (o cliente do termo)
    $celula(44.2, 49.8, 140.7, $doc['cliente_nome']);
    $celula(44.2, 55.0, 22.9, $doc['cliente_telefone']);
    $celula(82.6, 55.0, 64.8, $doc['cliente_email']);
    $celula(162.6, 55.0, 22.3, $doc['cliente_nif']);

    // 3 — Identificação do imóvel
    $celula(44.9, 160.2, 140.0, $doc['morada']);
    $celula(44.9, 165.4, 140.0, $doc['freguesia']);
    $celula(44.9, 170.6, 60.3, $doc['concelho']);
    $celula(122.7, 170.6, 62.2, $doc['distrito']);
    $celula(71.4, 175.7, 113.5, $doc['tipo_estabelecimento']);

    // 4 — Identificação da instalação elétrica (todas as instalações do termo)
    $nips = array_values(array_unique(array_filter(array_map('trim', array_column($instalacoes, 'nip')))));
    $cpes = array_values(array_unique(array_filter(array_map('trim', array_column($instalacoes, 'cpe')))));
    $celula(44.5, 190.6, 50.5, implode(', ', $nips));
    $celula(44.5, 195.8, 100.6, implode(', ', $cpes));
    $pdf->SetFont('Arial', 'B', 10);
    if (($doc['com_projeto'] ?? '') === 'Sim') { $pdf->SetXY(137.6, 190.6); $pdf->Cell(7.2, 5.2, 'X', 0, 0, 'C'); }
    if (($doc['instalacao_nova_existente'] ?? '') === 'Nova') { $pdf->SetXY(178.1, 190.6); $pdf->Cell(6.8, 5.2, 'X', 0, 0, 'C'); }

    // Datas (sobre os traços «__ / __ / ____»): técnico responsável e entidade instaladora
    $ts = strtotime($doc['data_emissao'] ?: 'now');
    $dia = date('d', $ts); $mes = date('m', $ts); $ano = date('Y', $ts);
    $pdf->SetFont('Arial', '', 9);
    foreach ([[28.6, 32.1, 35.0, 38.6, 41.5, 48.5, 239.2], [108.9, 112.4, 115.3, 118.9, 121.8, 128.9, 230.6]] as $d) {
        [$d0, $d1, $m0, $m1, $a0, $a1, $yy] = $d;
        $pdf->SetXY($d0, $yy); $pdf->Cell($d1 - $d0, 4, $dia, 0, 0, 'C');
        $pdf->SetXY($m0, $yy); $pdf->Cell($m1 - $m0, 4, $mes, 0, 0, 'C');
        $pdf->SetXY($a0, $yy); $pdf->Cell($a1 - $a0, 4, $ano, 0, 0, 'C');
    }

    ob_end_clean();
    $pdf->Output('I', 'Declaracao_Conformidade_' . pt($doc['obra_nome']) . '.pdf');
}
else {
    ob_end_clean();
    die("Erro: Tipo de documento desconhecido.");
}
?>