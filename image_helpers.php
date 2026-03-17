<?php
/**
 * image_helpers.php — Resim boyutu yardımcıları
 * ─────────────────────────────────────────────
 * WordPress mantığına benzer çoklu boyut sistemi.
 *
 * KULLANIM:
 *   <?= imgSrc($post['featured_img'], 'medium') ?>
 *   <img src="<?= imgSrc($post['featured_img'], 'thumb') ?>" ...>
 *
 *   veya tam <img> etiketi için:
 *   <?= imgTag($post['featured_img'], $post['title'], 'medium', 'card__img-el') ?>
 *
 * BOYUTLAR:
 *   'thumb'   → 400×225   (sidebar, ilgili yazılar)
 *   'medium'  → 800×450   (kart grid, blog listesi)
 *   'large'   → 1200×675  (single post hero)
 *   ''        → orijinal  (her zaman mevcut, fallback)
 *
 * GERİYE DÖNÜK UYUMLULUK:
 *   - Eski .jpg dosyalar için boyutlandırılmış versiyonlar yoksa
 *     orijinal dosya yolunu döndürür — hiçbir şey bozulmaz.
 *   - engine_images/ dışındaki görseller (admin elle yükledikleri)
 *     için doğrudan orijinal yol döndürülür.
 *   - GD yoksa orijinal yol döndürülür.
 */

/**
 * Boyuta göre görsel URL'i döndürür.
 * Boyutlandırılmış dosya yoksa orijinale fallback yapar.
 *
 * @param string|null $featuredImg  DB'deki featured_img değeri
 * @param string      $size         'thumb' | 'medium' | 'large' | '' (orijinal)
 * @return string                   Web'e hazır URL (BASE_PATH dahil değil)
 */
function imgSrc(?string $featuredImg, string $size = 'medium'): string
{
    if (empty($featuredImg)) return '';

    // Boyut → dosya adı suffix eşlemesi
    $suffixMap = [
        'thumb'  => '-thumb',
        'medium' => '-medium',
        'large'  => '-large',
        ''       => '',
    ];

    // Geçersiz boyut → medium
    if (!array_key_exists($size, $suffixMap)) $size = 'medium';
    $suffix = $suffixMap[$size];

    // Orijinal zaten isteniyorsa direkt dön
    if ($suffix === '') return '/' . ltrim($featuredImg, '/');

    // Sadece engine_images klasöründeki görseller için boyut versiyonu var
    if (!str_contains($featuredImg, 'engine_images/')) {
        return '/' . ltrim($featuredImg, '/');
    }

    // WebP mi, yoksa eski jpg/png mi?
    $pathInfo  = pathinfo($featuredImg);
    $ext       = strtolower($pathInfo['extension'] ?? '');
    $origDir   = $pathInfo['dirname'] . '/';
    $baseName  = $pathInfo['filename'];    // uzantısız dosya adı

    // Boyutlandırılmış WebP path'i hesapla
    $sizedPath    = $origDir . $baseName . $suffix . '.webp';
    $sizedAbsPath = _imgAbsPath($sizedPath);

    if ($sizedAbsPath && file_exists($sizedAbsPath)) {
        return '/' . ltrim($sizedPath, '/');
    }

    // Boyutlandırılmış WebP yok (eski .jpg dosya olabilir) — orijinale dön
    return '/' . ltrim($featuredImg, '/');
}

/**
 * Tam <img> etiketi döndürür.
 * Tarayıcı desteğine göre WebP + fallback için <picture> kullanır.
 *
 * @param string|null $featuredImg
 * @param string      $alt
 * @param string      $size        'thumb' | 'medium' | 'large' | ''
 * @param string      $class       CSS class
 * @param string      $loading     'lazy' | 'eager'
 * @param string      $fetchpriority 'auto' | 'high' | 'low'
 */
function imgTag(
    ?string $featuredImg,
    string  $alt,
    string  $size         = 'medium',
    string  $class        = '',
    string  $loading      = 'lazy',
    string  $fetchpriority = 'auto'
): string {
    if (empty($featuredImg)) return '';

    $src     = imgSrc($featuredImg, $size);
    $altAttr = htmlspecialchars($alt, ENT_QUOTES, 'UTF-8');
    $clsAttr = $class ? ' class="' . htmlspecialchars($class, ENT_QUOTES) . '"' : '';
    $fpAttr  = $fetchpriority !== 'auto' ? ' fetchpriority="' . $fetchpriority . '"' : '';

    // WebP ise <picture> ile fallback da ekle (eski tarayıcılar için)
    if (str_ends_with($src, '.webp')) {
        $origSrc = '/' . ltrim($featuredImg, '/');
        // Orijinal de WebP ise picture'a gerek yok
        if (str_ends_with($origSrc, '.webp')) {
            return sprintf(
                '<img src="%s" alt="%s"%s loading="%s"%s>',
                $src, $altAttr, $clsAttr, $loading, $fpAttr
            );
        }
        // class'ı hem <picture>'a hem <img>'e ver.
        // <picture> flex item olarak doğru boyutlanabilsin diye
        // width/height/object-fit inline style ile de kilitleniyor.
        $picStyle = '';
        if ($class) {
            // thumb → 56×56, medium → otomatik (CSS halleder), large → otomatik
            $sizeStyles = [
                'thumb'  => 'display:block;width:56px;height:56px;flex-shrink:0;',
                'medium' => 'display:block;width:100%;',
                'large'  => 'display:block;width:100%;',
                ''       => 'display:block;',
            ];
            $picStyle = ' style="' . ($sizeStyles[$size] ?? 'display:block;') . '"';
        }
        $imgStyle = ($size === 'thumb')
            ? ' style="width:56px;height:56px;object-fit:cover;display:block;"'
            : ' style="width:100%;height:100%;object-fit:cover;display:block;"';

        return sprintf(
            '<picture%s%s><source srcset="%s" type="image/webp">' .
            '<img src="%s" alt="%s"%s%s loading="%s"%s></picture>',
            $clsAttr, $picStyle,
            $src,
            $origSrc, $altAttr, $clsAttr, $imgStyle, $loading, $fpAttr
        );
    }

    return sprintf(
        '<img src="%s" alt="%s"%s loading="%s"%s>',
        $src, $altAttr, $clsAttr, $loading, $fpAttr
    );
}

