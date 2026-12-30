<?php
/**
 * REGRA DE OURO: FUNÇÕES GLOBAIS DO SISTEMA
 * Este ficheiro centraliza funções usadas em várias páginas.
 */

// 1. FUNÇÃO DE LOGS (Que estava como "fantasma" nos outros ficheiros)
function registrarLog($pdo, $acao, $modulo) {
    // Por enquanto retorna true para não dar erro.
    // No futuro, se quiseres, podemos fazer com que isto grave numa tabela 'logs' na base de dados!
    return true;
}

// 2. MOTOR DE SEGURANÇA CSRF: Gera um token único
function gerar_csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        // Gera uma string aleatória muito segura
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// 3. MOTOR DE SEGURANÇA CSRF: Valida o token submetido
function validar_csrf_token($token_submetido) {
    if (empty($_SESSION['csrf_token']) || empty($token_submetido) || !is_string($token_submetido)) {
        return false;
    }
    // Compara o token da sessão com o que veio do formulário
    return hash_equals($_SESSION['csrf_token'], $token_submetido);
}

// 4. JSON SEGURO: Codifica dados para JSON sem escapar acentos/barras,
// e sem rebentar se algum texto tiver um carater inválido
function safe_json_encode($data) {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    return $json !== false ? $json : json_encode([]);
}

// =====================================================================
// 5. FUNÇÕES COMUNS (antes estavam repetidas em várias páginas)
// =====================================================================

// NIF português (algarismo de controlo). Vazio é aceite, a não ser que $vazio_ok = false (campo obrigatório).
// 999999990 (consumidor final) e 666666666 (NIF desconhecido) são aceites.
if (!function_exists('validarNIF')) {
    function validarNIF($nif, $vazio_ok = true) {
        $nif = preg_replace('/[^0-9]/', '', (string)$nif);
        if ($nif === '') return (bool)$vazio_ok;
        if ($nif === '999999990' || $nif === '666666666') return true;
        if (strlen($nif) !== 9 || $nif[0] === '0') return false;
        $soma = 0;
        for ($i = 0; $i < 8; $i++) $soma += (int)$nif[$i] * (9 - $i);
        $resto = $soma % 11;
        $controlo = ($resto < 2) ? 0 : 11 - $resto;
        return $controlo === (int)$nif[8];
    }
}

// A tabela existe na base de dados?
if (!function_exists('tabelaExiste')) {
    function tabelaExiste($pdo, $tabela) {
        try {
            return (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($tabela))->fetchColumn();
        } catch (Exception $e) {
            return false;
        }
    }
}

// Data AAAA-MM-DD → DD/MM/AAAA (vazia → $vazio)
if (!function_exists('dataPT')) {
    function dataPT($d, $vazio = '') {
        return !empty($d) ? date('d/m/Y', strtotime($d)) : $vazio;
    }
}

// Número à portuguesa: 1 234,56 (vazio fica vazio)
if (!function_exists('formatNumberToPT')) {
    function formatNumberToPT($num, $dec = 2) {
        if ($num === null || $num === '') return '';
        return number_format((float)$num, $dec, ',', ' ');
    }
}

// Horas decimais → «2h 30m»
if (!function_exists('formatHoras')) {
    function formatHoras($horas_dec) {
        $horas_dec = (float)$horas_dec;
        $h = floor($horas_dec);
        $m = round(($horas_dec - $h) * 60);
        if ($m == 60) { $h++; $m = 0; }
        return $h . 'h ' . str_pad($m, 2, '0', STR_PAD_LEFT) . 'm';
    }
}
