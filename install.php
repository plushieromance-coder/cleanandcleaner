<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// ============================================================
//  KİLİT KONTROLÜ
// ============================================================
if (file_exists(__DIR__ . '/install.lock')) {
    http_response_code(403);
    die(<<<HTML
<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>Kilitli</title>
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;700&display=swap" rel="stylesheet">
<style>*{box-sizing:border-box;margin:0;padding:0}body{font-family:'Outfit',sans-serif;background:#0f172a;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px}.box{background:#1e293b;border:1px solid #334155;border-radius:16px;padding:40px;max-width:480px;width:100%;text-align:center}.icon{font-size:3rem;margin-bottom:16px}h1{color:#f1f5f9;font-size:1.4rem;margin-bottom:10px}p{color:#94a3b8;font-size:.88rem;line-height:1.7;margin-bottom:10px}code{background:#0f172a;color:#fb923c;padding:2px 8px;border-radius:4px}.warn{background:#450a0a;border-radius:8px;padding:14px;color:#fca5a5;font-size:.82rem;line-height:1.6;margin-top:16px}</style>
</head><body><div class="box"><div class="icon">&#128274;</div><h1>Kurulum Zaten Tamamlandı</h1><p>Bu CMS daha önce kuruldu ve <code>install.lock</code> ile kilitlendi.</p><p>Yeniden kurmak için sunucudan <code>install.lock</code> dosyasını silin.</p><div class="warn">&#9888; Güvenlik için <code>install.php</code>, <code>install.lock</code> ve <code>gozlemeci_cms.sql</code> dosyalarını sunucudan silmeniz önerilir.</div></div></body></html>
HTML);
}

session_start();

// ============================================================
//  PATH BAZLI SESSION İZOLASYONU
//  install.php farklı bir dizinden (cmsv1 &#8594; cmsv2 gibi) ya da
//  hiç ?step parametresi olmadan (ilk ziyaret) açıldığında
//  eski session verilerini temizle — adım 6'ya atlamaması için.
// ============================================================
$_current_install_path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');

$_is_fresh_open = !isset($_GET['step']) && $_SERVER['REQUEST_METHOD'] !== 'POST';
$_path_changed  = isset($_SESSION['_install_path']) && $_SESSION['_install_path'] !== $_current_install_path;

if ($_is_fresh_open || $_path_changed) {
    session_unset();
    session_destroy();
    session_start();
}
$_SESSION['_install_path'] = $_current_install_path;

// ============================================================
//  ADIM & DURUM
// ============================================================
$step            = (int)($_GET['step'] ?? $_SESSION['install_step'] ?? 1);
$errors          = [];
$base_path_error = '';

// GET ile geri dönüşlerde ilgili session verilerini temizle
if (isset($_GET['step'])) {
    $goto = (int)$_GET['step'];
    if ($goto <= 1) {
        session_unset(); session_destroy(); session_start();
    } elseif ($goto === 2) {
        unset($_SESSION['db_mode'], $_SESSION['db_conn'], $_SESSION['db_list'], $_SESSION['install']);
        $_SESSION['install_step'] = 2;
    } elseif ($goto === 3) {
        // listed=1 parametresi varsa db_conn/db_list'i koru (fetch sonrası redirect)
        if (!isset($_GET['listed'])) {
            unset($_SESSION['db_conn'], $_SESSION['db_list']);
        }
        unset($_SESSION['install']);
        $_SESSION['install_step'] = 3;
    } elseif ($goto === 4) {
        unset($_SESSION['install']['admin_user'], $_SESSION['install']['admin_pass'], $_SESSION['install']['demo_data']);
        $_SESSION['install_step'] = 4;
    }
    $step = $goto;
}

// ============================================================
//  YARDIMCI FONKSİYONLAR
// ============================================================
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function check_base_path(string $bp, string &$err): bool {
    $script_dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
    if ($bp !== '') {
        $expected = rtrim('/' . ltrim($bp, '/'), '/');
        if ($script_dir !== $expected) {
            $err = 'install.php şu anda <strong>' . htmlspecialchars($script_dir) . '</strong> konumunda çalışıyor, '
                 . 'siz <strong>' . htmlspecialchars($expected) . '</strong> girdiniz. '
                 . '<strong>' . htmlspecialchars($script_dir) . '</strong> olarak düzeltin.';
            return false;
        }
    } else {
        if ($script_dir !== '') {
            $err = 'install.php <strong>' . htmlspecialchars($script_dir) . '</strong> konumunda çalışıyor. '
                 . 'Base Path olarak <strong>' . htmlspecialchars($script_dir) . '</strong> girmelisiniz.';
            return false;
        }
    }
    return true;
}

function run_sql(PDO $pdo, string $sql_raw, array &$log, array &$errs): void {
    $pdo->exec("SET FOREIGN_KEY_CHECKS=0");
    $pdo->exec("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'");

    $clean = preg_replace('/^--.*$/m', '', $sql_raw);
    $clean = preg_replace('/\/\*.*?\*\//s', '', $clean);

    $stmts = []; $cur = ''; $in_str = false; $sc = '';
    for ($i = 0, $len = strlen($clean); $i < $len; $i++) {
        $c = $clean[$i];
        if (!$in_str && ($c === "'" || $c === '"')) { $in_str = true; $sc = $c; $cur .= $c; }
        elseif ($in_str && $c === $sc && ($i === 0 || $clean[$i-1] !== '\\')) { $in_str = false; $cur .= $c; }
        elseif (!$in_str && $c === ';') { if (trim($cur)) $stmts[] = trim($cur); $cur = ''; }
        else { $cur .= $c; }
    }
    if (trim($cur)) $stmts[] = trim($cur);

    $n = 0;
    foreach ($stmts as $s) {
        if (!$s || !preg_match('/^(CREATE|INSERT|ALTER|SET|DROP|COMMIT|START|LOCK|UNLOCK)/i', $s)) continue;
        try { $pdo->exec($s); $n++; }
        catch (PDOException $e) {
            $msg = $e->getMessage();
            if (!str_contains($msg,'already exists') && !str_contains($msg,'Duplicate entry'))
                $errs[] = 'SQL hatası: ' . $msg;
        }
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS=1");
    $log[] = ['ok', "{$n} SQL ifadesi çalıştırıldı."];
}

// ============================================================
//  CONFIG.PHP OLUŞTURUCU
// ============================================================
function generate_config(array $c): string {
    $now = date('Y-m-d H:i:s');
    $e = fn($s) => str_replace("'", "\\'", $s);
    $hash = password_hash($c['admin_pass'], PASSWORD_DEFAULT);
    return <<<PHP
<?php
// Oluşturulma: {$now}
define('BASE_PATH', '{$e($c['base_path'])}');
define('SITE_URL',  '{$e($c['site_url'])}');
define('DB_HOST',    '{$e($c['db_host'])}');
define('DB_NAME',    '{$e($c['db_name'])}');
define('DB_USER',    '{$e($c['db_user'])}');
define('DB_PASS',    '{$e($c['db_pass'])}');
define('DB_CHARSET', 'utf8mb4');
define('ADMIN_USER',      '{$e($c['admin_user'])}');
define('ADMIN_PASS_HASH', '{$e($hash)}');
define('POSTS_PER_PAGE', 10);
define('UPLOAD_DIR',     __DIR__ . '/uploads/');
define('CACHE_DIR',      __DIR__ . '/cache/');
define('CACHE_ENABLED',  false);
define('DEBUG',          false);
date_default_timezone_set('Europe/Istanbul');
if (DEBUG) { ini_set('display_errors', 1); error_reporting(E_ALL); }
else { ini_set('display_errors', 0); error_reporting(0); }

function db(): PDO {
    static \$pdo = null;
    if (\$pdo === null) {
        try {
            \$pdo = new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset='.DB_CHARSET, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException \$e) {
            error_log('DB error: '.\$e->getMessage());
            die('Sunucu hatası.');
        }
    }
    return \$pdo;
}
function h(string \$s): string { return htmlspecialchars(\$s, ENT_QUOTES, 'UTF-8'); }
function slug(string \$t): string {
    \$tr=['ş'=>'s','Ş'=>'S','ı'=>'i','İ'=>'I','ğ'=>'g','Ğ'=>'G','ü'=>'u','Ü'=>'U','ö'=>'o','Ö'=>'O','ç'=>'c','Ç'=>'C'];
    \$t=strtr(\$t,\$tr); \$t=strtolower(trim(\$t));
    \$t=preg_replace('/[^a-z0-9\s-]/','',\$t); \$t=preg_replace('/[\s-]+/','-',\$t);
    return trim(\$t,'-');
}
function siteUrl(string \$p=''): string { return BASE_PATH.'/'.ltrim(\$p,'/'); }
function redirect(string \$p): void { header('Location:'.(str_starts_with(\$p,'http')?\$p:siteUrl(\$p))); exit; }
function url(string \$p=''): string { return rtrim(SITE_URL,'/').'/'.ltrim(\$p,'/'); }
function asset(string \$p): string { return siteUrl('assets/'.\$p); }
function timeAgo(string \$d): string {
    \$diff=time()-strtotime(\$d);
    if(\$diff<60) return 'Az önce';
    if(\$diff<3600) return floor(\$diff/60).' dakika önce';
    if(\$diff<86400) return floor(\$diff/3600).' saat önce';
    if(\$diff<604800) return floor(\$diff/86400).' gün önce';
    return date('d.m.Y',strtotime(\$d));
}
function excerpt(string \$t, int \$l=160): string { \$t=strip_tags(\$t); return mb_strlen(\$t)<=\$l?\$t:mb_substr(\$t,0,\$l).'...'; }
function isAdmin(): bool { return isset(\$_SESSION['admin_logged_in'])&&\$_SESSION['admin_logged_in']===true; }
function requireAdmin(): void { if(session_status()===PHP_SESSION_NONE)session_start(); if(!isAdmin())redirect('admin/login.php'); }
function safeUpload(array \$f, string \$dir): string|false {
    \$a=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp'];
    \$ext=strtolower(pathinfo(\$f['name'],PATHINFO_EXTENSION));
    if(!isset(\$a[\$ext]))return false;
    \$fi=finfo_open(FILEINFO_MIME_TYPE); \$m=finfo_file(\$fi,\$f['tmp_name']); finfo_close(\$fi);
    if(!in_array(\$m,\$a,true))return false;
    \$n=bin2hex(random_bytes(8)).'.'.\$ext;
    if(!move_uploaded_file(\$f['tmp_name'],rtrim(\$dir,'/').'/'.\$n))return false;
    return \$n;
}
function csrfToken(): string {
    if(session_status()===PHP_SESSION_NONE)session_start();
    if(empty(\$_SESSION['csrf_token']))\$_SESSION['csrf_token']=bin2hex(random_bytes(32));
    return \$_SESSION['csrf_token'];
}
function csrfCheck(): void {
    if(session_status()===PHP_SESSION_NONE)session_start();
    \$t=\$_POST['csrf_token']??\$_SERVER['HTTP_X_CSRF_TOKEN']??'';
    if(!hash_equals(\$_SESSION['csrf_token']??'',\$t)){http_response_code(403);die('CSRF hatası.');}
}
function getSiteSetting(string \$k, string \$d=''): string {
    static \$s=null;
    if(\$s===null){try{\$s=db()->query("SELECT `key`,`value` FROM settings")->fetchAll(PDO::FETCH_KEY_PAIR)?:[];}catch(PDOException \$e){\$s=[];}}
    return \$s[\$k]??\$d;
}
define('THEME_DIR',__DIR__.'/themes/');
function getCurrentTheme(): string { return getSiteSetting('current_theme')?:'default'; }
function themePath(string \$f): string {
    \$t=preg_replace('/[^a-z0-9_-]/i','',getCurrentTheme());
    \$p=THEME_DIR.\$t.'/'.\$f;
    return file_exists(\$p)?\$p:THEME_DIR.'default/'.\$f;
}
PHP;
}

// ============================================================
//  POST İŞLEYİCİLER
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // &#9472;&#9472; ADIM 1: Site URL & Base Path &#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;
    if ($action === 'save_site') {
        $site_url  = rtrim(trim($_POST['site_url'] ?? ''), '/');
        $base_path = trim($_POST['base_path'] ?? '');

        if (!$site_url) $errors[] = 'Site URL zorunludur.';
        if (!check_base_path($base_path, $base_path_error)) $errors[] = 'base_path';

        if (!$errors) {
            $_SESSION['site_url']     = $site_url;
            $_SESSION['base_path']    = $base_path;
            $_SESSION['install_step'] = 2;
            header('Location: ?step=2'); exit;
        }
        $step = 1;
    }

    // &#9472;&#9472; ADIM 2: DB Modu &#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;
    if ($action === 'save_db_mode') {
        if (empty($_SESSION['site_url'])) { header('Location: ?step=1'); exit; }
        $mode = $_POST['db_mode'] ?? '';
        if (!in_array($mode, ['new', 'existing'])) {
            $errors[] = 'Lütfen bir seçenek belirleyin.';
            $step = 2;
        } else {
            $_SESSION['db_mode']      = $mode;
            $_SESSION['install_step'] = 3;
            header('Location: ?step=3'); exit;
        }
    }

    // &#9472;&#9472; ADIM 3a: Yeni DB & Kullanıcı Oluştur &#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;
    if ($action === 'create_db') {
        if (empty($_SESSION['db_mode'])) { header('Location: ?step=2'); exit; }

        $db_host   = trim($_POST['db_host']   ?? 'localhost');
        $db_name   = preg_replace('/[^a-zA-Z0-9_]/', '', trim($_POST['db_name'] ?? ''));
        $db_user   = preg_replace('/[^a-zA-Z0-9_@%.-]/', '', trim($_POST['db_user'] ?? ''));
        $db_pass   = $_POST['db_pass']   ?? '';
        $root_user = trim($_POST['root_user'] ?? 'root');
        $root_pass = $_POST['root_pass'] ?? '';

        if (!$db_host)   $errors[] = 'DB Host zorunludur.';
        if (!$db_name)   $errors[] = 'Veritabanı adı zorunludur (harf, rakam, _ ).';
        if (!$db_user)   $errors[] = 'Kullanıcı adı zorunludur.';
        if (!$db_pass)   $errors[] = 'Kullanıcı şifresi zorunludur.';
        if (!$root_user) $errors[] = 'Sunucu kullanıcı adı zorunludur.';

        if (!$errors) {
            try {
                $pdo_r = new PDO("mysql:host={$db_host};charset=utf8mb4", $root_user, $root_pass,
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $pdo_r->exec("CREATE DATABASE IF NOT EXISTS `{$db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci");
                $pdo_r->exec("CREATE USER IF NOT EXISTS '{$db_user}'@'localhost' IDENTIFIED BY " . $pdo_r->quote($db_pass));
                $pdo_r->exec("GRANT ALL PRIVILEGES ON `{$db_name}`.* TO '{$db_user}'@'localhost'");
                $pdo_r->exec("FLUSH PRIVILEGES");

                $_SESSION['install'] = [
                    'db_host'    => $db_host,
                    'db_name'    => $db_name,
                    'db_user'    => $db_user,
                    'db_pass'    => $db_pass,
                    'db_charset' => 'utf8mb4',
                    'site_url'   => $_SESSION['site_url'],
                    'base_path'  => $_SESSION['base_path'],
                    'db_created' => true,
                ];
                $_SESSION['install_step'] = 4;
                header('Location: ?step=4'); exit;
            } catch (PDOException $e) {
                $errors[] = 'İşlem başarısız: ' . htmlspecialchars($e->getMessage());
            }
        }
        $step = 3;
    }

    // &#9472;&#9472; ADIM 3b: Mevcut DB — Listele &#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;
    if ($action === 'fetch_dbs') {
        if (empty($_SESSION['db_mode'])) { header('Location: ?step=2'); exit; }

        $db_host = trim($_POST['db_host'] ?? 'localhost');
        $db_user = trim($_POST['db_user'] ?? '');
        $db_pass = $_POST['db_pass'] ?? '';

        if (!$db_user) { $errors[] = 'Kullanıcı adı zorunludur.'; }
        else {
            try {
                $pdo_t = new PDO("mysql:host={$db_host};charset=utf8mb4", $db_user, $db_pass,
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $all   = $pdo_t->query("SHOW DATABASES")->fetchAll(PDO::FETCH_COLUMN);
                $skip  = ['information_schema','performance_schema','mysql','sys','phpmyadmin'];
                $_SESSION['db_list'] = array_values(array_filter($all, fn($d) => !in_array(strtolower($d), $skip)));
                $_SESSION['db_conn'] = compact('db_host','db_user','db_pass');
                $_SESSION['install_step'] = 3;
                header('Location: ?step=3&listed=1'); exit;
            } catch (PDOException $e) {
                $_SESSION['fetch_error'] = 'Bağlantı kurulamadı: ' . htmlspecialchars($e->getMessage());
                header('Location: ?step=3'); exit;
            }
        }
        header('Location: ?step=3'); exit;
    }

    // &#9472;&#9472; ADIM 3b: Mevcut DB — Seç &#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;
    if ($action === 'select_db') {
        if (empty($_SESSION['db_conn'])) { header('Location: ?step=3'); exit; }

        $db_name = trim($_POST['db_name'] ?? '');
        $conn    = $_SESSION['db_conn'];

        if (!$db_name) {
            $_SESSION['select_error'] = 'Lütfen bir veritabanı seçin.';
            header('Location: ?step=3&listed=1'); exit;
        } else {
            try {
                new PDO("mysql:host={$conn['db_host']};dbname={$db_name};charset=utf8mb4",
                    $conn['db_user'], $conn['db_pass'],
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

                $_SESSION['install'] = [
                    'db_host'    => $conn['db_host'],
                    'db_name'    => $db_name,
                    'db_user'    => $conn['db_user'],
                    'db_pass'    => $conn['db_pass'],
                    'db_charset' => 'utf8mb4',
                    'site_url'   => $_SESSION['site_url'],
                    'base_path'  => $_SESSION['base_path'],
                    'db_created' => false,
                ];
                unset($_SESSION['db_conn'], $_SESSION['db_list']);
                $_SESSION['install_step'] = 4;
                header('Location: ?step=4'); exit;
            } catch (PDOException $e) {
                $_SESSION['select_error'] = 'Bağlantı hatası: ' . htmlspecialchars($e->getMessage());
                header('Location: ?step=3&listed=1'); exit;
            }
        }
    }

    // &#9472;&#9472; ADIM 4: Admin Bilgileri &#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;
    if ($action === 'save_admin') {
        if (empty($_SESSION['install'])) { header('Location: ?step=1'); exit; }

        $admin_user  = trim($_POST['admin_user'] ?? '');
        $admin_pass  = $_POST['admin_pass']  ?? '';
        $admin_pass2 = $_POST['admin_pass2'] ?? '';
        $demo_data   = isset($_POST['demo_data']);

        if (!$admin_user)             $errors[] = 'Kullanıcı adı boş olamaz.';
        if (strlen($admin_pass) < 8)  $errors[] = 'Şifre en az 8 karakter olmalıdır.';
        if ($admin_pass !== $admin_pass2) $errors[] = 'Şifreler eşleşmiyor.';

        if (!$errors) {
            $_SESSION['install']['admin_user'] = $admin_user;
            $_SESSION['install']['admin_pass'] = $admin_pass;
            $_SESSION['install']['demo_data']  = $demo_data;
            $_SESSION['install_step'] = 5;
            header('Location: ?step=5'); exit;
        }
        $step = 4;
    }

    // &#9472;&#9472; ADIM 5: Kurulumu Gerçekleştir &#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;&#9472;
    if ($action === 'run_install') {
        if (empty($_SESSION['install'])) { header('Location: ?step=1'); exit; }

        $cfg  = $_SESSION['install'];
        $ierr = [];
        $ilog = [];

        // 1) DB bağlantısı
        try {
            $pdo = new PDO("mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset={$cfg['db_charset']}",
                $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $ilog[] = ['ok', 'Veritabanı bağlantısı başarılı.'];
        } catch (PDOException $e) { $ierr[] = 'DB bağlantı hatası: ' . $e->getMessage(); }

        if (!$ierr) {
            // 2) SQL
            $sql_file = __DIR__ . '/gozlemeci_cms.sql';
            if (file_exists($sql_file)) {
                $sql_raw = file_get_contents($sql_file);
                if (!$cfg['demo_data']) {
                    // INSERT'leri çıkar
                    $lines = explode("\n", $sql_raw); $out = []; $skip = false;
                    foreach ($lines as $l) {
                        if (preg_match('/^INSERT\s+INTO/i', $l)) $skip = true;
                        if ($skip && preg_match('/^(CREATE|ALTER|SET|COMMIT|\/\*|--|\s*$)/i', $l)) $skip = false;
                        if (!$skip) $out[] = $l;
                    }
                    $sql_raw = implode("\n", $out);
                    $ilog[] = ['ok', 'Şema hazırlandı (demo içerik yok).'];
                } else {
                    $ilog[] = ['ok', 'Demo içerik SQL okundu.'];
                }
                run_sql($pdo, $sql_raw, $ilog, $ierr);
            } else {
                $ilog[] = ['warn', 'gozlemeci_cms.sql bulunamadı.'];
            }

            // 3) config.php yaz
            if (!$ierr) {
                $cfg_content = generate_config($cfg);
                if (file_put_contents(__DIR__ . '/config.php', $cfg_content) !== false) {
                    $ilog[] = ['ok', 'config.php yazıldı.'];

                    // .htaccess RewriteBase güncelle
                    $ht_path = __DIR__ . '/.htaccess';
                    if (file_exists($ht_path)) {
                        $ht  = file_get_contents($ht_path);
                        $rb  = ($cfg['base_path'] !== '') ? rtrim($cfg['base_path'], '/') . '/' : '/';
                        $ht  = preg_replace('/^RewriteBase\s+\S+/m', 'RewriteBase ' . $rb, $ht);
                        file_put_contents($ht_path, $ht)
                            ? $ilog[] = ['ok',   '.htaccess RewriteBase &#8594; ' . $rb]
                            : $ilog[] = ['warn', '.htaccess yazılamadı, RewriteBase\'i elle ayarlayın.'];
                    } else {
                        $ilog[] = ['warn', '.htaccess bulunamadı.'];
                    }

                    file_put_contents(__DIR__ . '/install.lock',
                        date('Y-m-d H:i:s') . ' tarihinde kurulum tamamlandı.' . PHP_EOL);
                    $ilog[] = ['ok', 'install.lock oluşturuldu.'];
                } else {
                    $ierr[] = 'config.php yazılamadı! Klasör yazma iznini kontrol edin.';
                }
            }
        }

        $_SESSION['install_log'] = $ilog;
        if ($ierr) {
            $_SESSION['install_errors'] = $ierr;
            $_SESSION['install_step']   = 5;
            header('Location: ?step=5'); exit;
        } else {
            unset($_SESSION['install']);
            $_SESSION['install_step'] = 6;
            header('Location: ?step=6'); exit;
        }
    }
}

// ============================================================
//  SAYFA DEĞİŞKENLERİ
// ============================================================
$install_log    = $_SESSION['install_log']    ?? [];
$install_errors = $_SESSION['install_errors'] ?? [];
$fetch_error    = $_SESSION['fetch_error']    ?? '';
$select_error   = $_SESSION['select_error']   ?? '';
unset($_SESSION['install_log'], $_SESSION['install_errors'],
      $_SESSION['fetch_error'], $_SESSION['select_error']);

$step_labels = ['Site', 'Veritabanı', 'DB Detay', 'Admin', 'Tamamlandı'];
$vs = $step >= 6 ? 6 : $step; // görsel adım

?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>gozlemeci CMS — Kurulum</title>
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Outfit',sans-serif;background:#0f172a;min-height:100vh;display:flex;align-items:flex-start;justify-content:center;padding:40px 16px}
.wrap{width:100%;max-width:640px}
.hd{text-align:center;margin-bottom:32px}
.logo{display:inline-flex;align-items:center;justify-content:center;width:64px;height:64px;background:#e8420a;border-radius:16px;font-size:28px;margin-bottom:14px}
h1{color:#fff;font-size:1.7rem;font-weight:700}
.subtitle{color:#94a3b8;font-size:.9rem;margin-top:4px}

.steps{display:flex;align-items:center;margin-bottom:28px}
.step-item{display:flex;flex-direction:column;align-items:center;gap:6px;flex:1;min-width:0}
.step-circle{width:36px;height:36px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:.85rem;flex-shrink:0}
.step-circle.done{background:#22c55e;color:#fff}
.step-circle.active{background:#e8420a;color:#fff;box-shadow:0 0 0 4px rgba(232,66,10,.25)}
.step-circle.pending{background:#1e293b;color:#475569;border:2px solid #334155}
.step-label{font-size:.7rem;color:#64748b;font-weight:500;text-align:center;white-space:nowrap}
.step-label.active{color:#e8420a}
.step-line{flex:1;height:2px;background:#1e293b;margin-bottom:22px;min-width:8px}
.step-line.done{background:#22c55e}

.card{background:#1e293b;border-radius:16px;padding:32px;border:1px solid #334155;margin-bottom:20px}
.card-title{font-size:1.1rem;font-weight:700;color:#f1f5f9;margin-bottom:6px}
.card-desc{font-size:.85rem;color:#94a3b8;margin-bottom:24px;line-height:1.6}

.form-group{margin-bottom:18px}
label.field-label{display:block;font-size:.8rem;font-weight:600;color:#cbd5e1;margin-bottom:6px}
.req{color:#ef4444}
input[type=text],input[type=password],input[type=url],select{
    width:100%;padding:11px 14px;background:#0f172a;border:1.5px solid #334155;
    border-radius:8px;color:#f1f5f9;font-family:inherit;font-size:.9rem;outline:none;
    transition:border-color .2s,box-shadow .2s;-webkit-appearance:none;appearance:none}
input:focus,select:focus{border-color:#e8420a;box-shadow:0 0 0 3px rgba(232,66,10,.15)}
input.err,select.err{border-color:#ef4444 !important}
.hint{font-size:.75rem;color:#64748b;margin-top:5px;line-height:1.5}
.hint.err{color:#f87171}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:14px}
hr.div{border:none;border-top:1px solid #334155;margin:20px 0}
.section-label{font-size:.78rem;color:#64748b;margin-bottom:12px;display:flex;align-items:center;gap:6px}

.radio-cards{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:4px}
.rc{position:relative;cursor:pointer}
.rc input{position:absolute;opacity:0;width:0;height:0}
.rc-inner{border:2px solid #334155;border-radius:12px;padding:20px 16px;text-align:center;transition:.2s;background:#0f172a}
.rc input:checked + .rc-inner{border-color:#e8420a;background:rgba(232,66,10,.08)}
.rc:hover .rc-inner{border-color:#64748b}
.rc-icon{font-size:2rem;margin-bottom:10px}
.rc-title{font-weight:700;color:#f1f5f9;font-size:.95rem;margin-bottom:4px}
.rc-desc{font-size:.78rem;color:#64748b;line-height:1.4}

.check-row{display:flex;align-items:center;gap:10px;padding:14px;background:#0f172a;border-radius:8px;border:1.5px solid #334155;cursor:pointer;margin-bottom:18px}
.check-row input[type=checkbox]{width:18px;height:18px;accent-color:#e8420a;cursor:pointer;flex-shrink:0}
.check-label{font-size:.88rem;color:#cbd5e1;font-weight:500}
.check-sub{font-size:.76rem;color:#64748b;margin-top:2px}

.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:12px 24px;border-radius:8px;font-family:inherit;font-weight:700;font-size:.92rem;cursor:pointer;border:none;transition:.2s;text-decoration:none}
.btn-primary{background:#e8420a;color:#fff}.btn-primary:hover{background:#c23408}
.btn-secondary{background:#1e3a5f;color:#93c5fd;border:1.5px solid #1e40af}.btn-secondary:hover{background:#1e40af}
.btn-outline{background:transparent;color:#94a3b8;border:1.5px solid #334155}.btn-outline:hover{border-color:#64748b;color:#f1f5f9}
.btn-success{background:#16a34a;color:#fff}.btn-success:hover{background:#15803d}
.btn-row{display:flex;justify-content:flex-end;gap:10px;margin-top:24px;flex-wrap:wrap}

.alert{padding:12px 16px;border-radius:8px;font-size:.85rem;margin-bottom:16px;display:flex;gap:10px;align-items:flex-start;line-height:1.5}
.alert-error{background:#450a0a;border-left:4px solid #ef4444;color:#fca5a5}
.alert-warn{background:#431407;border-left:4px solid #f97316;color:#fdba74}
.alert-success{background:#052e16;border-left:4px solid #22c55e;color:#86efac}
.alert-info{background:#0c1a2e;border-left:4px solid #3b82f6;color:#93c5fd}

.log-box{background:#0f172a;border-radius:8px;padding:16px;margin-top:12px;max-height:220px;overflow-y:auto}
.log-line{font-size:.78rem;font-family:monospace;padding:2px 0;display:flex;gap:8px}
.log-ok{color:#4ade80}.log-fail{color:#f87171}.log-warn{color:#fb923c}

.creds{background:#0f172a;border-radius:8px;padding:4px 16px;margin:16px 0}
.cred-row{display:flex;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid #1e293b;font-size:.88rem}
.cred-row:last-child{border:none}
.cred-key{color:#64748b}
.cred-val{color:#f1f5f9;font-weight:600;font-family:monospace;font-size:.82rem;text-align:right;max-width:60%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}

.delete-warn{background:#450a0a;border-radius:8px;padding:14px;font-size:.83rem;color:#fca5a5;margin-top:16px;line-height:1.6}
@media(max-width:520px){.form-row,.radio-cards{grid-template-columns:1fr}.btn-row{flex-direction:column-reverse}}
</style>
</head>
<body>
<div class="wrap">

    <div class="hd">
        <div class="logo">&#129747;</div>
        <h1>gozlemeci CMS</h1>
        <p class="subtitle">Kurulum Sihirbazı</p>
    </div>

    <!-- Progress Steps -->
    <div class="steps">
    <?php for ($i = 1; $i <= 5; $i++):
        $cls  = $i < $vs ? 'done'    : ($i === $vs ? 'active' : 'pending');
        $lcls = $i === $vs ? 'active' : '';
    ?>
        <div class="step-item">
            <div class="step-circle <?= $cls ?>"><?= $i < $vs ? '&#10003;' : $i ?></div>
            <div class="step-label <?= $lcls ?>"><?= $step_labels[$i-1] ?></div>
        </div>
        <?php if ($i < 5): ?><div class="step-line <?= $i < $vs ? 'done' : '' ?>"></div><?php endif ?>
    <?php endfor ?>
    </div>

    <!-- Genel hatalar -->
    <?php foreach ($errors as $e): if ($e === 'base_path') continue; ?>
    <div class="alert alert-error">&#9888; <?= $e ?></div>
    <?php endforeach ?>
    <?php foreach ($install_errors as $e): ?>
    <div class="alert alert-error">&#9888; <?= htmlspecialchars($e) ?></div>
    <?php endforeach ?>

    <?php /* &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;
       ADIM 1 — Site URL & Base Path
    &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552; */ ?>
    <?php if ($step === 1): ?>
    <div class="card">
        <div class="card-title">&#127760; Site Bilgileri</div>
        <div class="card-desc">Sitenizin URL'ini ve sunucudaki klasör konumunu girin.</div>
        <form method="POST">
        <input type="hidden" name="action" value="save_site">
        <div class="form-group">
            <label class="field-label">Site URL <span class="req">*</span></label>
            <input type="text" name="site_url"
                value="<?= htmlspecialchars($_POST['site_url'] ??
                    ((isset($_SERVER['HTTPS'])&&$_SERVER['HTTPS']==='on')?'https':'http').'://'.($_SERVER['HTTP_HOST']??'example.com')) ?>"
                placeholder="https://gozlemecihub.com">
            <div class="hint">Trailing slash olmadan. Örn: https://gozlemecihub.com</div>
        </div>
        <div class="form-group">
            <label class="field-label">Alt Klasör (Base Path)</label>
            <input type="text" name="base_path"
                value="<?= htmlspecialchars($_POST['base_path'] ?? '') ?>"
                placeholder="/cms  ya da boş bırakın"
                class="<?= in_array('base_path',$errors)?'err':'' ?>">
            <?php if (in_array('base_path',$errors) && $base_path_error): ?>
            <div class="hint err">&#9888; <?= $base_path_error ?></div>
            <?php else: ?>
            <div class="hint">Site kök dizinindeyse boş bırakın. Alt klasördeyse <code>/cms</code> gibi girin.</div>
            <?php endif ?>
        </div>
        <div class="btn-row">
            <button type="submit" class="btn btn-primary">Devam &#8594;</button>
        </div>
        </form>
    </div>

    <?php /* &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;
       ADIM 2 — DB Modu Seç
    &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552; */ ?>
    <?php elseif ($step === 2): ?>
    <?php if (empty($_SESSION['site_url'])): header('Location: ?step=1'); exit; endif ?>
    <div class="card">
        <div class="card-title">&#128452; Veritabanı Yöntemi</div>
        <div class="card-desc">CMS için veritabanını nasıl ayarlamak istediğinizi seçin.</div>
        <form method="POST">
        <input type="hidden" name="action" value="save_db_mode">
        <div class="radio-cards">
            <label class="rc">
                <input type="radio" name="db_mode" value="new" required>
                <div class="rc-inner">
                    <div class="rc-icon">&#10024;</div>
                    <div class="rc-title">Yeni Oluştur</div>
                    <div class="rc-desc">Sunucuda yeni bir veritabanı ve kullanıcı oluşturulur</div>
                </div>
            </label>
            <label class="rc">
                <input type="radio" name="db_mode" value="existing">
                <div class="rc-inner">
                    <div class="rc-icon">&#128279;</div>
                    <div class="rc-title">Varolan Bağla</div>
                    <div class="rc-desc">Önceden oluşturulmuş bir veritabanına bağlanılır</div>
                </div>
            </label>
        </div>
        <div class="btn-row">
            <a href="?step=1" class="btn btn-outline">&#8592; Geri</a>
            <button type="submit" class="btn btn-primary">Devam &#8594;</button>
        </div>
        </form>
    </div>

    <?php /* &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;
       ADIM 3 — DB Detayları (mod'a göre)
    &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552; */ ?>
    <?php elseif ($step === 3): ?>
    <?php if (empty($_SESSION['db_mode'])): header('Location: ?step=2'); exit; endif ?>
    <?php
        $mode    = $_SESSION['db_mode'];
        $db_list = $_SESSION['db_list'] ?? [];
        $conn    = $_SESSION['db_conn'] ?? [];
    ?>

    <?php if ($mode === 'new'): ?>
    <!-- &#9472;&#9472; 3a: Yeni DB &#9472;&#9472; -->
    <div class="card">
        <div class="card-title">&#10024; Yeni Veritabanı Oluştur</div>
        <div class="card-desc">
            Önce sunucuda <strong>CREATE DATABASE / CREATE USER</strong> yetkisine sahip bir kullanıcı bilgisi girin
            (genellikle <code>root</code>). Ardından oluşturulacak veritabanı ve CMS kullanıcısının bilgilerini belirleyin.
        </div>
        <form method="POST">
        <input type="hidden" name="action" value="create_db">

        <div class="form-group">
            <label class="field-label">DB Host <span class="req">*</span></label>
            <input type="text" name="db_host" value="<?= htmlspecialchars($_POST['db_host'] ?? 'localhost') ?>">
        </div>

        <hr class="div">
        <div class="section-label">&#128273; Yetkili sunucu kullanıcısı</div>
        <div class="form-row">
            <div class="form-group">
                <label class="field-label">Kullanıcı Adı <span class="req">*</span></label>
                <input type="text" name="root_user" value="<?= htmlspecialchars($_POST['root_user'] ?? 'root') ?>" placeholder="root">
            </div>
            <div class="form-group">
                <label class="field-label">Şifre</label>
                <input type="password" name="root_pass" placeholder="••••••••">
            </div>
        </div>

        <hr class="div">
        <div class="section-label">&#128452; Oluşturulacak veritabanı & kullanıcı</div>
        <div class="form-group">
            <label class="field-label">Veritabanı Adı <span class="req">*</span></label>
            <input type="text" name="db_name" value="<?= htmlspecialchars($_POST['db_name'] ?? '') ?>" placeholder="gozlemeci_cms">
            <div class="hint">Sadece harf, rakam ve alt çizgi kullanın.</div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="field-label">Kullanıcı Adı <span class="req">*</span></label>
                <input type="text" name="db_user" value="<?= htmlspecialchars($_POST['db_user'] ?? '') ?>" placeholder="gozlemeci_user">
            </div>
            <div class="form-group">
                <label class="field-label">Şifre <span class="req">*</span></label>
                <input type="password" name="db_pass" placeholder="••••••••">
            </div>
        </div>

        <div class="btn-row">
            <a href="?step=2" class="btn btn-outline">&#8592; Geri</a>
            <button type="submit" class="btn btn-primary">Oluştur & Devam &#8594;</button>
        </div>
        </form>
    </div>

    <?php else: ?>
    <!-- &#9472;&#9472; 3b: Varolan DB &#9472;&#9472; -->
    <div class="card">
        <div class="card-title">&#128279; Varolan Veritabanına Bağlan</div>
        <div class="card-desc">Bağlantı bilgilerini girin ve veritabanlarınızı listeleyin.</div>

        <form method="POST">
        <input type="hidden" name="action" value="fetch_dbs">
        <div class="form-group">
            <label class="field-label">DB Host <span class="req">*</span></label>
            <input type="text" name="db_host" value="<?= htmlspecialchars($conn['db_host'] ?? $_POST['db_host'] ?? 'localhost') ?>">
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="field-label">Kullanıcı Adı <span class="req">*</span></label>
                <input type="text" name="db_user" value="<?= htmlspecialchars($conn['db_user'] ?? $_POST['db_user'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label class="field-label">Şifre</label>
                <input type="password" name="db_pass">
            </div>
        </div>
        <div class="btn-row" style="margin-top:0">
            <a href="?step=2" class="btn btn-outline">&#8592; Geri</a>
            <button type="submit" class="btn btn-secondary">&#128269; Veritabanlarını Listele</button>
        </div>
        </form>
        <?php if ($fetch_error): ?>
        <div class="alert alert-error" style="margin-top:16px">&#9888; <?= $fetch_error ?></div>
        <?php endif ?>

        <?php if (!empty($conn)): ?>
        <hr class="div">
        <?php if ($db_list): ?>
        <?php if ($select_error): ?>
        <div class="alert alert-error">&#9888; <?= $select_error ?></div>
        <?php endif ?>
        <div class="alert alert-success">&#10003; <?= count($db_list) ?> veritabanı bulundu. Hangisini kullanacağınızı seçin.</div>
        <form method="POST">
        <input type="hidden" name="action" value="select_db">
        <div class="form-group">
            <label class="field-label">Veritabanı <span class="req">*</span></label>
            <select name="db_name">
                <option value="">— Seçin —</option>
                <?php foreach ($db_list as $db): ?>
                <option value="<?= htmlspecialchars($db) ?>"><?= htmlspecialchars($db) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="btn-row">
            <button type="submit" class="btn btn-primary">Bu Veritabanını Kullan &#8594;</button>
        </div>
        </form>
        <?php else: ?>
        <div class="alert alert-warn">&#9888; Erişilebilir veritabanı bulunamadı. Kullanıcının yetkileri yetersiz olabilir.</div>
        <?php endif ?>
        <?php endif ?>
    </div>
    <?php endif ?>

    <?php /* &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;
       ADIM 4 — Admin Hesabı
    &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552; */ ?>
    <?php elseif ($step === 4): ?>
    <?php if (empty($_SESSION['install'])): header('Location: ?step=1'); exit; endif ?>
    <div class="alert alert-success">
        &#10003; <?= ($_SESSION['install']['db_created']??false) ? 'Veritabanı oluşturuldu ve bağlantı sağlandı.' : 'Veritabanına bağlantı başarılı.' ?>
    </div>
    <div class="card">
        <div class="card-title">&#128100; Admin Hesabı</div>
        <div class="card-desc">Admin paneline giriş için kullanacağınız bilgileri belirleyin.</div>
        <form method="POST">
        <input type="hidden" name="action" value="save_admin">
        <div class="form-group">
            <label class="field-label">Admin Kullanıcı Adı <span class="req">*</span></label>
            <input type="text" name="admin_user" value="<?= htmlspecialchars($_POST['admin_user'] ?? 'admin') ?>" required>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="field-label">Şifre <span class="req">*</span></label>
                <input type="password" name="admin_pass" placeholder="En az 8 karakter" required>
            </div>
            <div class="form-group">
                <label class="field-label">Şifre (Tekrar) <span class="req">*</span></label>
                <input type="password" name="admin_pass2" placeholder="••••••••" required>
            </div>
        </div>
        <label class="check-row" for="demo_data">
            <input type="checkbox" id="demo_data" name="demo_data" checked>
            <div>
                <div class="check-label">&#9749; Demo içeriği yükle</div>
                <div class="check-sub">Kategoriler, örnek yazılar ve site ayarları yüklenir (gozlemeci_cms.sql)</div>
            </div>
        </label>
        <div class="btn-row">
            <a href="?step=2" class="btn btn-outline">&#8592; Geri</a>
            <button type="submit" class="btn btn-primary">Devam &#8594; Özet</button>
        </div>
        </form>
    </div>

    <?php /* &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;
       ADIM 5 — Özet & Kurulumu Başlat
    &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552; */ ?>
    <?php elseif ($step === 5): ?>
    <?php if (empty($_SESSION['install'])): header('Location: ?step=1'); exit; endif ?>
    <?php $cfg = $_SESSION['install'] ?>
    <div class="card">
        <div class="card-title">&#128203; Kurulum Özeti</div>
        <div class="card-desc">Bilgiler doğruysa <strong>Kurulumu Başlat</strong>'a tıklayın.</div>
        <div class="creds">
            <div class="cred-row"><span class="cred-key">Site URL</span><span class="cred-val"><?= h($cfg['site_url']) ?></span></div>
            <div class="cred-row"><span class="cred-key">Base Path</span><span class="cred-val"><?= h($cfg['base_path'] ?: '(kök dizin)') ?></span></div>
            <div class="cred-row"><span class="cred-key">DB Host</span><span class="cred-val"><?= h($cfg['db_host']) ?></span></div>
            <div class="cred-row"><span class="cred-key">Veritabanı</span><span class="cred-val"><?= h($cfg['db_name']) ?></span></div>
            <div class="cred-row"><span class="cred-key">DB Kullanıcı</span><span class="cred-val"><?= h($cfg['db_user']) ?></span></div>
            <div class="cred-row"><span class="cred-key">Admin Kullanıcı</span><span class="cred-val"><?= h($cfg['admin_user']) ?></span></div>
            <div class="cred-row"><span class="cred-key">Demo İçerik</span><span class="cred-val"><?= ($cfg['demo_data']??false) ? '&#10003; Evet' : '&#10007; Hayır' ?></span></div>
        </div>
        <?php if ($install_log): ?>
        <div class="log-box">
            <?php foreach ($install_log as [$t,$m]): ?>
            <div class="log-line <?= $t==='ok'?'log-ok':($t==='warn'?'log-warn':'log-fail') ?>">
                <?= $t==='ok'?'&#10003;':($t==='warn'?'&#9888;':'&#10007;') ?> <?= htmlspecialchars($m) ?>
            </div>
            <?php endforeach ?>
        </div>
        <?php endif ?>
        <div class="alert alert-warn" style="margin-top:16px">
            &#9888; Bu işlem <code>config.php</code> dosyasını yazacak ve SQL tablolarını oluşturacaktır.
        </div>
        <form method="POST">
        <input type="hidden" name="action" value="run_install">
        <div class="btn-row">
            <a href="?step=4" class="btn btn-outline">&#8592; Geri</a>
            <button type="submit" class="btn btn-primary">&#128640; Kurulumu Başlat</button>
        </div>
        </form>
    </div>

    <?php /* &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;
       ADIM 6 — Tamamlandı
    &#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552;&#9552; */ ?>
    <?php elseif ($step === 6): ?>
    <div class="card" style="text-align:center">
        <div style="width:72px;height:72px;background:#052e16;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:2.2rem;margin:0 auto 20px">&#127881;</div>
        <div class="card-title" style="font-size:1.3rem">Kurulum Tamamlandı!</div>
        <div class="card-desc">gozlemeci CMS başarıyla kuruldu.</div>
        <?php if ($install_log): ?>
        <div class="log-box" style="text-align:left">
            <?php foreach ($install_log as [$t,$m]): ?>
            <div class="log-line <?= $t==='ok'?'log-ok':($t==='warn'?'log-warn':'log-fail') ?>">
                <?= $t==='ok'?'&#10003;':($t==='warn'?'&#9888;':'&#10007;') ?> <?= htmlspecialchars($m) ?>
            </div>
            <?php endforeach ?>
        </div>
        <?php endif ?>
        <div style="display:flex;gap:12px;justify-content:center;margin-top:24px;flex-wrap:wrap">
            <a href="admin/login.php" class="btn btn-success">&#128273; Admin Paneline Git</a>
            <a href="./" class="btn btn-outline">&#127760; Siteye Git</a>
        </div>
        <div class="delete-warn" style="text-align:left;margin-top:20px">
            &#128465; <strong>Güvenlik Uyarısı:</strong> Lütfen
            <code>install.php</code>, <code>install.lock</code> ve <code>gozlemeci_cms.sql</code>
            dosyalarını sunucudan <strong>hemen silin</strong>.
        </div>
    </div>
    <?php endif ?>

</div>
</body>
</html>
