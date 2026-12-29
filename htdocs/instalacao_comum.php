<?php
// =====================================================================
// INSTALAÇÕES — funções comuns (fichas CCTV, Alarme de Intrusão e SCIE: SADI, Iluminação de Emergência, Sinalização)
// - Uma «instalação» é um registo da tabela obras com tipo = 'Instalação' (aparece em Obras com essa etiqueta).
// - Morada da instalação em 3 campos: morada (com GPS), código postal (0000-000) e concelho (lista de Portugal).
// - Nunca perder dados: antes de mudar a morada de uma obra/instalação fica uma cópia em obras_arquivo.
// =====================================================================

// Concelhos de Portugal (308): Braga primeiro, depois por ordem alfabética.
// Os nomes repetidos levam a região: Calheta (Açores/Madeira), Lagoa (Açores/Faro).
function concelhosPortugal() {
    static $lista = null;
    if ($lista === null) $lista = explode('|', 'Braga|Abrantes|Águeda|Aguiar da Beira|Alandroal|Albergaria-a-Velha|Albufeira|Alcácer do Sal|Alcanena|Alcobaça|Alcochete|Alcoutim|Alenquer|Alfândega da Fé|Alijó|Aljezur|Aljustrel|Almada|Almeida|Almeirim|Almodôvar|Alpiarça|Alter do Chão|Alvaiázere|Alvito|Amadora|Amarante|Amares|Anadia|Angra do Heroísmo|Ansião|Arcos de Valdevez|Arganil|Armamar|Arouca|Arraiolos|Arronches|Arruda dos Vinhos|Aveiro|Avis|Azambuja|Baião|Barcelos|Barrancos|Barreiro|Batalha|Beja|Belmonte|Benavente|Bombarral|Borba|Boticas|Bragança|Cabeceiras de Basto|Cadaval|Caldas da Rainha|Calheta (Açores)|Calheta (Madeira)|Câmara de Lobos|Caminha|Campo Maior|Cantanhede|Carrazeda de Ansiães|Carregal do Sal|Cartaxo|Cascais|Castanheira de Pera|Castelo Branco|Castelo de Paiva|Castelo de Vide|Castro Daire|Castro Marim|Castro Verde|Celorico da Beira|Celorico de Basto|Chamusca|Chaves|Cinfães|Coimbra|Condeixa-a-Nova|Constância|Coruche|Corvo|Covilhã|Crato|Cuba|Elvas|Entroncamento|Espinho|Esposende|Estarreja|Estremoz|Évora|Fafe|Faro|Felgueiras|Ferreira do Alentejo|Ferreira do Zêzere|Figueira da Foz|Figueira de Castelo Rodrigo|Figueiró dos Vinhos|Fornos de Algodres|Freixo de Espada à Cinta|Fronteira|Funchal|Fundão|Gavião|Góis|Golegã|Gondomar|Gouveia|Grândola|Guarda|Guimarães|Horta|Idanha-a-Nova|Ílhavo|Lagoa (Açores)|Lagoa (Faro)|Lagos|Lajes das Flores|Lajes do Pico|Lamego|Leiria|Lisboa|Loulé|Loures|Lourinhã|Lousã|Lousada|Mação|Macedo de Cavaleiros|Machico|Madalena|Mafra|Maia|Mangualde|Manteigas|Marco de Canaveses|Marinha Grande|Marvão|Matosinhos|Mealhada|Mêda|Melgaço|Mértola|Mesão Frio|Mira|Miranda do Corvo|Miranda do Douro|Mirandela|Mogadouro|Moimenta da Beira|Moita|Monção|Monchique|Mondim de Basto|Monforte|Montalegre|Montemor-o-Novo|Montemor-o-Velho|Montijo|Mora|Mortágua|Moura|Mourão|Murça|Murtosa|Nazaré|Nelas|Nisa|Nordeste|Óbidos|Odemira|Odivelas|Oeiras|Oleiros|Olhão|Oliveira de Azeméis|Oliveira de Frades|Oliveira do Bairro|Oliveira do Hospital|Ourém|Ourique|Ovar|Paços de Ferreira|Palmela|Pampilhosa da Serra|Paredes|Paredes de Coura|Pedrógão Grande|Penacova|Penafiel|Penalva do Castelo|Penamacor|Penedono|Penela|Peniche|Peso da Régua|Pinhel|Pombal|Ponta Delgada|Ponta do Sol|Ponte da Barca|Ponte de Lima|Ponte de Sor|Portalegre|Portel|Portimão|Porto|Porto de Mós|Porto Moniz|Porto Santo|Póvoa de Lanhoso|Póvoa de Varzim|Povoação|Praia da Vitória|Proença-a-Nova|Redondo|Reguengos de Monsaraz|Resende|Ribeira Brava|Ribeira de Pena|Ribeira Grande|Rio Maior|Sabrosa|Sabugal|Salvaterra de Magos|Santa Comba Dão|Santa Cruz|Santa Cruz da Graciosa|Santa Cruz das Flores|Santa Maria da Feira|Santa Marta de Penaguião|Santana|Santarém|Santiago do Cacém|Santo Tirso|São Brás de Alportel|São João da Madeira|São João da Pesqueira|São Pedro do Sul|São Roque do Pico|São Vicente|Sardoal|Sátão|Seia|Seixal|Sernancelhe|Serpa|Sertã|Sesimbra|Setúbal|Sever do Vouga|Silves|Sines|Sintra|Sobral de Monte Agraço|Soure|Sousel|Tábua|Tabuaço|Tarouca|Tavira|Terras de Bouro|Tomar|Tondela|Torre de Moncorvo|Torres Novas|Torres Vedras|Trancoso|Trofa|Vagos|Vale de Cambra|Valença|Valongo|Valpaços|Velas|Vendas Novas|Viana do Alentejo|Viana do Castelo|Vidigueira|Vieira do Minho|Vila de Rei|Vila do Bispo|Vila do Conde|Vila do Porto|Vila Flor|Vila Franca de Xira|Vila Franca do Campo|Vila Nova da Barquinha|Vila Nova de Cerveira|Vila Nova de Famalicão|Vila Nova de Foz Côa|Vila Nova de Gaia|Vila Nova de Paiva|Vila Nova de Poiares|Vila Pouca de Aguiar|Vila Real|Vila Real de Santo António|Vila Velha de Ródão|Vila Verde|Vila Viçosa|Vimioso|Vinhais|Viseu|Vizela|Vouzela');
    return $lista;
}

