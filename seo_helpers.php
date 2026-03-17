<?php
/**
 * seo_helpers.php — SEO Yardımcı Fonksiyonları
 * v3: dinamik URL prefix desteği + çoklu kategori + category_relations
 */

function seoSetDefaults(): void
{
    global $pageTitle, $metaDesc, $metaKeywords, $canonicalUrl,
           $ogType, $ogImage, $noIndex, $robotsContent,
           $articleDate, $articleMod, $articleWordCount,
           $breadcrumbSchema, $schema, $faqItems;

    $pageTitle        = getSiteSetting('SITE_TITLE')
                      ?: (getSiteSetting('site_name') . ' | ' . getSiteSetting('SITE_TAGLINE'));
    $metaDesc         = getSiteSetting('SITE_DESCRIPTION');
    $metaKeywords     = getSiteSetting('SITE_KEYWORDS');
    $canonicalUrl     = SITE_URL . '/';
    $ogType           = 'website';
    $ogImage          = _seoOgImage(null);
    $noIndex          = false;
    $robotsContent    = 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1';
    $articleDate      = null;
    $articleMod       = null;
    $articleWordCount = null;
    $breadcrumbSchema = null;
    $schema           = null;
    $faqItems         = [];
}

/**
 * seoFromPost()
 * $postPrefix → url_prefix_post değeri (boş = kök, dolu = /prefix/slug)
 */
function seoFromPost(array $post, string $postPrefix = ''): void
{
    global $pageTitle, $metaDesc, $metaKeywords, $canonicalUrl,
           $ogType, $ogImage, $articleDate, $articleMod, $articleWordCount,
           $breadcrumbSchema, $schema, $faqItems;

    $pageTitle        = $post['meta_title']
                      ?: ($post['title'] . ' | ' . getSiteSetting('site_name'));
    $metaDesc         = $post['meta_desc']
                      ?: _seoClean($post['excerpt'] ?: ($post['content'] ?? ''), 155);
    $metaKeywords     = $post['keywords'] ?: getSiteSetting('SITE_KEYWORDS');

    // Canonical prefix ile
    $canonicalUrl     = SITE_URL . ($postPrefix ? "/$postPrefix" : '') . '/' . $post['slug'];

    $ogType           = 'article';
    $ogImage          = _seoOgImage($post['featured_img'] ?? null);
    $articleDate      = date('c', strtotime($post['created_at']));
    $articleMod       = date('c', strtotime($post['updated_at']));
    $articleWordCount = _seoWordCount($post['content'] ?? '');

    $faqItems = _seoExtractFaq($post['content'] ?? '');

    // Breadcrumb
    $catPrefix = _seoGetPrefix('url_prefix_category', 'kategori');
    $blogPrefix = _seoGetPrefix('url_prefix_blog', 'blog');

    $crumbs = [['name' => 'Anasayfa', 'url' => SITE_URL . '/']];
    if (!empty($post['cat_name']) && !empty($post['cat_slug'])) {
        $crumbs[] = [
            'name' => $post['cat_name'],
            'url'  => SITE_URL . '/' . $catPrefix . '/' . $post['cat_slug'],
        ];
    } else {
        $crumbs[] = ['name' => 'Blog', 'url' => SITE_URL . '/' . $blogPrefix];
    }
    $crumbs[]         = ['name' => $post['title'], 'url' => $canonicalUrl];
    $breadcrumbSchema = _seoBreadcrumb($crumbs);

    // Keywords birleştir
    $keywords = $metaKeywords;
    if (!empty($post['cat_names'])) {
        $catKeywords = implode(', ', explode('|', $post['cat_names']));
        $keywords    = $keywords ? $keywords . ', ' . $catKeywords : $catKeywords;
    }

    $schema = [
        '@context'         => 'https://schema.org',
        '@type'            => 'BlogPosting',
        '@id'              => $canonicalUrl . '#blogposting',
        'headline'         => $post['title'],
        'description'      => $metaDesc,
        'image'            => $ogImage,
        'datePublished'    => $articleDate,
        'dateModified'     => $articleMod,
        'wordCount'        => $articleWordCount,
        'inLanguage'       => 'tr',
        'author'           => ['@id' => SITE_URL . '/#organization'],
        'publisher'        => ['@id' => SITE_URL . '/#organization'],
        'mainEntityOfPage' => ['@id' => $canonicalUrl . '#webpage'],
    ];
    if ($keywords) $schema['keywords'] = $keywords;
}

/**
 * seoFromPage()
 * $pagePrefix → url_prefix_page değeri
 */
