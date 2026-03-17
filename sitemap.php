<?php
/**
 * sitemap.php — Dinamik XML Sitemap
 *
 * Erişim: /sitemap.xml  (htaccess ile yönlendirilir — aşağıya kural ekleyin)
 * Doğrudan erişim:  /sitemap.xml?type=main|news|categories|posts|pages
 *
 * Desteklenen türler:
 *   main       → sitemap index (tüm alt sitemapleri listeler)
 *   posts      → yazı URL'leri
 *   pages      → sayfa URL'leri
 *   categories → kategori URL'leri
 *   news       → son 48 saatin yazıları (Google News formatı)
 */

require_once __DIR__ . '/config.php';

// ── Önbellek ──────────────────────────────────────────────────
$type       = preg_replace('/[^a-z]/', '', strtolower($_GET['type'] ?? 'main'));
$cacheFile  = CACHE_DIR . 'sitemap_' . $type . '.xml';
$cacheTTL   = 3600; // 1 saat

if (CACHE_ENABLED && file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTTL) {
    header('Content-Type: application/xml; charset=utf-8');
    header('X-Sitemap-Cache: HIT');
    readfile($cacheFile);
    exit;
}

$db        = db();
$siteUrl   = rtrim(SITE_URL, '/');
$prefixes  = _loadPrefixes($db);

ob_start();

switch ($type) {
    case 'posts':      _sitemapPosts($db, $siteUrl, $prefixes);      break;
    case 'pages':      _sitemapPages($db, $siteUrl, $prefixes);      break;
    case 'categories': _sitemapCategories($db, $siteUrl, $prefixes); break;
    case 'news':       _sitemapNews($db, $siteUrl, $prefixes);       break;
    default:           _sitemapIndex($siteUrl);                      break;
}

$xml = ob_get_clean();

// Önbelleğe yaz
if (CACHE_ENABLED && is_dir(CACHE_DIR)) {
    file_put_contents($cacheFile, $xml);
}

header('Content-Type: application/xml; charset=utf-8');
header('X-Sitemap-Cache: MISS');
echo $xml;
exit;

// ═══════════════════════════════════════════════════════════════
//  SITEMAP INDEX
// ═══════════════════════════════════════════════════════════════
function _sitemapIndex(string $siteUrl): void
{
    $now = date('c');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<?xml-stylesheet type="text/xsl" href="' . rtrim(SITE_URL, '/') . '/sitemap.xsl"?>' . "\n";
    echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

    $maps = [
        ['url' => $siteUrl . '/sitemap.xml?type=posts',      'label' => 'Posts'],
        ['url' => $siteUrl . '/sitemap.xml?type=pages',      'label' => 'Pages'],
        ['url' => $siteUrl . '/sitemap.xml?type=categories', 'label' => 'Categories'],
        ['url' => $siteUrl . '/sitemap.xml?type=news',       'label' => 'News'],
    ];

    foreach ($maps as $map) {
        echo "  <sitemap>\n";
        echo "    <loc>" . _esc($map['url']) . "</loc>\n";
        echo "    <lastmod>{$now}</lastmod>\n";
        echo "  </sitemap>\n";
    }

    echo '</sitemapindex>';
}