// Colunas novas em obras (criadas uma só vez)
function instalacaoColunas($pdo) {
    try {
        $pdo->exec("ALTER TABLE obras ADD COLUMN IF NOT EXISTS tipo VARCHAR(20) NULL");
        $pdo->exec("ALTER TABLE obras ADD COLUMN IF NOT EXISTS codigo_postal VARCHAR(8) NULL");
        $pdo->exec("ALTER TABLE obras ADD COLUMN IF NOT EXISTS concelho VARCHAR(80) NULL");
    } catch (Exception $e) { error_log('instalacao_comum.php (colunas): ' . $e->getMessage()); }
}

// Lê e valida os 3 campos da morada vindos do formulário ($prefixo: ex. 'inst_' → inst_morada, inst_cp, inst_concelho)
function instalacaoMoradaPost($prefixo = 'inst_') {
    $morada = trim((string)($_POST[$prefixo . 'morada'] ?? ''));
    $cp = trim((string)($_POST[$prefixo . 'cp'] ?? ''));
    $concelho = trim((string)($_POST[$prefixo . 'concelho'] ?? ''));
    if ($cp !== '' && !preg_match('/^\d{4}-\d{3}$/', $cp)) throw new Exception("O código postal tem de ter o formato 0000-000 (só números).");
    if ($concelho !== '' && !in_array($concelho, concelhosPortugal(), true)) throw new Exception("Escolha o concelho da lista.");
    return ['morada' => $morada, 'cp' => $cp, 'concelho' => $concelho];
}

// Morada numa só linha, para os PDF: "Rua X, 12, 4700-000 Braga"
function instalacaoMoradaLinha($morada, $cp, $concelho) {
    $fim = trim(trim((string)$cp) . ' ' . preg_replace('/\s*\((Açores|Madeira|Faro)\)$/u', '', trim((string)$concelho)));
    return trim(implode(', ', array_filter([trim((string)$morada), $fim], 'strlen')));
}