function seoFromPage(array $page, string $pagePrefix = ''): void
{
    global $pageTitle, $metaDesc, $metaKeywords, $canonicalUrl,
           $ogImage, $articleMod, $breadcrumbSchema, $schema,
           $faqItems, $noIndex;

    $pageTitle    = $page['meta_title']
                  ?: ($page['title'] . ' | ' . getSiteSetting('site_name'));
    $metaDesc     = $page['meta_desc']
                  ?: _seoClean($page['excerpt'] ?: ($page['content'] ?? ''), 155)
                  ?: getSiteSetting('SITE_DESCRIPTION');
    $metaKeywords = $page['keywords'] ?: getSiteSetting('SITE_KEYWORDS');

    // Canonical prefix ile
    $canonicalUrl = SITE_URL . ($pagePrefix ? "/$pagePrefix" : '') . '/' . $page['slug'];

    $ogImage      = _seoOgImage($page['featured_img'] ?? null);
    $articleMod   = date('c', strtotime($page['updated_at']));

    $faqItems = _seoExtractFaq($page['content'] ?? '');

    $breadcrumbSchema = _seoBreadcrumb([
        ['name' => 'Anasayfa',     'url' => SITE_URL . '/'],
        ['name' => $page['title'], 'url' => $canonicalUrl],
    ]);

    if (mb_stripos($page['title'], 'yedek parça') !== false) {
        $schema = [
            '@context'     => 'https://schema.org',
            '@type'        => 'ItemPage',
            '@id'          => $canonicalUrl . '#itempage',
            'name'         => $page['title'],
            'description'  => $metaDesc,
            'url'          => $canonicalUrl,
            'image'        => $ogImage,
            'dateModified' => $articleMod,
            'inLanguage'   => 'tr',
            'isPartOf'     => ['@id' => SITE_URL . '/#website'],
            'provider'     => ['@id' => SITE_URL . '/#organization'],
        ];
    }

    if (in_array($page['slug'], ['sepet', 'odeme', 'hesabim'], true)) {
        $noIndex = true;
    }
}

/**
 * seoFromCategory()
 * $catPrefix → url_prefix_category değeri
 */
function seoFromCategory(array $cat, array $posts = [], string $catPrefix = 'kategori'): void
{
    global $pageTitle, $metaDesc, $canonicalUrl,
           $ogImage, $breadcrumbSchema, $schema;

    if (!$catPrefix) $catPrefix = _seoGetPrefix('url_prefix_category', 'kategori');

    $pageTitle    = $cat['meta_title']
                  ?: ($cat['name'] . ' | ' . getSiteSetting('site_name'));
    $metaDesc     = $cat['meta_desc']
                  ?: _seoClean($cat['description'] ?? '', 155)
                  ?: ($cat['name'] . ' kategorisindeki içerikler.');
    $canonicalUrl = SITE_URL . '/' . $catPrefix . '/' . $cat['slug'];
    $ogImage      = !empty($cat['image'])
                  ? SITE_URL . '/uploads/' . $cat['image']
                  : _seoOgImage(null);

    // Breadcrumb
    $crumbs = [['name' => 'Anasayfa', 'url' => SITE_URL . '/']];
    if (!empty($cat['parent_slug'])) {
        $crumbs[] = [
            'name' => $cat['parent_name'],
            'url'  => SITE_URL . '/' . $catPrefix . '/' . $cat['parent_slug'],
        ];
    }
    $crumbs[]         = ['name' => $cat['name'], 'url' => $canonicalUrl];
    $breadcrumbSchema = _seoBreadcrumb($crumbs);

    if (!empty($posts)) {
        $listItems = [];
        foreach ($posts as $i => $p) {
            $postPrefix = _seoGetPrefix('url_prefix_post', '');
            $listItems[] = [
                '@type'    => 'ListItem',
                'position' => $i + 1,
                'url'      => SITE_URL . ($postPrefix ? "/$postPrefix" : '') . '/' . $p['slug'],
                'name'     => $p['title'],
            ];
        }
        $schema = [
            '@context'    => 'https://schema.org',
            '@type'       => 'CollectionPage',
            '@id'         => $canonicalUrl . '#collectionpage',
            'name'        => $cat['name'],
            'description' => $metaDesc,
            'url'         => $canonicalUrl,
            'inLanguage'  => 'tr',
            'isPartOf'    => ['@id' => SITE_URL . '/#website'],
            'hasPart'     => $listItems,
        ];
    }
}

function seoApplyRobots(): void
{
    global $noIndex, $robotsContent;
    $robotsContent = $noIndex
        ? 'noindex, nofollow'
        : 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1';
}

// ── İç yardımcılar ──────────────────────────────────────────

/**
 * settings tablosundan prefix al (önbellek yok, config'i kullan)
 */
function _seoGetPrefix(string $key, string $default = ''): string {
    static $cache = [];
    if (!isset($cache[$key])) {
        $cache[$key] = getSiteSetting($key, $default) ?: $default;
    }
    return $cache[$key];
}

function _seoBreadcrumb(array $items): array
{
    $list = [];
    foreach ($items as $i => $item) {
        $list[] = [
            '@type'    => 'ListItem',
            'position' => $i + 1,
            'name'     => $item['name'],
            'item'     => $item['url'],
        ];
    }
    return [
        '@context'        => 'https://schema.org',
        '@type'           => 'BreadcrumbList',
        'itemListElement' => $list,
    ];
}

function _seoOgImage(?string $featuredImg): string
{
    if (!empty($featuredImg)) {
        return SITE_URL . '/uploads/' . ltrim($featuredImg, '/');
    }
    $custom = getSiteSetting('seo_og_image');
    if (!empty($custom)) {
        return SITE_URL . '/' . ltrim($custom, '/');
    }
    return SITE_URL . '/' . ltrim(getSiteSetting('logo_path'), '/');
}

