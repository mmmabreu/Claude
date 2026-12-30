<?php
// =====================================================================
// FUNÇÕES COMUNS DOS PDF (FPDF) — uma só cópia para todo o site
//   pt($texto)                          texto UTF-8 → windows-1252 (o que o FPDF entende)
//   otimizarImagem($ficheiro, $largura) cópia reduzida de uma imagem (logótipo, assinatura, PSP)
// Este ficheiro não pode enviar nada para o ecrã (REGRA DE OURO 4: PDFs limpos) — por isso não tem a etiqueta de fecho do PHP no fim.
// =====================================================================

if (!function_exists('pt')) {
    function pt($texto) {
        $texto = (string)($texto ?? '');
        // Símbolos que não existem no windows-1252 (sairiam como "?")
        $texto = str_replace(['Ω', 'φ', '≤', '≥', '√', '−'], ['Ohm', 'fi', '<=', '>=', 'raiz', '-'], $texto);
        return mb_convert_encoding($texto, 'windows-1252', 'UTF-8');
    }
}

if (!function_exists('otimizarImagem')) {
    // Reduz a imagem para $max_largura px (JPG/PNG, mantém a transparência) e guarda a cópia em
    // imagens/pdf_cache/ (criada só uma vez). Devolve o ficheiro a usar, ou false se a imagem não existir.
    function otimizarImagem($ficheiro, $max_largura = 350) {
        if (!file_exists($ficheiro)) return false;
        $info = @getimagesize($ficheiro);
        if (!$info) return $ficheiro;
        [$largura, $altura, $tipo] = $info;
        if ($largura <= $max_largura || !function_exists('imagecreatetruecolor')) return $ficheiro;
        if ($tipo != IMAGETYPE_PNG && $tipo != IMAGETYPE_JPEG) return $ficheiro;

        $pasta = 'imagens/pdf_cache/';
        $ext = ($tipo == IMAGETYPE_PNG) ? 'png' : 'jpg';
        $cache = $pasta . 'min' . (int)$max_largura . '_' . md5($ficheiro . '|' . @filemtime($ficheiro)) . '_' . pathinfo($ficheiro, PATHINFO_FILENAME) . '.' . $ext;
        if (file_exists($cache) && @getimagesize($cache)) return $cache;

        $origem = ($tipo == IMAGETYPE_PNG) ? @imagecreatefrompng($ficheiro) : @imagecreatefromjpeg($ficheiro);
        if (!$origem) return $ficheiro;
        $nova_largura = (int)$max_largura;
        $nova_altura = max(1, (int)floor(($altura / $largura) * $nova_largura));
        $nova = imagecreatetruecolor($nova_largura, $nova_altura);
        if ($tipo == IMAGETYPE_PNG) {
            imagealphablending($nova, false);
            imagesavealpha($nova, true);
            imagefilledrectangle($nova, 0, 0, $nova_largura, $nova_altura, imagecolorallocatealpha($nova, 255, 255, 255, 127));
            imagealphablending($origem, true);
        }
        imagecopyresampled($nova, $origem, 0, 0, 0, 0, $nova_largura, $nova_altura, $largura, $altura);
        if (!is_dir($pasta)) @mkdir($pasta, 0755, true);
        $ok = ($tipo == IMAGETYPE_PNG) ? @imagepng($nova, $cache, 9) : @imagejpeg($nova, $cache, 80);
        imagedestroy($nova);
        imagedestroy($origem);
        return $ok ? $cache : $ficheiro;   // se não conseguir gravar a cópia, usa a original
    }
}