// Atualiza a morada de uma obra/instalação (só se mudou), guardando antes uma cópia em obras_arquivo
function instalacaoAtualizarMorada($pdo, $id_obra, $m) {
    $st = $pdo->prepare("SELECT * FROM obras WHERE id = ?"); $st->execute([(int)$id_obra]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    if (!$o) return;
    if ((string)($o['morada'] ?? '') === $m['morada'] && (string)($o['codigo_postal'] ?? '') === $m['cp'] && (string)($o['concelho'] ?? '') === $m['concelho']) return;
    try {
        $pdo->prepare("INSERT INTO obras_arquivo (id_obra, acao, dados_json, arquivado_por, arquivado_em) VALUES (?, 'morada_alterada', ?, ?, NOW())")
            ->execute([(int)$id_obra, json_encode($o, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), (int)($_SESSION['user_id'] ?? 0)]);
    } catch (Exception $e) { error_log('instalacao_comum.php (arquivo): ' . $e->getMessage()); }
    $pdo->prepare("UPDATE obras SET morada = ?, codigo_postal = ?, concelho = ? WHERE id = ?")
        ->execute([$m['morada'] ?: null, $m['cp'] ?: null, $m['concelho'] ?: null, (int)$id_obra]);
}

// Campos da morada (HTML). Inclui o botão de GPS e a máscara do código postal (ver instalacaoMoradaJs()).
function instalacaoMoradaHtml($morada, $cp, $concelho, $prefixo = 'inst_') {
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $op = '<option value="">-- Escolha o concelho --</option>';
    foreach (concelhosPortugal() as $i => $c) {
        $op .= '<option value="' . $h($c) . '"' . ($c === $concelho ? ' selected' : '') . ($i === 0 ? ' style="font-weight:bold;"' : '') . '>' . $h($c) . '</option>';
        if ($i === 0) $op .= '<option disabled>──────────</option>';
    }
    return '<div class="inst-morada" style="display:grid; grid-template-columns: 2fr 130px 1fr; gap:12px;">'
        . '<div class="form-group"><label>Morada da instalação</label><div style="display:flex; gap:8px;">'
        . '<input type="text" name="' . $prefixo . 'morada" id="' . $prefixo . 'morada" value="' . $h($morada) . '" style="flex:1; min-width:0;" placeholder="Rua, número, andar">'
        . '<button type="button" onclick="instalacaoGps(\'' . $prefixo . '\')" title="Obter a morada pela localização atual (GPS)" style="background:#2980b9; color:#fff; border:none; border-radius:6px; width:42px; cursor:pointer; font-size:16px;"><i class="fa-solid fa-location-crosshairs"></i></button>'
        . '</div></div>'
        . '<div class="form-group"><label>Código postal</label><input type="text" name="' . $prefixo . 'cp" id="' . $prefixo . 'cp" value="' . $h($cp) . '" inputmode="numeric" maxlength="8" pattern="[0-9]{4}-[0-9]{3}" placeholder="0000-000" title="Formato 0000-000" oninput="instalacaoMascaraCp(this)"></div>'
        . '<div class="form-group"><label>Concelho</label><select name="' . $prefixo . 'concelho" id="' . $prefixo . 'concelho">' . $op . '</select></div>'
        . '</div>'
        . '<style>@media (max-width: 768px) { .inst-morada { grid-template-columns: 1fr !important; } }</style>';
}

// JavaScript dos campos da morada (incluir uma vez na página)
function instalacaoMoradaJs() {
    $lista = json_encode(concelhosPortugal(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    return <<<JS
<script>
// Código postal: só números, com o hífen no sítio (0000-000)
function instalacaoMascaraCp(el) {
    const d = el.value.replace(/\D/g, '').slice(0, 7);
    el.value = d.length > 4 ? d.slice(0, 4) + '-' + d.slice(4) : d;
}
// Escolhe o concelho na lista a partir de um nome (sem ligar a acentos nem maiúsculas)
function instalacaoEscolherConcelho(prefixo, nome) {
    if (!nome) return;
    const norm = s => String(s).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/^(municipio|concelho) de /, '').trim();
    const alvo = norm(nome);
    const sel = document.getElementById(prefixo + 'concelho');
    const op = [...sel.options].find(o => o.value && norm(o.value.replace(/\s*\(.*\)$/, '')) === alvo);
    if (op) sel.value = op.value;
}
// Preenche os 3 campos de uma vez (ex.: ao escolher uma instalação já existente)
function instalacaoPreencher(prefixo, morada, cp, concelho) {
    document.getElementById(prefixo + 'morada').value = morada || '';
    document.getElementById(prefixo + 'cp').value = cp || '';
    document.getElementById(prefixo + 'concelho').value = '';
    if (concelho) { document.getElementById(prefixo + 'concelho').value = concelho; if (!document.getElementById(prefixo + 'concelho').value) instalacaoEscolherConcelho(prefixo, concelho); }
}
// GPS: obtém a morada, o código postal e o concelho a partir da localização atual
function instalacaoGps(prefixo) {
    const inp = document.getElementById(prefixo + 'morada');
    if (!navigator.geolocation) { alert('O seu navegador não suporta geolocalização.'); return; }
    const antes = inp.value; inp.value = 'A obter localização...'; inp.disabled = true;
    navigator.geolocation.getCurrentPosition(async pos => {
        const lat = pos.coords.latitude, lon = pos.coords.longitude;
        try {
            const r = await fetch('https://nominatim.openstreetmap.org/reverse?format=json&addressdetails=1&accept-language=pt&lat=' + lat + '&lon=' + lon);
            const j = await r.json(); const a = j.address || {};
            const rua = [a.road || a.pedestrian || a.footway || '', a.house_number || ''].filter(Boolean).join(', ');
            const local = a.village || a.suburb || a.hamlet || a.neighbourhood || '';
            inp.value = [rua, local].filter(Boolean).join(', ') || (j.display_name || (lat.toFixed(6) + ', ' + lon.toFixed(6)));
            if (a.postcode && /^\d{4}-?\d{3}$/.test(a.postcode)) { const c = document.getElementById(prefixo + 'cp'); c.value = a.postcode; instalacaoMascaraCp(c); }
            instalacaoEscolherConcelho(prefixo, a.municipality || a.city || a.town || a.county || '');
        } catch (e) { inp.value = lat.toFixed(6) + ', ' + lon.toFixed(6); }
        inp.disabled = false;
    }, err => { inp.value = antes; inp.disabled = false; alert('Não foi possível obter a localização: ' + err.message); }, { enableHighAccuracy: true, timeout: 15000 });
}
</script>
JS;
}

// REGRA DE OURO 6: numerador global — o número só é reservado no momento de gravar (dentro da transação),
// para dois registos abertos ao mesmo tempo nunca ficarem com o mesmo número e o contador nunca andar para trás
function instalacaoNumeroProjeto($pdo) {
    $ano = date('y');
    $ultima = $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'ultimo_numero_projeto' FOR UPDATE")->fetchColumn();
    $n = ($ultima && substr($ultima, 0, 2) === $ano) ? (int)$ultima + 1 : (int)($ano . '0100');
    if ($n < (int)($ano . '0100')) $n = (int)($ano . '0100');
    $n = (string)$n;
    $pdo->prepare("INSERT INTO configuracoes (chave, valor) VALUES ('ultimo_numero_projeto', ?) ON DUPLICATE KEY UPDATE valor = ?")->execute([$n, $n]);
    return $n;
}

// Todas as obras/instalações (para o seletor, filtrado por cliente no browser)
function instalacaoLista($pdo) {
    return $pdo->query("SELECT id, id_cliente, nome, morada, codigo_postal, concelho, referencia_obra, (SELECT c_r.nome FROM clientes c_r WHERE c_r.id = obras.id_cliente) AS cliente_nome FROM obras ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
}

// Gravação: devolve [id_obra, referência, nome da instalação]. Lê $_POST['id_obra'] ('nova' ou id) e $_POST['nome_obra'].
// - Nova instalação: criada em obras (tipo 'Instalação'); ficha nova → número novo, ficha antiga → número que já tinha.
// - Instalação existente: tem de ser do cliente; a ficha já gravada mantém o seu número; a morada da instalação é atualizada.
// Chamar dentro da transação.
function instalacaoResolver($pdo, $ref_atual, $id_cliente, $mi, $data, $origem) {
    $ref_atual = trim((string)$ref_atual);
    $id_obra_post = (string)($_POST['id_obra'] ?? '');
    if ($id_obra_post === 'nova' || ($_POST['id_cliente'] ?? '') === 'novo') {
        $nome = trim((string)($_POST['nome_obra'] ?? ''));
        if ($nome === '') throw new Exception("Indique o nome da nova instalação.");
        $ref = $ref_atual !== '' ? $ref_atual : instalacaoNumeroProjeto($pdo);
        $pdo->prepare("INSERT INTO obras (id_cliente, nome, referencia_obra, morada, codigo_postal, concelho, data_inicio, estado, tipo) VALUES (?, ?, ?, ?, ?, ?, ?, 'Em Curso', 'Instalação')")
            ->execute([$id_cliente, $nome, $ref, $mi['morada'] ?: null, $mi['cp'] ?: null, $mi['concelho'] ?: null, $data ?: date('Y-m-d')]);
        $id_obra = (int)$pdo->lastInsertId();
        if (function_exists('registrarLog')) registrarLog($pdo, "Criou a Instalação Nº $ref via $origem", "Obras");
        return [$id_obra, $ref, $nome];
    }
    $id_obra = filter_var($id_obra_post, FILTER_VALIDATE_INT);
    if (!$id_obra) throw new Exception("Escolha a instalação (ou crie uma nova).");
    $st = $pdo->prepare("SELECT nome, referencia_obra, id_cliente FROM obras WHERE id = ?"); $st->execute([$id_obra]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    if (!$o || (int)$o['id_cliente'] !== (int)$id_cliente) throw new Exception("A instalação escolhida não pertence a este cliente.");
    $ref = trim((string)$o['referencia_obra']);
    if ($ref_atual !== '') {
        if ($ref === '') $pdo->prepare("UPDATE obras SET referencia_obra = ? WHERE id = ?")->execute([$ref_atual, $id_obra]);
        $ref = $ref_atual;
    } elseif ($ref === '') {
        $ref = instalacaoNumeroProjeto($pdo);
        $pdo->prepare("UPDATE obras SET referencia_obra = ? WHERE id = ?")->execute([$ref, $id_obra]);
    }
    instalacaoAtualizarMorada($pdo, $id_obra, $mi);
    return [$id_obra, $ref, $o['nome']];
}

// Seletor «Instalação *» + nome da nova instalação (HTML). O cliente tem de estar no <select id="select_cliente">.
function instalacaoSeletorHtml($nome_atual) {
    return '<div class="form-group"><label>Instalação *</label><select name="id_obra" id="sel_obra" data-pesquisa-obra required onchange="aoMudarInstalacao()"></select>'
        . '<small style="color:#95a5a6; font-size:11px; margin-top:3px;">Fica também em Obras, com o mesmo número.</small></div>'
        . '<div class="form-group" id="box_nova_inst"><label>Nome da nova instalação *</label><input type="text" name="nome_obra" id="nome_inst" value="'
        . htmlspecialchars((string)$nome_atual, ENT_QUOTES, 'UTF-8') . '" placeholder="Ex.: Moradia Silva"></div>';
}

// JavaScript do seletor (incluir uma vez, depois de instalacaoMoradaJs()). $pre: id da instalação atual ou 'nova'.
function instalacaoSeletorJs($obras, $pre) {
    $dados = json_encode(array_map(fn($o) => ['id' => (int)$o['id'], 'c' => (int)$o['id_cliente'], 'n' => $o['nome'], 'm' => $o['morada'] ?? '',
        'cp' => $o['codigo_postal'] ?? '', 'co' => $o['concelho'] ?? '', 'r' => $o['referencia_obra'] ?? '', 'cl' => $o['cliente_nome'] ?? ''], $obras), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    $pre = json_encode((string)$pre);
    return <<<JS
<script>
const OBRAS = $dados;
let obraPre = $pre;
function preencherInstalacoes() {
    const cli = document.getElementById('select_cliente').value;
    const sel = document.getElementById('sel_obra');
    const atual = sel.value || obraPre;
    sel.innerHTML = '';
    const add = (v, t) => { const o = document.createElement('option'); o.value = v; o.textContent = t; sel.appendChild(o); return o; };
    add('', cli ? '-- Selecione --' : '-- Escolha primeiro o cliente --');
    if (cli) {
        add('nova', '+ Nova instalação').style.fontWeight = 'bold';
        OBRAS.filter(o => String(o.c) === cli).forEach(o => add(o.id, obraRotulo(o.r, o.cl, o.n)));   // nº | cliente | instalação
    }
    if (cli === 'novo') sel.value = 'nova';
    else if ([...sel.options].some(o => o.value === String(atual))) sel.value = String(atual);
    obraPre = '';
    aoMudarInstalacao(true);
}
function aoMudarInstalacao(inicial) {
    const v = document.getElementById('sel_obra').value;
    document.getElementById('box_nova_inst').style.display = (v === 'nova') ? '' : 'none';
    document.getElementById('nome_inst').required = (v === 'nova');
    if (inicial === true) return;   // ao abrir a página fica a morada que a ficha já tem
    const o = OBRAS.find(x => String(x.id) === v);
    if (o && (o.m || o.cp || o.co)) instalacaoPreencher('inst_', o.m, o.cp, o.co);
}
// Ao mudar o cliente: lista as instalações dele e, numa instalação nova ainda sem morada, propõe a morada do cliente
function instalacaoAoMudarCliente() {
    preencherInstalacoes();
    const op = document.getElementById('select_cliente').selectedOptions[0];
    if (op && op.value && op.value !== 'novo' && document.getElementById('sel_obra').value === 'nova' && document.getElementById('inst_morada').value.trim() === '') {
        instalacaoPreencher('inst_', op.dataset.morada || '', op.dataset.cp || '', '');
        instalacaoEscolherConcelho('inst_', op.dataset.cidade || '');
    }
}
document.addEventListener('DOMContentLoaded', preencherInstalacoes);
</script>
JS;
}
