<?php
// =====================================================================
// FOTOS NOS PDF — funções comuns (visita_pdf.php, vistoria_instalacao_pdf.php)
// Quem inclui este ficheiro tem de ter a função pt() (texto para o FPDF).
// =====================================================================

// ---------- FOTOS ----------
// Orientação gravada pela câmara do telemóvel (EXIF). Sem isto, as fotos tiradas ao alto saem deitadas no PDF.
function orientacaoExif($ficheiro) {
    if (function_exists('exif_read_data')) {
        $exif = @exif_read_data($ficheiro);
        return (int)($exif['Orientation'] ?? 1);
    }
    // Sem a extensão exif: lê a etiqueta diretamente do ficheiro JPEG
    $fh = @fopen($ficheiro, 'rb'); if (!$fh) return 1;
    $dados = fread($fh, 131072); fclose($fh);
    $pos = strpos($dados, "Exif\0\0"); if ($pos === false) return 1;
    $tiff = substr($dados, $pos + 6);
    if (strlen($tiff) < 8) return 1;
    $le = substr($tiff, 0, 2) === 'II';
    $u16 = fn($o) => $o + 2 <= strlen($tiff) ? unpack($le ? 'v' : 'n', substr($tiff, $o, 2))[1] : 0;
    $u32 = fn($o) => $o + 4 <= strlen($tiff) ? unpack($le ? 'V' : 'N', substr($tiff, $o, 4))[1] : 0;
    $ifd = $u32(4); $n = $u16($ifd);
    for ($i = 0; $i < $n && $i < 200; $i++) {
        $ent = $ifd + 2 + $i * 12;
        if ($u16($ent) === 0x0112) return (int)$u16($ent + 8);
    }
    return 1;
}

// Prepara a foto para o PDF: endireita-a (EXIF), reduz para no máximo 1400 px e converte WEBP/GIF em JPEG.
// A cópia fica em imagens/pdf_cache/ (é criada só uma vez). Devolve [ficheiro, largura px, altura px] ou null.
function fotoParaPdf($ficheiro) {
    $info = @getimagesize($ficheiro);
    if (!$info || $info[0] < 1 || $info[1] < 1) return null;
    [$w, $h, $tipo] = $info;
    $orient = ($tipo == IMAGETYPE_JPEG) ? orientacaoExif($ficheiro) : 1;
    $roda = in_array($orient, [3, 6, 8]);
    $max = 1400;
    $precisa = $roda || max($w, $h) > $max || !in_array($tipo, [IMAGETYPE_JPEG, IMAGETYPE_PNG]);
    if (!$precisa || !function_exists('imagecreatetruecolor')) {
        return in_array($tipo, [IMAGETYPE_JPEG, IMAGETYPE_PNG]) ? [$ficheiro, $w, $h] : null;
    }

    $pasta = 'imagens/pdf_cache/';
    $cache = $pasta . md5($ficheiro . '|' . @filemtime($ficheiro) . '|v2') . '.jpg';
    if (file_exists($cache) && ($ci = @getimagesize($cache))) return [$cache, $ci[0], $ci[1]];

    $origem = null;
    if ($tipo == IMAGETYPE_JPEG) $origem = @imagecreatefromjpeg($ficheiro);
    elseif ($tipo == IMAGETYPE_PNG) $origem = @imagecreatefrompng($ficheiro);
    elseif ($tipo == IMAGETYPE_GIF) $origem = @imagecreatefromgif($ficheiro);
    elseif (defined('IMAGETYPE_WEBP') && $tipo == IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) $origem = @imagecreatefromwebp($ficheiro);
    if (!$origem) return in_array($tipo, [IMAGETYPE_JPEG, IMAGETYPE_PNG]) ? [$ficheiro, $w, $h] : null;

    // Reduz primeiro (gasta menos memória a rodar)
    $f = min(1, $max / max($w, $h));
    $nw = max(1, (int)round($w * $f)); $nh = max(1, (int)round($h * $f));
    $img = imagecreatetruecolor($nw, $nh);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));   // fundo branco (PNG/GIF transparentes)
    imagecopyresampled($img, $origem, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($origem);
    if ($orient == 3) $img = imagerotate($img, 180, 0);
    elseif ($orient == 6) $img = imagerotate($img, -90, 0);
    elseif ($orient == 8) $img = imagerotate($img, 90, 0);

    if (!is_dir($pasta)) @mkdir($pasta, 0755, true);
    $ok = @imagejpeg($img, $cache, 82);
    $fw = imagesx($img); $fh = imagesy($img);
    imagedestroy($img);
    if ($ok) return [$cache, $fw, $fh];
    return in_array($tipo, [IMAGETYPE_JPEG, IMAGETYPE_PNG]) && !$roda ? [$ficheiro, $w, $h] : null;
}

// Desenha as fotos em grelha ($por_linha por linha), cada uma dentro de uma célula de largura fixa e altura
// máxima $h_max, sem deformar e centrada. Cada linha começa abaixo da foto mais alta da linha anterior e, no fim,
// o cursor fica por baixo da última linha (para o que vem a seguir não ficar por cima das fotos).
function desenharFotos($pdf, $ficheiros, $por_linha, $h_max) {
    $x0 = 10; $largura_util = 190; $espaco = 4; $limite = 272;
    $w_cel = ($largura_util - ($por_linha - 1) * $espaco) / $por_linha;
    $fotos = [];
    foreach ($ficheiros as $f) {
        // Foto em falta ou ilegível: fica um quadro com o nome (para se perceber qual é, em vez de desaparecer)
        $p = is_file($f) ? fotoParaPdf($f) : null;
        if (!$p) { $fotos[] = [null, $w_cel, 22, basename($f), is_file($f) ? 'Foto ilegível' : 'Foto em falta no servidor']; continue; }
        [$fich, $pw, $ph] = $p;
        $w = $w_cel; $h = $w * $ph / $pw;
        if ($h > $h_max) { $h = $h_max; $w = $h * $pw / $ph; }
        $fotos[] = [$fich, $w, $h, basename($f), ''];
    }
    if (!$fotos) return;
    foreach (array_chunk($fotos, $por_linha) as $linha) {
        $alt = max(array_column($linha, 2));
        $y = $pdf->GetY();
        if ($y + $alt > $limite) { $pdf->AddPage(); $y = $pdf->GetY(); }
        foreach ($linha as $i => [$fich, $w, $h, $nome, $motivo]) {
            $x = $x0 + $i * ($w_cel + $espaco) + ($w_cel - $w) / 2;
            if ($fich) {
                try { $pdf->Image($fich, $x, $y, $w, $h); continue; }
                catch (Exception $e) { error_log('visita_pdf.php (foto ' . $fich . '): ' . $e->getMessage()); $motivo = 'Foto ilegível'; $h = min($h, 22); }
            }
            $pdf->SetDrawColor(200, 200, 200); $pdf->SetFillColor(248, 249, 250);
            $pdf->Rect($x, $y, $w, $h, 'DF');
            $pdf->SetTextColor(150, 150, 150); $pdf->SetFont('Arial', 'B', 8);
            $pdf->SetXY($x + 2, $y + $h / 2 - 5); $pdf->Cell($w - 4, 4, pt($motivo), 0, 2, 'C');
            $pdf->SetFont('Arial', '', 7); $pdf->Cell($w - 4, 4, pt(mb_strimwidth($nome, 0, 40, '...')), 0, 0, 'C');
            $pdf->SetTextColor(0, 0, 0);
        }
        $pdf->SetY($y + $alt + $espaco);
    }
}
