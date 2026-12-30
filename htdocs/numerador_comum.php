<?php
// =====================================================================
// REGRA DE OURO 6: NUMERADOR GLOBAL (visita → orçamento → obra → termo → vistoria → instalação)
// Formato AA + sequência (ex.: 260123), mínimo AA0100. O último número usado fica em
// configuracoes.ultimo_numero_projeto. Todas as páginas usam estas funções (uma só regra):
//   numeroProjetoSugerido($pdo)              número a mostrar num registo novo (não gasta o número)
//   numeroProjetoReservar($pdo)              gasta o número seguinte, no momento de gravar
//   numeroProjetoConfirmar($pdo, $n, $sug)   ao gravar um número escrito/mostrado no formulário:
//        - se é o número sugerido e entretanto outra pessoa já o gastou, devolve o seguinte livre;
//        - se é maior que o último, passa a ser o último (o contador nunca anda para trás);
//        - se é um número já existente (ex.: o da obra), fica igual.
//   numeroProjetoCampoSugerido($n)            <input hidden> para pôr no formulário junto ao número
// O contador é lido com SELECT … FOR UPDATE dentro de uma transação: dois registos gravados ao mesmo
// tempo nunca ficam com o mesmo número novo.
// =====================================================================

if (!function_exists('numeroProjetoProximo')) {

    function numeroProjetoProximo($ultima) {
        $ano = date('y');
        $minimo = (int)($ano . '0100');
        $ultima = trim((string)$ultima);
        $n = ($ultima !== '' && substr($ultima, 0, 2) === $ano) ? max((int)$ultima + 1, $minimo) : $minimo;
        return (string)$n;
    }

    function numeroProjetoSugerido($pdo) {
        try {
            $ultima = $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'ultimo_numero_projeto' LIMIT 1")->fetchColumn();
        } catch (Exception $e) { $ultima = ''; }
        return numeroProjetoProximo($ultima);
    }

    // Executa $fn dentro de uma transação (a que já existir, ou uma própria)
    function numeroProjetoEmTransacao($pdo, callable $fn) {
        $propria = !$pdo->inTransaction();
        if ($propria) $pdo->beginTransaction();
        try {
            $r = $fn();
            if ($propria) $pdo->commit();
            return $r;
        } catch (Exception $e) {
            if ($propria && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    function numeroProjetoLerBloqueado($pdo) {
        $v = $pdo->query("SELECT valor FROM configuracoes WHERE chave = 'ultimo_numero_projeto' LIMIT 1 FOR UPDATE")->fetchColumn();
        return $v === false ? '' : (string)$v;
    }

    function numeroProjetoGravar($pdo, $n) {
        $pdo->prepare("INSERT INTO configuracoes (chave, valor) VALUES ('ultimo_numero_projeto', ?) ON DUPLICATE KEY UPDATE valor = ?")->execute([$n, $n]);
    }

    function numeroProjetoReservar($pdo) {
        return numeroProjetoEmTransacao($pdo, function () use ($pdo) {
            $n = numeroProjetoProximo(numeroProjetoLerBloqueado($pdo));
            numeroProjetoGravar($pdo, $n);
            return $n;
        });
    }

    function numeroProjetoConfirmar($pdo, $numero, $sugerido = null) {
        $numero = trim((string)$numero);
        $sugerido = ($sugerido === null) ? null : trim((string)$sugerido);
        return numeroProjetoEmTransacao($pdo, function () use ($pdo, $numero, $sugerido) {
            $ultima = numeroProjetoLerBloqueado($pdo);
            // Ficou o número novo sugerido, mas alguém já o gastou entretanto → o seguinte livre
            if ($numero === '' || ($sugerido !== null && $sugerido !== '' && $numero === $sugerido && ctype_digit($ultima) && (int)$ultima >= (int)$numero)) {
                $numero = numeroProjetoProximo($ultima);
            }
            // Número novo (maior que o último) → passa a ser o último; números antigos/da obra ficam como estão
            if (ctype_digit($numero) && strlen($numero) === 6 && (!ctype_digit($ultima) || (int)$numero > (int)$ultima)) {
                numeroProjetoGravar($pdo, $numero);
            }
            return $numero;
        });
    }

    function numeroProjetoCampoSugerido($n) {
        return '<input type="hidden" name="numero_sugerido" value="' . htmlspecialchars((string)$n, ENT_QUOTES) . '">';
    }
}
