<?php
/**
 * traffic_tracker.php — Ziyaretçi kaynak takibi
 * Router veya her sayfanın başında çağrılır:
 *   require_once __DIR__ . '/traffic_tracker.php'; trackVisit();
 */

function trackVisit(): void {
    $uri = $_SERVER['REQUEST_URI'] ?? '';

    // Admin sayfalarını atla
    if (str_contains($uri, '/admin')) return;

    // Sistem & teknik yolları atla
    $skipPrefixes = ['/.well-known', '/wp-', '/xmlrpc', '/favicon', '/robots', '/sitemap', '/ads.txt', '/ping.php'];
    foreach ($skipPrefixes as $prefix) {
        if (str_starts_with($uri, $prefix)) return;
    }

    // Statik dosyaları atla
    if (preg_match('/\.(css|js|png|jpg|jpeg|gif|webp|svg|ico|woff|woff2|ttf|map)(\?|$)/i', $uri)) return;

    // Bot'ları atla (genişletilmiş liste)
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    if (!$ua) return; // UA yoksa kesinlikle bot
    if (preg_match('/bot|crawl|spider|slurp|facebookexternalhit|curl|wget|python|java|go-http|axios|libwww|scan|check|monitor|uptimerobot|pingdom/i', $ua)) return;

    try {
        $db = db();
        _ensureTrafficTable($db);

        $referer  = $_SERVER['HTTP_REFERER'] ?? '';

        // UTM parametreleri varsa öncelikli kullan (Google Ads, kampanyalar)
        $utmSource = $_GET['utm_source'] ?? '';
        $utmMedium = $_GET['utm_medium'] ?? '';

        if ($utmSource) {
            $source = strtolower($utmSource);
            $medium = $utmMedium ? strtolower($utmMedium) : 'campaign';
        } else {
            $source = _parseSource($referer);
            $medium = _parseMedium($referer, $source);
        }
        $page     = strtok($uri, '?'); // query string olmadan
        $ip       = _getIp();
        $ipHash   = hash('sha256', $ip . date('Y-m-d')); // günlük hash — gizlilik

        // Aynı hash+sayfa bugün zaten loglandıysa atla (tekrar sayma)
        $exists = $db->prepare(
            "SELECT id FROM traffic_log WHERE ip_hash = ? AND page = ? AND DATE(visited_at) = CURDATE() LIMIT 1"
        );
        $exists->execute([$ipHash, $page]);
        if ($exists->fetch()) return;

        $db->prepare(
            "INSERT INTO traffic_log (source, medium, referer_url, page, ip_hash, user_agent, visited_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())"
        )->execute([
            $source,
            $medium,
            mb_substr($referer, 0, 500),
            mb_substr($page, 0, 500),
            $ipHash,
            mb_substr($ua, 0, 300),
        ]);
    } catch (Throwable $e) {
        // Sessizce geç — tracking hatası siteyi bozmasın
        if (defined('DEBUG') && DEBUG) error_log('Traffic tracker: ' . $e->getMessage());
    }
}

function _ensureTrafficTable(PDO $db): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    $db->exec("CREATE TABLE IF NOT EXISTS traffic_log (
        id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        source      VARCHAR(100) NOT NULL DEFAULT 'direct',
        medium      VARCHAR(100) NOT NULL DEFAULT 'none',
        referer_url VARCHAR(500),
        page        VARCHAR(500),
        ip_hash     VARCHAR(64),
        user_agent  VARCHAR(300),
        visited_at  DATETIME NOT NULL,
        INDEX idx_source     (source),
        INDEX idx_visited    (visited_at),
        INDEX idx_page       (page(100))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function _parseSource(string $referer): string {
    if (!$referer) return 'direct';

    $host = strtolower(parse_url($referer, PHP_URL_HOST) ?? '');
    $host = preg_replace('/^www\./', '', $host);

    // Kendi domain'inden gelen referer → direct say
    $ownHost = strtolower(parse_url(SITE_URL, PHP_URL_HOST) ?? '');
    $ownHost = preg_replace('/^www\./', '', $ownHost);
    if ($host === $ownHost) return 'direct';

    $sources = [
        'google'    => ['google.com', 'google.com.tr', 'google.co.uk', 'google.de', 'google.fr'],
        'bing'      => ['bing.com'],
        'yahoo'     => ['yahoo.com', 'search.yahoo.com'],
        'yandex'    => ['yandex.com', 'yandex.ru'],
        'duckduckgo'=> ['duckduckgo.com'],
        'facebook'  => ['facebook.com', 'fb.com', 'l.facebook.com'],
        'instagram' => ['instagram.com', 'l.instagram.com'],
        'twitter'   => ['t.co', 'twitter.com', 'x.com'],
        'reddit'    => ['reddit.com', 'redd.it'],
        'pinterest' => ['pinterest.com', 'pin.it'],
        'youtube'   => ['youtube.com', 'youtu.be'],
        'linkedin'  => ['linkedin.com', 'lnkd.in'],
    ];

    foreach ($sources as $name => $domains) {
        foreach ($domains as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return $name;
            }
        }
    }

    // Bilinen arama motoru değil ama referer var → referral
    return $host ?: 'direct';
}

function _parseMedium(string $referer, string $source): string {
    if (!$referer) return 'direct';

    $searchEngines = ['google', 'bing', 'yahoo', 'yandex', 'duckduckgo'];
    if (in_array($source, $searchEngines)) return 'organic';

    $social = ['facebook', 'instagram', 'twitter', 'reddit', 'pinterest', 'youtube', 'linkedin'];
    if (in_array($source, $social)) return 'social';

    return 'referral';
}

function _getIp(): string {
    foreach (['HTTP_CF_CONNECTING_IP','HTTP_X_FORWARDED_FOR','HTTP_X_REAL_IP','REMOTE_ADDR'] as $key) {
        $ip = $_SERVER[$key] ?? '';
        if ($ip) return explode(',', $ip)[0];
    }
    return '0.0.0.0';
}