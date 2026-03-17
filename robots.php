<?php
/**
 * robots.php — Dinamik robots.txt
 * .htaccess'e şunu ekleyin:
 *   RewriteRule ^robots\.txt$ robots.php [L]
 */

require_once __DIR__ . '/config.php';

$siteUrl    = rtrim(SITE_URL, '/');
$basePath   = rtrim(BASE_PATH, '/');
$noIndex    = getSiteSetting('seo_robots_noindex', '0') === '1';

header('Content-Type: text/plain; charset=utf-8');

if ($noIndex) {
    // Tüm site noindex modunda (geliştirme/bakım)
    echo "User-agent: *\n";
    echo "Disallow: /\n";
    exit;
}

// Özel ek kurallar (settings'ten — her satır ayrı Disallow)
$extraDisallow = getSiteSetting('seo_robots_extra', '');
$extraLines    = array_filter(array_map('trim', explode("\n", $extraDisallow)));

echo "User-agent: *\n";
echo "Disallow: {$basePath}/admin/\n";
echo "Disallow: {$basePath}/cache/\n";
echo "Disallow: {$basePath}/config.php\n";
echo "Disallow: {$basePath}/?*\n"; // query string'li URL'leri engelle (isteğe bağlı)

foreach ($extraLines as $line) {
    if (!str_starts_with($line, '#')) {
        echo "Disallow: " . ltrim($line) . "\n";
    }
}

echo "\n";
echo "# Tüm botlara izin ver\n";
echo "Allow: /\n\n";

// GPTBot ve AI botlarını kontrol (settings'ten)
if (getSiteSetting('seo_block_ai_bots', '0') === '1') {
    $aiBots = ['GPTBot','Google-Extended','CCBot','anthropic-ai','Claude-Web','Bytespider','FacebookBot'];
    foreach ($aiBots as $bot) {
        echo "User-agent: {$bot}\n";
        echo "Disallow: /\n\n";
    }
}

echo "Sitemap: {$siteUrl}/sitemap.php\n";
echo "Sitemap: {$siteUrl}/sitemap.php?type=news\n";

// Host direktifi (Yandex için)
echo "\nHost: " . parse_url($siteUrl, PHP_URL_HOST) . "\n";
