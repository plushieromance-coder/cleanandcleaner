<?php
/**
 * router.php — CMS URL Yönlendirici
 * v3: dinamik URL prefix + 301/302 redirect desteği
 * DÜZELTMELER: SQL injection, LIMIT/OFFSET parametreleri, open redirect
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/seo_helpers.php';
require_once __DIR__ . '/traffic_tracker.php';
require_once __DIR__ . '/image_helpers.php';
// Minifier & Lazy Loading
require_once __DIR__ . '/engine/Minifier.php';
Minifier::init();

trackVisit();
$db = db();

// ── URI temizle ──────────────────────────────────────────────
$uri = strtok($_SERVER['REQUEST_URI'], '?');
$uri = rawurldecode($uri);

// DÜZELTME: Null byte ve path traversal koruması
$uri = str_replace(["\0", '..'], '', $uri);

$basePath = rtrim(BASE_PATH, '/');
if ($basePath !== '' && str_starts_with($uri, $basePath)) {
    $uri = substr($uri, strlen($basePath));
}
$uri = '/' . trim($uri, '/');

// ── SEO değişkenlerini varsayılanlarla başlat ────────────────
seoSetDefaults();

// ── Ana sayfa ────────────────────────────────────────────────
if ($uri === '/' || $uri === '') {
    include __DIR__ . '/index.php';
    exit;
}

// ── Statik rotaları geç ──────────────────────────────────────
if (str_starts_with($uri, '/admin') || str_starts_with($uri, '/assets') || str_starts_with($uri, '/uploads')) {
    http_response_code(404);
    exit;
}

// ════════════════════════════════════════════════════════════
//  URL PREFİX'LERİNİ YÜKLE
// ════════════════════════════════════════════════════════════
function _urlPrefixes(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    try {
        $db   = db();
        $keys = ['url_prefix_post','url_prefix_page','url_prefix_category',
                 'url_prefix_blog','url_prefix_categories'];
        $ph   = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $db->prepare("SELECT `key`,`value` FROM settings WHERE `key` IN ($ph)");
        $stmt->execute($keys);
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) {
        $rows = [];
    }
    $cache = array_merge([
        'url_prefix_post'       => '',
        'url_prefix_page'       => '',
        'url_prefix_category'   => 'kategori',
        'url_prefix_blog'       => 'blog',
        'url_prefix_categories' => 'kategoriler',
    ], $rows);
    return $cache;
}

$prefixes = _urlPrefixes();

// ════════════════════════════════════════════════════════════
//  REDIRECT TABLOSUNU KONTROL ET
//  DÜZELTME: Open redirect koruması — to_url mutlaka / ile başlamalı
// ════════════════════════════════════════════════════════════
try {
    $rdStmt = $db->prepare("
        SELECT to_url, type FROM url_redirects
        WHERE from_url = ? AND active = 1
        LIMIT 1
    ");
    $rdStmt->execute([$uri]);
    $redirect = $rdStmt->fetch();
    if ($redirect) {
        try {
            $db->prepare("UPDATE url_redirects SET hits = hits+1 WHERE from_url = ? AND active = 1")
               ->execute([$uri]);
        } catch (Throwable $e) {}

        $toUrl = $redirect['to_url'];
        // DÜZELTME: Sadece kendi site içi yönlendirmeye izin ver
        if (!str_starts_with($toUrl, '/') && !str_starts_with($toUrl, SITE_URL)) {
            _404(); exit;
        }
        $redirectCode = in_array((int)$redirect['type'], [301, 302], true)
            ? (int)$redirect['type']
            : 301;
        $finalUrl = str_starts_with($toUrl, 'http') ? $toUrl : BASE_PATH . $toUrl;
        header('Location: ' . $finalUrl, true, $redirectCode);
        exit;
    }
} catch (Throwable $e) {
    // url_redirects tablosu henüz yoksa sessizce geç
}

$segments = array_values(array_filter(explode('/', trim($uri, '/'))));
$seg0 = $segments[0] ?? '';
$seg1 = $segments[1] ?? '';

// ════════════════════════════════════════════════════════════
//  BLOG LİSTESİ
// ════════════════════════════════════════════════════════════
$blogPrefix = $prefixes['url_prefix_blog'] ?: 'blog';
if ($seg0 === $blogPrefix && $seg1 === '') {
    $perPage = 12;
    // DÜZELTME: LIMIT/OFFSET asla doğrudan SQL'e eklenmemeli — cast ile güvene al
    $page    = max(1, (int)($_GET['p'] ?? 1));
    $offset  = ($page - 1) * $perPage;
    $search  = trim($_GET['q'] ?? '');
    $catSlug = trim($_GET['cat'] ?? '');

    $where  = 'p.status = 1';
    $params = [];

    if ($search !== '') {
        $where   .= ' AND (p.title LIKE ? OR p.excerpt LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }
    if ($catSlug !== '') {
        $where   .= ' AND EXISTS (
            SELECT 1 FROM post_categories pc2
            JOIN categories cf ON cf.id = pc2.category_id
            WHERE pc2.post_id = p.id AND cf.slug = ?
        )';
        $params[] = $catSlug;
    }

    $total = $db->prepare("SELECT COUNT(*) FROM posts p WHERE $where");
    $total->execute($params);
    $totalRows  = (int)$total->fetchColumn();
    $totalPages = max(1, ceil($totalRows / $perPage));

    // DÜZELTME: LIMIT ve OFFSET integer'a cast edilip doğrudan SQL'e eklendi
    // (PDO named/positional parametreler LIMIT/OFFSET'i desteklemez — cast zorunlu)
    $stmt = $db->prepare("
        SELECT p.*,
               GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR '|') AS cat_names,
               GROUP_CONCAT(DISTINCT c.slug ORDER BY c.name SEPARATOR '|') AS cat_slugs,
               (SELECT c2.name FROM categories c2
                JOIN post_categories pc2 ON pc2.category_id = c2.id
                WHERE pc2.post_id = p.id ORDER BY c2.sort_order LIMIT 1) AS cat_name,
               (SELECT c2.slug FROM categories c2
                JOIN post_categories pc2 ON pc2.category_id = c2.id
                WHERE pc2.post_id = p.id ORDER BY c2.sort_order LIMIT 1) AS cat_slug
        FROM posts p
        LEFT JOIN post_categories pc ON pc.post_id = p.id
        LEFT JOIN categories c ON c.id = pc.category_id
        WHERE $where
        GROUP BY p.id
        ORDER BY p.created_at DESC
        LIMIT " . $perPage . " OFFSET " . $offset
    );
    $stmt->execute($params);
    $posts = $stmt->fetchAll();

    $blogCats = $db->query("
        SELECT c.name, c.slug, COUNT(DISTINCT pc.post_id) AS pc
        FROM categories c
        JOIN post_categories pc ON pc.category_id = c.id
        JOIN posts p ON p.id = pc.post_id AND p.status = 1
        WHERE c.status = 1
        GROUP BY c.id ORDER BY pc DESC LIMIT 20
    ")->fetchAll();

    $blogUrl          = SITE_URL . '/' . $blogPrefix;
    $pageTitle        = 'Blog | Teknik Bilgiler ve Bakım Rehberleri | ' . getSiteSetting('site_name');
    $metaDesc         = 'Teknik bilgiler, bakım rehberleri ve güncel içerikler.';
    $canonicalUrl     = $blogUrl;
    $breadcrumbSchema = _seoBreadcrumb([
        ['name' => 'Anasayfa', 'url' => SITE_URL . '/'],
        ['name' => 'Blog',     'url' => $blogUrl],
    ]);
    seoApplyRobots();

    include __DIR__ . '/templates/blog.php';
    exit;
}

// ════════════════════════════════════════════════════════════
//  TÜM KATEGORİLER LİSTESİ
// ════════════════════════════════════════════════════════════
$catsPrefix = $prefixes['url_prefix_categories'] ?: 'kategoriler';
if ($seg0 === $catsPrefix && $seg1 === '') {

    // direct_count  = bu kategoriye DOĞRUDAN atanmış aktif içerik sayısı
    // total_count   = alt kategoriler dahil tüm içerik sayısı (2 seviye derinliğe kadar)
    // child_count   = doğrudan alt kategori sayısı
    $categories = $db->query("
        SELECT c.*,
               (
                   SELECT COUNT(DISTINCT pc.post_id)
                   FROM post_categories pc
                   JOIN posts p ON p.id = pc.post_id AND p.status = 1
                   WHERE pc.category_id = c.id
               ) + (
                   SELECT COUNT(DISTINCT pgc.page_id)
                   FROM page_categories pgc
                   JOIN pages pg ON pg.id = pgc.page_id AND pg.status = 1
                   WHERE pgc.category_id = c.id
               ) AS direct_count,
               (
                   SELECT COUNT(DISTINCT pc.post_id)
                   FROM post_categories pc
                   JOIN posts p ON p.id = pc.post_id AND p.status = 1
                   WHERE pc.category_id = c.id
               ) + (
                   SELECT COUNT(DISTINCT pgc.page_id)
                   FROM page_categories pgc
                   JOIN pages pg ON pg.id = pgc.page_id AND pg.status = 1
                   WHERE pgc.category_id = c.id
               ) + (
                   SELECT COUNT(DISTINCT pc2.post_id)
                   FROM category_relations cr1
                   JOIN post_categories pc2 ON pc2.category_id = cr1.child_id
                   JOIN posts p2 ON p2.id = pc2.post_id AND p2.status = 1
                   WHERE cr1.parent_id = c.id
               ) + (
                   SELECT COUNT(DISTINCT pgc2.page_id)
                   FROM category_relations cr1b
                   JOIN page_categories pgc2 ON pgc2.category_id = cr1b.child_id
                   JOIN pages pg2 ON pg2.id = pgc2.page_id AND pg2.status = 1
                   WHERE cr1b.parent_id = c.id
               ) + (
                   SELECT COUNT(DISTINCT pc3.post_id)
                   FROM category_relations cr2a
                   JOIN category_relations cr2b ON cr2b.parent_id = cr2a.child_id
                   JOIN post_categories pc3 ON pc3.category_id = cr2b.child_id
                   JOIN posts p3 ON p3.id = pc3.post_id AND p3.status = 1
                   WHERE cr2a.parent_id = c.id
               ) + (
                   SELECT COUNT(DISTINCT pgc3.page_id)
                   FROM category_relations cr2c
                   JOIN category_relations cr2d ON cr2d.parent_id = cr2c.child_id
                   JOIN page_categories pgc3 ON pgc3.category_id = cr2d.child_id
                   JOIN pages pg3 ON pg3.id = pgc3.page_id AND pg3.status = 1
                   WHERE cr2c.parent_id = c.id
               ) AS total_count,
               (SELECT COUNT(*) FROM category_relations cr2 WHERE cr2.parent_id = c.id) AS child_count
        FROM categories c
        WHERE c.status = 1
          AND NOT EXISTS (SELECT 1 FROM category_relations cr WHERE cr.child_id = c.id)
        GROUP BY c.id
        ORDER BY c.sort_order, c.name
    ")->fetchAll();

    $catsUrl          = SITE_URL . '/' . $catsPrefix;
    $pageTitle        = 'Tüm Kategoriler | ' . getSiteSetting('site_name');
    $metaDesc         = 'Tüm hizmet ve ürün kategorilerimize göz atın.';
    $canonicalUrl     = $catsUrl;
    $breadcrumbSchema = _seoBreadcrumb([
        ['name' => 'Anasayfa',        'url' => SITE_URL . '/'],
        ['name' => 'Tüm Kategoriler', 'url' => $catsUrl],
    ]);
    seoApplyRobots();

    include __DIR__ . '/templates/categories-list.php';
    exit;
}

// ════════════════════════════════════════════════════════════
//  KATEGORİ ARŞİVİ
// ════════════════════════════════════════════════════════════
$catPrefix = $prefixes['url_prefix_category'] ?: 'kategori';
if ($seg0 === $catPrefix && $seg1 !== '') {
    $catSlugParam = $seg1;

    $stmt = $db->prepare("
        SELECT c.*,
               GROUP_CONCAT(DISTINCT p.name ORDER BY p.name SEPARATOR '|') AS parent_names,
               GROUP_CONCAT(DISTINCT p.slug ORDER BY p.name SEPARATOR '|') AS parent_slugs
        FROM categories c
        LEFT JOIN category_relations cr ON cr.child_id = c.id
        LEFT JOIN categories p ON p.id = cr.parent_id
        WHERE c.slug = ? AND c.status = 1
        GROUP BY c.id
    ");
    $stmt->execute([$catSlugParam]);
    $category = $stmt->fetch();

    if (!$category) { _404(); exit; }

    $category['parent_name'] = $category['parent_names'] ? explode('|', $category['parent_names'])[0] : null;
    $category['parent_slug'] = $category['parent_slugs'] ? explode('|', $category['parent_slugs'])[0] : null;

    $perPage = 12;
    $page    = max(1, (int)($_GET['p'] ?? 1));
    $offset  = ($page - 1) * $perPage;
    $catId   = (int)$category['id'];

    // ── Bu kategorinin kendisi + tüm alt + torun kategori ID'lerini topla ──
    // (PHP tarafında çözülüyor — MySQL recursive CTE MySQL 8+ gerektirir,
    //  eski sürümlerde de çalışsın diye PHP döngüsüyle yapıyoruz)
    $allCatIds = [$catId];

    // 1. seviye alt kategoriler
    $child1Stmt = $db->prepare("SELECT child_id FROM category_relations WHERE parent_id = ?");
    $child1Stmt->execute([$catId]);
    $child1Ids = $child1Stmt->fetchAll(PDO::FETCH_COLUMN);
    $allCatIds = array_merge($allCatIds, array_map('intval', $child1Ids));

    // 2. seviye (torun) alt kategoriler
    if ($child1Ids) {
        $ph2       = implode(',', array_map('intval', $child1Ids));
        $child2Ids = $db->query("SELECT child_id FROM category_relations WHERE parent_id IN ($ph2)")
                        ->fetchAll(PDO::FETCH_COLUMN);
        $allCatIds = array_merge($allCatIds, array_map('intval', $child2Ids));
    }

    $allCatIds = array_unique($allCatIds);
    $catIdsPh  = implode(',', $allCatIds); // tümü integer — güvenli

    // ── Toplam içerik sayısı (direkt + alt kategoriler) ──
    $total = $db->query("
        SELECT (
            SELECT COUNT(DISTINCT p.id)
            FROM posts p
            JOIN post_categories pc ON pc.post_id = p.id
            WHERE pc.category_id IN ($catIdsPh) AND p.status = 1
        ) + (
            SELECT COUNT(DISTINCT pg.id)
            FROM pages pg
            JOIN page_categories pgc ON pgc.page_id = pg.id
            WHERE pgc.category_id IN ($catIdsPh) AND pg.status = 1
        )
    ");
    $totalRows  = (int)$total->fetchColumn();
    $totalPages = max(1, ceil($totalRows / $perPage));

    // ── İçerik listesi (bu kategori + alt kategorilerdeki tüm içerikler) ──
    $stmt2 = $db->query("
        SELECT * FROM (
            SELECT
                p.id, p.title, p.slug, p.excerpt, p.content, p.featured_img,
                p.status, p.created_at,
                COALESCE(p.view_count, 0) AS view_count,
                'post' AS content_type,
                GROUP_CONCAT(DISTINCT c2.name ORDER BY c2.name SEPARATOR '|') AS cat_names,
                GROUP_CONCAT(DISTINCT c2.slug ORDER BY c2.name SEPARATOR '|') AS cat_slugs
            FROM posts p
            JOIN post_categories pc ON pc.post_id = p.id
            LEFT JOIN post_categories pc2 ON pc2.post_id = p.id
            LEFT JOIN categories c2 ON c2.id = pc2.category_id
            WHERE pc.category_id IN ($catIdsPh) AND p.status = 1
            GROUP BY p.id

            UNION ALL

            SELECT
                pg.id, pg.title, pg.slug, pg.excerpt, pg.content, pg.featured_img,
                pg.status, pg.created_at,
                0 AS view_count,
                'page' AS content_type,
                GROUP_CONCAT(DISTINCT c2.name ORDER BY c2.name SEPARATOR '|') AS cat_names,
                GROUP_CONCAT(DISTINCT c2.slug ORDER BY c2.name SEPARATOR '|') AS cat_slugs
            FROM pages pg
            JOIN page_categories pgc ON pgc.page_id = pg.id
            LEFT JOIN page_categories pgc2 ON pgc2.page_id = pg.id
            LEFT JOIN categories c2 ON c2.id = pgc2.category_id
            WHERE pgc.category_id IN ($catIdsPh) AND pg.status = 1
            GROUP BY pg.id
        ) AS combined
        ORDER BY created_at DESC
        LIMIT $perPage OFFSET $offset
    ");
    $posts = $stmt2->fetchAll();

    // SEO için içerik listesi — alt kategoriler dahil
    $allCatPostsStmt = $db->query("
        SELECT title, slug FROM (
            SELECT p.title, p.slug, p.created_at FROM posts p
            JOIN post_categories pc ON pc.post_id = p.id
            WHERE pc.category_id IN ($catIdsPh) AND p.status = 1
            UNION ALL
            SELECT pg.title, pg.slug, pg.created_at FROM pages pg
            JOIN page_categories pgc ON pgc.page_id = pg.id
            WHERE pgc.category_id IN ($catIdsPh) AND pg.status = 1
        ) AS all_content
        ORDER BY created_at DESC LIMIT 20
    ");

    $canonicalUrl = SITE_URL . '/' . $catPrefix . '/' . $category['slug'];
    seoFromCategory($category, $allCatPostsStmt->fetchAll(), $catPrefix);
    seoApplyRobots();

    $breadcrumb = $breadcrumbSchema['itemListElement'] ?? [];

    $subCategories = $db->prepare("
        SELECT c.*,
               (
                   SELECT COUNT(DISTINCT pc.post_id)
                   FROM post_categories pc
                   JOIN posts p ON p.id = pc.post_id AND p.status = 1
                   WHERE pc.category_id = c.id
               ) + (
                   SELECT COUNT(DISTINCT pgc.page_id)
                   FROM page_categories pgc
                   JOIN pages pg ON pg.id = pgc.page_id AND pg.status = 1
                   WHERE pgc.category_id = c.id
               ) AS post_count
        FROM categories c
        JOIN category_relations cr ON cr.child_id = c.id
        WHERE cr.parent_id = ? AND c.status = 1
        GROUP BY c.id
        ORDER BY c.sort_order, c.name
    ");
    $subCategories->execute([$catId]);
    $subCats = $subCategories->fetchAll();

    include __DIR__ . '/templates/category.php';
    exit;
}

// ════════════════════════════════════════════════════════════
//  YAZI (POST) DETAY
// ════════════════════════════════════════════════════════════
$postPrefix = $prefixes['url_prefix_post'];
$postSlug   = null;

if ($postPrefix === '' && count($segments) === 1) {
    $postSlug = $seg0;
} elseif ($postPrefix !== '' && $seg0 === $postPrefix && $seg1 !== '' && count($segments) === 2) {
    $postSlug = $seg1;
}

// ════════════════════════════════════════════════════════════
//  SAYFA (PAGE) DETAY
// ════════════════════════════════════════════════════════════
$pagePrefix = $prefixes['url_prefix_page'];
$pageSlug   = null;

if ($pagePrefix === '' && count($segments) === 1) {
    $pageSlug = $seg0;
} elseif ($pagePrefix !== '' && $seg0 === $pagePrefix && $seg1 !== '' && count($segments) === 2) {
    $pageSlug = $seg1;
}

if ($postSlug !== null || $pageSlug !== null) {

    // 1. ÖNCE POST tablosuna bak
    if ($postSlug !== null) {
        $stmt = $db->prepare("
            SELECT p.*,
                   GROUP_CONCAT(DISTINCT c.name ORDER BY c.sort_order SEPARATOR '|') AS cat_names,
                   GROUP_CONCAT(DISTINCT c.slug ORDER BY c.sort_order SEPARATOR '|') AS cat_slugs,
                   (SELECT c2.name FROM categories c2
                    JOIN post_categories pc2 ON pc2.category_id = c2.id
                    WHERE pc2.post_id = p.id ORDER BY c2.sort_order LIMIT 1) AS cat_name,
                   (SELECT c2.slug FROM categories c2
                    JOIN post_categories pc2 ON pc2.category_id = c2.id
                    WHERE pc2.post_id = p.id ORDER BY c2.sort_order LIMIT 1) AS cat_slug
            FROM posts p
            LEFT JOIN post_categories pc ON pc.post_id = p.id
            LEFT JOIN categories c ON c.id = pc.category_id
            WHERE p.slug = ? AND p.status = 1
            GROUP BY p.id
        ");
        $stmt->execute([$postSlug]);
        $post = $stmt->fetch();

        if ($post) {
            $db->prepare("UPDATE posts SET view_count = view_count+1 WHERE id = ?")
               ->execute([(int)$post['id']]);

            $related = [];
            $catIds  = $db->prepare("SELECT category_id FROM post_categories WHERE post_id = ?");
            $catIds->execute([(int)$post['id']]);
            $postCatIds = $catIds->fetchAll(PDO::FETCH_COLUMN);

            if ($postCatIds) {
                // DÜZELTME: IN() içindeki id'ler integer'a cast edildi
                $postCatIds = array_map('intval', $postCatIds);
                $ph         = implode(',', $postCatIds); // integer'lar — PDO params gerekmez
                $r = $db->prepare("
                    SELECT DISTINCT p.id, p.title, p.slug, p.featured_img, p.excerpt, p.content, p.created_at
                    FROM posts p
                    JOIN post_categories pc ON pc.post_id = p.id
                    WHERE pc.category_id IN ($ph) AND p.id != ? AND p.status = 1
                    ORDER BY p.created_at DESC
                    LIMIT 3
                ");
                $r->execute([(int)$post['id']]);
                $related = $r->fetchAll();
            }

            $post['cat_names_arr'] = $post['cat_names'] ? explode('|', $post['cat_names']) : [];
            $post['cat_slugs_arr'] = $post['cat_slugs'] ? explode('|', $post['cat_slugs']) : [];

            $canonicalUrl = SITE_URL . ($postPrefix ? "/$postPrefix" : '') . '/' . $post['slug'];
            seoFromPost($post, $postPrefix);
            seoApplyRobots();
            $breadcrumb = $breadcrumbSchema['itemListElement'] ?? [];

            include __DIR__ . '/templates/single-post.php';
            exit;
        }
    }

    // 2. SONRA PAGE tablosuna bak
    if ($pageSlug !== null) {
        $stmt2 = $db->prepare("SELECT * FROM pages WHERE slug = ? AND status = 1");
        $stmt2->execute([$pageSlug]);
        $page_data = $stmt2->fetch();

        if ($page_data) {
            $layout = _getLayoutSettings($db);

            $canonicalUrl = SITE_URL . ($pagePrefix ? "/$pagePrefix" : '') . '/' . $page_data['slug'];
            seoFromPage($page_data, $pagePrefix);
            seoApplyRobots();
            $breadcrumb = $breadcrumbSchema['itemListElement'] ?? [];

            // DÜZELTME: Template adı slug'a kısıtlandı — path traversal önlendi
            $template = preg_replace('/[^a-z0-9_-]/', '', $page_data['template'] ?? 'default');
            $tplFile  = __DIR__ . '/templates/page-' . $template . '.php';
            if (!file_exists($tplFile)) {
                $tplFile = __DIR__ . '/templates/page-default.php';
            }
            include $tplFile;
            exit;
        }
    }
}

// ── Hiçbir şey eşleşmedi ────────────────────────────────────
_404();

// ════════════════════════════════════════════════════════════
//  YARDIMCI FONKSİYONLAR
// ════════════════════════════════════════════════════════════

function _404(): void {
    http_response_code(404);
    global $pageTitle, $canonicalUrl, $noIndex, $robotsContent,
           $metaDesc, $ogType, $ogImage, $breadcrumbSchema, $schema,
           $faqItems, $articleDate, $articleMod, $articleWordCount, $metaKeywords;

    $pageTitle     = '404 Sayfa Bulunamadı';
    $canonicalUrl  = SITE_URL . strtok($_SERVER['REQUEST_URI'], '?');
    $noIndex       = true;
    $robotsContent = 'noindex, nofollow';

    include __DIR__ . '/templates/header.php';
    ?>
    <section class="section" style="min-height:60vh;display:flex;align-items:center">
        <div class="container" style="text-align:center">
            <div style="font-size:8rem;font-weight:900;color:var(--clr-primary);line-height:1;margin-bottom:20px">404</div>
            <h1 style="font-size:2rem;margin-bottom:10px">Sayfa Bulunamadı</h1>
            <p style="color:var(--clr-gray);margin-bottom:30px">Aradığınız sayfa taşınmış, silinmiş ya da hiç var olmamış olabilir.</p>
            <div style="display:flex;justify-content:center;gap:12px;flex-wrap:wrap">
                <a href="<?= BASE_PATH ?>/" class="btn btn--primary"><i class="fas fa-home"></i> Ana Sayfaya Dön</a>
                <a href="<?= BASE_PATH ?>/<?= _urlPrefixes()['url_prefix_categories'] ?: 'kategoriler' ?>" class="btn btn--outline">Hizmetlere Bak</a>
            </div>
        </div>
    </section>
    <?php
    include __DIR__ . '/templates/footer.php';
}

function _getLayoutSettings(PDO $db): array {
    $s = [];
    // DÜZELTME: LIKE wildcard sorgusu güvenli — kullanıcı girdisi değil
    foreach ($db->query("SELECT `key`, `value` FROM settings WHERE `key` LIKE 'layout_%'") as $row) {
        $s[$row['key']] = $row['value'];
    }
    return array_merge([
        'layout_sidebar'          => '1',
        'layout_sidebar_position' => 'right',
        'layout_breadcrumb'       => '1',
    ], $s);
}