/**
 * Relative web path'i absolute filesystem path'e çevirir.
 * Dosya yoksa null döner.
 */
function _imgAbsPath(string $relativePath): ?string
{
    // Önce DOCUMENT_ROOT dene
    if (!empty($_SERVER['DOCUMENT_ROOT'])) {
        $abs = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/' . ltrim($relativePath, '/');
        if (file_exists($abs)) return $abs;
    }

    // config.php'deki UPLOAD_DIR üzerinden hesapla
    if (defined('UPLOAD_DIR')) {
        $uploadsDir = rtrim(UPLOAD_DIR, '/\\');
        // 'uploads/images/...' → UPLOAD_DIR/../uploads/images/...
        $rel = ltrim($relativePath, '/');
        if (str_starts_with($rel, 'uploads/')) {
            $abs = dirname($uploadsDir) . '/' . $rel;
            if (file_exists($abs)) return $abs;
        }
    }

    return null;
}

/**
 * Geriye dönük uyumluluk: eski .jpg dosyaları için WebP thumb üretmeyi dene.
 * Admin panelinde "Görselleri Yeniden İşle" butonu bu fonksiyonu çağırabilir.
 *
 * @param string $featuredImg  DB'deki featured_img değeri (örn: 'uploads/images/engine_images/engine_abc123.jpg')
 * @return array               ['generated' => int, 'skipped' => int, 'errors' => string[]]
 */
function reprocessImageSizes(string $featuredImg): array
{
    $result = ['generated' => 0, 'skipped' => 0, 'errors' => []];

    if (empty($featuredImg) || !str_contains($featuredImg, 'engine_images/')) {
        $result['errors'][] = 'Sadece engine_images klasöründeki görseller yeniden işlenebilir.';
        return $result;
    }

    if (!extension_loaded('gd')) {
        $result['errors'][] = 'GD eklentisi yüklü değil.';
        return $result;
    }

    $absPath = _imgAbsPath($featuredImg);
    if (!$absPath || !file_exists($absPath)) {
        $result['errors'][] = "Dosya bulunamadı: {$featuredImg}";
        return $result;
    }

    $srcImg = @imagecreatefromstring(file_get_contents($absPath));
    if (!$srcImg) {
        $result['errors'][] = "Görsel okunamadı: {$featuredImg}";
        return $result;
    }

    $srcW    = imagesx($srcImg);
    $srcH    = imagesy($srcImg);
    $saveDir = dirname($absPath) . '/';
    $pi      = pathinfo($absPath);
    $base    = $pi['filename'];

    $sizes = [
        '-large'  => [1200, 675, 80],
        '-medium' => [800,  450, 78],
        '-thumb'  => [400,  225, 75],
    ];

    // Orijinali WebP olarak da kaydet
    $origWebp = $saveDir . $base . '.webp';
    if (!file_exists($origWebp)) {
        if (@imagewebp($srcImg, $origWebp, 82)) {
            $result['generated']++;
        }
    } else {
        $result['skipped']++;
    }

    foreach ($sizes as $suffix => [$tw, $th, $q]) {
        $destPath = $saveDir . $base . $suffix . '.webp';
        if (file_exists($destPath)) { $result['skipped']++; continue; }

        $dst = _gdResizeAndCrop($srcImg, $srcW, $srcH, $tw, $th);
        if (!$dst) { $result['errors'][] = "Boyutlandırma hatası: $suffix"; continue; }

        if (@imagewebp($dst, $destPath, $q)) {
            $result['generated']++;
        } else {
            $result['errors'][] = "Kayıt hatası: $suffix";
        }
        imagedestroy($dst);
    }

    imagedestroy($srcImg);
    return $result;
}

/** GD yeniden boyutlandır + merkezi krop (bağımsız helper) */
function _gdResizeAndCrop(\GdImage $src, int $srcW, int $srcH, int $dstW, int $dstH): \GdImage|false
{
    if ($srcW <= $dstW && $srcH <= $dstH) { $dstW = $srcW; $dstH = $srcH; }

    $srcRatio = $srcW / $srcH;
    $dstRatio = $dstW / $dstH;

    if ($srcRatio > $dstRatio) {
        $scaleH = $dstH;
        $scaleW = (int)round($srcW * ($dstH / $srcH));
    } else {
        $scaleW = $dstW;
        $scaleH = (int)round($srcH * ($dstW / $srcW));
    }

    $scaled = imagecreatetruecolor($scaleW, $scaleH);
    if (!$scaled) return false;
    imagecopyresampled($scaled, $src, 0, 0, 0, 0, $scaleW, $scaleH, $srcW, $srcH);

    $cropX   = (int)(($scaleW - $dstW) / 2);
    $cropY   = (int)(($scaleH - $dstH) / 2);
    $cropped = imagecreatetruecolor($dstW, $dstH);
    if (!$cropped) { imagedestroy($scaled); return false; }

    imagecopy($cropped, $scaled, 0, 0, $cropX, $cropY, $dstW, $dstH);
    imagedestroy($scaled);
    return $cropped;
}