function _seoClean(string $html, int $maxLen = 0): string
{
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', trim($text));
    if ($maxLen > 0 && mb_strlen($text) > $maxLen) {
        $text = mb_substr($text, 0, $maxLen - 1) . '…';
    }
    return $text;
}

function _seoWordCount(string $html): int
{
    return str_word_count(_seoClean($html));
}

function _seoExtractFaq(string $html): array
{
    $faqs = [];
    preg_match_all(
        '/<h[23][^>]*>([^<]+\?[^<]*)<\/h[23]>\s*<p[^>]*>(.*?)<\/p>/is',
        $html,
        $matches,
        PREG_SET_ORDER
    );
    foreach ($matches as $m) {
        $q = _seoClean($m[1]);
        $a = _seoClean($m[2], 300);
        if ($q && $a) {
            $faqs[] = ['q' => $q, 'a' => $a];
        }
    }
    return $faqs;
}


















?>


<?php

function seoHeadExtras(): string
{
    $out = '';

    // ── Arama Motoru Doğrulama ────────────────────────────────
    if ($v = getSiteSetting('seo_google_verify')) {
        $out .= '<meta name="google-site-verification" content="' . h($v) . '">' . "\n";
    }
    if ($v = getSiteSetting('seo_bing_verify')) {
        $out .= '<meta name="msvalidate.01" content="' . h($v) . '">' . "\n";
    }
    if ($v = getSiteSetting('seo_yandex_verify')) {
        $out .= '<meta name="yandex-verification" content="' . h($v) . '">' . "\n";
    }

    // ── Twitter / X Card ─────────────────────────────────────
    $twitterCard = getSiteSetting('seo_twitter_card', 'summary_large_image');
    $twitterSite = getSiteSetting('seo_twitter_site', '');
    $out .= '<meta name="twitter:card" content="' . h($twitterCard) . '">' . "\n";
    if ($twitterSite) {
        $out .= '<meta name="twitter:site" content="' . h($twitterSite) . '">' . "\n";
    }

    // ── Facebook App ID ───────────────────────────────────────
    if ($fbId = getSiteSetting('seo_fb_app_id')) {
        $out .= '<meta property="fb:app_id" content="' . h($fbId) . '">' . "\n";
    }

    // ── Preconnect ────────────────────────────────────────────
    if (getSiteSetting('seo_preconnect', '1') === '1') {
        $pcUrls = array_filter(array_map('trim',
            explode("\n", getSiteSetting('seo_preconnect_urls', ''))
        ));
        foreach ($pcUrls as $pcUrl) {
            if (filter_var($pcUrl, FILTER_VALIDATE_URL)) {
                $out .= '<link rel="preconnect" href="' . h($pcUrl) . '" crossorigin>' . "\n";
            }
        }
    }

    // ── Extra JSON-LD ─────────────────────────────────────────
    if ($jsonld = getSiteSetting('seo_extra_jsonld')) {
        // Basit validasyon: geçerli JSON mü?
        json_decode($jsonld);
        if (json_last_error() === JSON_ERROR_NONE) {
            $out .= '<script type="application/ld+json">' . "\n" . $jsonld . "\n</script>\n";
        }
    }

    // ── Google Analytics / GTM ───────────────────────────────
    if ($gaId = getSiteSetting('seo_ga_id')) {
        if (str_starts_with($gaId, 'GTM-')) {
            // Google Tag Manager
            $out .= <<<HTML
<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
})(window,document,'script','dataLayer','{$gaId}');</script>
HTML;
        } elseif (str_starts_with($gaId, 'G-')) {
            // GA4
            $out .= <<<HTML
<script async src="https://www.googletagmanager.com/gtag/js?id={$gaId}"></script>
<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}
gtag('js',new Date());gtag('config','{$gaId}');</script>
HTML;
        }
    }

    return $out;
}

/**
 * Yeni içerik yayınlandığında otomatik ping.
 * Admin panelinden post kaydedilirken çağrılır:
 *
 *   if (getSiteSetting('seo_auto_ping') === '1') {
 *       require_once __DIR__ . '/../ping.php';
 *       _doPing(false);
 *   }
 */

/**
 * Sayfa türüne göre canonical URL döner.
 * Mevcut seo_helpers.php'deki canonical çıktısına entegre edin.
 */
function seoCanonical(string $url): string
{
    // Trailing slash ayarı
    $slash = getSiteSetting('seo_trailing_slash', 'none');
    $path  = parse_url($url, PHP_URL_PATH) ?? '/';
    $query = parse_url($url, PHP_URL_QUERY);
    $base  = parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST);

    if ($slash === 'add' && !str_ends_with($path, '/')) {
        $path .= '/';
    } elseif ($slash === 'remove' && strlen($path) > 1) {
        $path = rtrim($path, '/');
    }

    $canonical = $base . $path . ($query ? '?' . $query : '');
    return '<link rel="canonical" href="' . h($canonical) . '">' . "\n";
}
