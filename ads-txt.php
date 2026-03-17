<?php
/**
 * ads-txt.php — ads.txt içeriğini DB'den dinamik sunar
 * .htaccess: RewriteRule ^ads\.txt$ ads-txt.php [L]
 */
require_once __DIR__ . '/config.php';

$content = getSiteSetting('ads_txt_content', '');

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=86400'); // 1 gün cache

if (empty(trim($content))) {
    // İçerik yoksa 404 dön — Google'ı yanıltma
    http_response_code(404);
    echo '# ads.txt not configured';
    exit;
}

echo trim($content) . "\n";
