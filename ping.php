<?php
/**
 * ping.php — Arama Motoru Ping Servisi
 */

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

if (!defined('SITE_URL')) {
    require_once __DIR__ . '/config.php';
}

// ── IndexNow anahtar dosyası oluşturma ───────────────────────
if (php_sapi_name() !== 'cli' && isset($_GET['action']) && $_GET['action'] === 'create_indexnow_file') {
    if (session_status() === PHP_SESSION_NONE) session_start();
    header('Content-Type: application/json; charset=utf-8');

    if (!isAdmin()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Yetkisiz erişim']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    $key   = trim($input['key'] ?? '');

    if (!preg_match('/^[a-f0-9]{32,}$/i', $key)) {
        echo json_encode(['ok' => false, 'error' => 'Geçersiz anahtar formatı (min 32 hex karakter)']);
        exit;
    }

    $filePath = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/' . $key . '.txt';

    if (file_put_contents($filePath, $key) === false) {
        echo json_encode(['ok' => false, 'error' => 'Dosya yazılamadı — dizin yazma izni kontrol edin']);
        exit;
    }

    echo json_encode(['ok' => true, 'file' => $key . '.txt']);
    exit;
}

// ── Doğrudan HTTP erişimi ─────────────────────────────────────
if (php_sapi_name() !== 'cli' && isset($_GET['manual'])) {
    if (session_status() === PHP_SESSION_NONE) session_start();

    header('Content-Type: application/json; charset=utf-8');

    // DEBUG modu: ?manual=1&debug=1
    if (isset($_GET['debug'])) {
        echo json_encode([
            'session_csrf'  => $_SESSION['csrf_token'] ?? 'SESSION_YOK',
            'post_csrf'     => $_POST['csrf_token'] ?? 'POST_YOK',
            'header_csrf'   => $_SERVER['HTTP_X_CSRF_TOKEN'] ?? 'HEADER_YOK',
            'is_admin'      => $_SESSION['admin_logged_in'] ?? false,
            'session_id'    => session_id(),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    // CSRF sadece POST icin — GET istegi isAdmin() ile korunur
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfCheck();
    }

    if (!isAdmin()) {
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized — admin oturumu yok']);
        exit;
    }

    $result = _doPing(true);
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}

// CLI çalışması
if (php_sapi_name() === 'cli' && ($argv[1] ?? '') === 'cron') {
    _doPing(false);
    exit;
}

// ═══════════════════════════════════════════════════════════════
function _doPing(bool $verbose = false): array
{
    $siteUrl    = rtrim(SITE_URL, '/');
    $sitemapUrl = $siteUrl . '/sitemap.php';
    $siteName   = getSiteSetting('site_name', 'Site');
    $results    = [];

    $enabledPings = array_filter(array_map('trim',
        explode("\n", getSiteSetting('seo_ping_urls', _defaultPingUrls()))
    ));

    $indexNowKey = getSiteSetting('seo_indexnow_key', '');
    if ($indexNowKey) {
        try {
            $db      = db();
            $pfx     = _pingPrefixes($db);
            $post    = $pfx['url_prefix_post'] ?? '';
            $newUrls = [];
            $rows    = $db->query("
                SELECT slug FROM posts
                WHERE status = 1 AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
                ORDER BY created_at DESC LIMIT 100
            ")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $slug) {
                $newUrls[] = $siteUrl . ($post ? "/{$post}/{$slug}" : "/{$slug}");
            }
            if ($newUrls) {
                $results['indexnow'] = _pingIndexNow($siteUrl, $indexNowKey, $newUrls);
            }
        } catch (Throwable $e) {
            $results['indexnow'] = ['status' => 'error', 'msg' => $e->getMessage()];
        }
    }

    $results['google_sitemap'] = _httpGet("https://www.google.com/ping?sitemap=" . urlencode($sitemapUrl));
    $results['bing_sitemap']   = _httpGet("https://www.bing.com/ping?sitemap=" . urlencode($sitemapUrl));

    foreach ($enabledPings as $pingUrl) {
        if (empty($pingUrl) || str_starts_with($pingUrl, '#')) continue;
        $label = parse_url($pingUrl, PHP_URL_HOST) ?: $pingUrl;
        $results['rpc_' . $label] = _xmlRpcPing($pingUrl, $siteName, $siteUrl);
    }

    try {
        $db = db();
        $db->prepare("UPDATE settings SET `value`=?, `updated_at`=NOW() WHERE `key`='last_ping_at'")
           ->execute([date('Y-m-d H:i:s')]);
        $db->prepare("UPDATE settings SET `value`=?, `updated_at`=NOW() WHERE `key`='last_ping_url'")
           ->execute([$sitemapUrl]);
    } catch (Throwable $e) {}

    return $results;
}

function _pingIndexNow(string $siteUrl, string $key, array $urls): array
{
    $host    = parse_url($siteUrl, PHP_URL_HOST);
    $payload = json_encode([
        'host'        => $host,
        'key'         => $key,
        'keyLocation' => $siteUrl . '/' . $key . '.txt',
        'urlList'     => array_values(array_unique($urls)),
    ]);
    $out = [];
    foreach (['bing' => 'https://api.indexnow.org/indexnow', 'yandex' => 'https://yandex.com/indexnow'] as $name => $ep) {
        $out[$name] = _httpPost($ep, $payload, ['Content-Type: application/json; charset=utf-8']);
    }
    return $out;
}

function _xmlRpcPing(string $pingUrl, string $siteName, string $siteUrl): array
{
    $xml = '<?xml version="1.0"?><methodCall>'
         . '<methodName>weblogUpdates.ping</methodName>'
         . '<params>'
         . '<param><value><string>' . htmlspecialchars($siteName, ENT_XML1) . '</string></value></param>'
         . '<param><value><string>' . htmlspecialchars($siteUrl,  ENT_XML1) . '</string></value></param>'
         . '</params></methodCall>';
    return _httpPost($pingUrl, $xml, ['Content-Type: text/xml']);
}

function _httpGet(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT      => 'CMS-Pinger/1.0',
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['status' => $code, 'ok' => ($code >= 200 && $code < 300), 'error' => $err ?: null];
}

function _httpPost(string $url, string $body, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_USERAGENT      => 'CMS-Pinger/1.0',
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['status' => $code, 'ok' => ($code >= 200 && $code < 300), 'error' => $err ?: null];
}

function _pingPrefixes(PDO $db): array
{
    try {
        $rows = $db->query("SELECT `key`,`value` FROM settings WHERE `key` LIKE 'url_prefix_%'")
                   ->fetchAll(PDO::FETCH_KEY_PAIR);
        return array_merge(['url_prefix_post' => '', 'url_prefix_category' => 'kategori'], $rows);
    } catch (Throwable $e) { return []; }
}

function _defaultPingUrls(): string
{
    return implode("\n", [
        'https://rpc.pingomatic.com/',
        'https://ping.blogs.yam.com/',
        'https://blogsearch.google.com/ping/RPC2',
        'https://ping.feedburner.com/',
        'https://www.blogdigger.com/RPC2',
        'https://ping.blo.gs/',
    ]);
}