// ═══════════════════════════════════════════════════════════════
//  POSTS SITEMAP
// ═══════════════════════════════════════════════════════════════
function _sitemapPosts(PDO $db, string $siteUrl, array $pfx): void
{
    $postPrefix = $pfx['url_prefix_post'] ?? '';
    $rows = $db->query("
        SELECT slug, updated_at, created_at, is_featured
        FROM posts WHERE status = 1
        ORDER BY updated_at DESC
        LIMIT 50000
    ")->fetchAll();

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<?xml-stylesheet type="text/xsl" href="' . rtrim(SITE_URL, '/') . '/sitemap.xsl"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"
         xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

    // Ana sayfa
    echo "  <url>\n";
    echo "    <loc>" . _esc($siteUrl . '/') . "</loc>\n";
    echo "    <changefreq>daily</changefreq>\n";
    echo "    <priority>1.0</priority>\n";
    echo "  </url>\n";

    foreach ($rows as $row) {
        $path = $postPrefix ? "/{$postPrefix}/{$row['slug']}" : "/{$row['slug']}";
        $lastmod = date('c', strtotime($row['updated_at'] ?: $row['created_at']));
        $priority = $row['is_featured'] ? '0.9' : '0.7';
        echo "  <url>\n";
        echo "    <loc>" . _esc($siteUrl . $path) . "</loc>\n";
        echo "    <lastmod>{$lastmod}</lastmod>\n";
        echo "    <changefreq>weekly</changefreq>\n";
        echo "    <priority>{$priority}</priority>\n";
        echo "  </url>\n";
    }

    echo '</urlset>';
}

// ═══════════════════════════════════════════════════════════════
//  PAGES SITEMAP
// ═══════════════════════════════════════════════════════════════
function _sitemapPages(PDO $db, string $siteUrl, array $pfx): void
{
    $pagePrefix = $pfx['url_prefix_page'] ?? '';
    $rows = $db->query("
        SELECT slug, updated_at, created_at
        FROM pages WHERE status = 1
        ORDER BY sort_order, created_at
        LIMIT 10000
    ")->fetchAll();

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<?xml-stylesheet type="text/xsl" href="' . rtrim(SITE_URL, '/') . '/sitemap.xsl"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

    foreach ($rows as $row) {
        $path    = $pagePrefix ? "/{$pagePrefix}/{$row['slug']}" : "/{$row['slug']}";
        $lastmod = date('c', strtotime($row['updated_at'] ?: $row['created_at']));
        echo "  <url>\n";
        echo "    <loc>" . _esc($siteUrl . $path) . "</loc>\n";
        echo "    <lastmod>{$lastmod}</lastmod>\n";
        echo "    <changefreq>monthly</changefreq>\n";
        echo "    <priority>0.6</priority>\n";
        echo "  </url>\n";
    }

    echo '</urlset>';
}

// ═══════════════════════════════════════════════════════════════
//  CATEGORIES SITEMAP
// ═══════════════════════════════════════════════════════════════
function _sitemapCategories(PDO $db, string $siteUrl, array $pfx): void
{
    $catPrefix  = $pfx['url_prefix_category']   ?: 'kategori';
    $catsPrefix = $pfx['url_prefix_categories'] ?: 'kategoriler';

    $rows = $db->query("
        SELECT slug, created_at FROM categories WHERE status = 1
        ORDER BY sort_order, name
        LIMIT 10000
    ")->fetchAll();

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<?xml-stylesheet type="text/xsl" href="' . rtrim(SITE_URL, '/') . '/sitemap.xsl"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

    // Tüm kategoriler sayfası
    echo "  <url>\n";
    echo "    <loc>" . _esc($siteUrl . '/' . $catsPrefix) . "</loc>\n";
    echo "    <changefreq>weekly</changefreq>\n";
    echo "    <priority>0.8</priority>\n";
    echo "  </url>\n";

    foreach ($rows as $row) {
        $lastmod = date('c', strtotime($row['created_at']));
        echo "  <url>\n";
        echo "    <loc>" . _esc($siteUrl . '/' . $catPrefix . '/' . $row['slug']) . "</loc>\n";
        echo "    <lastmod>{$lastmod}</lastmod>\n";
        echo "    <changefreq>weekly</changefreq>\n";
        echo "    <priority>0.7</priority>\n";
        echo "  </url>\n";
    }

    echo '</urlset>';
}

// ═══════════════════════════════════════════════════════════════
//  NEWS SITEMAP (Google News — son 48 saat)
// ═══════════════════════════════════════════════════════════════
function _sitemapNews(PDO $db, string $siteUrl, array $pfx): void
{
    $postPrefix = $pfx['url_prefix_post'] ?? '';
    $siteName   = getSiteSetting('site_name', 'Site');
    $lang       = getSiteSetting('site_language', 'tr');

    $rows = $db->query("
        SELECT p.slug, p.title, p.created_at,
               c.name AS cat_name
        FROM posts p
        LEFT JOIN post_categories pc ON pc.post_id = p.id
        LEFT JOIN categories c ON c.id = pc.category_id
        WHERE p.status = 1
          AND p.created_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR)
        GROUP BY p.id
        ORDER BY p.created_at DESC
        LIMIT 1000
    ")->fetchAll();

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<?xml-stylesheet type="text/xsl" href="' . rtrim(SITE_URL, '/') . '/sitemap.xsl"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"
         xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">' . "\n";

    foreach ($rows as $row) {
        $path    = $postPrefix ? "/{$postPrefix}/{$row['slug']}" : "/{$row['slug']}";
        $pubDate = date('c', strtotime($row['created_at']));
        echo "  <url>\n";
        echo "    <loc>" . _esc($siteUrl . $path) . "</loc>\n";
        echo "    <news:news>\n";
        echo "      <news:publication>\n";
        echo "        <news:name>" . _esc($siteName) . "</news:name>\n";
        echo "        <news:language>" . _esc(substr($lang, 0, 2)) . "</news:language>\n";
        echo "      </news:publication>\n";
        echo "      <news:publication_date>{$pubDate}</news:publication_date>\n";
        echo "      <news:title>" . _esc($row['title']) . "</news:title>\n";
        if ($row['cat_name']) {
            echo "      <news:keywords>" . _esc($row['cat_name']) . "</news:keywords>\n";
        }
        echo "    </news:news>\n";
        echo "  </url>\n";
    }

    echo '</urlset>';
}

// ═══════════════════════════════════════════════════════════════
//  YARDIMCILAR
// ═══════════════════════════════════════════════════════════════
function _esc(string $str): string
{
    return htmlspecialchars($str, ENT_XML1, 'UTF-8');
}

function _loadPrefixes(PDO $db): array
{
    try {
        $keys = ['url_prefix_post','url_prefix_page','url_prefix_category','url_prefix_blog','url_prefix_categories'];
        $ph   = implode(',', array_fill(0, count($keys), '?'));
        $rows = $db->prepare("SELECT `key`,`value` FROM settings WHERE `key` IN ($ph)");
        $rows->execute($keys);
        return array_merge([
            'url_prefix_post'       => '',
            'url_prefix_page'       => '',
            'url_prefix_category'   => 'kategori',
            'url_prefix_blog'       => 'blog',
            'url_prefix_categories' => 'kategoriler',
        ], $rows->fetchAll(PDO::FETCH_KEY_PAIR));
    } catch (Throwable $e) {
        return [];
    }
}
