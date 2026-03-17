<?php
// Oluşturulma: 2026-03-07 22:56:08
define('BASE_PATH', '');
define('SITE_URL',  'https://cleanandcleaner.net');
define('DB_HOST',    'localhost');
define('DB_NAME',    'cleanandcleaner_db');
define('DB_USER',    'cleanandcleaner_usr');
define('DB_PASS',    'Nm061979+');
define('DB_CHARSET', 'utf8mb4');
define('ADMIN_USER',      'admin');
define('ADMIN_PASS_HASH', '$2y$10$rMxBZ6YsmsphmsDKDTGDnOr9TWj3w/yHJ9efcn26fc2kOYi9AddTG');
define('POSTS_PER_PAGE', 10);
define('UPLOAD_DIR',     __DIR__ . '/uploads/');
define('CACHE_DIR',      __DIR__ . '/cache/');
define('CACHE_ENABLED',  false);
define('DEBUG',          false);
date_default_timezone_set('Europe/Istanbul');
if (DEBUG) { ini_set('display_errors', 1); error_reporting(E_ALL); }
else { ini_set('display_errors', 0); error_reporting(0); }

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset='.DB_CHARSET, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            error_log('DB error: '.$e->getMessage());
            die('Sunucu hatası.');
        }
    }
    return $pdo;
}
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function slug(string $t): string {
    $tr=['ş'=>'s','Ş'=>'S','ı'=>'i','İ'=>'I','ğ'=>'g','Ğ'=>'G','ü'=>'u','Ü'=>'U','ö'=>'o','Ö'=>'O','ç'=>'c','Ç'=>'C'];
    $t=strtr($t,$tr); $t=strtolower(trim($t));
    $t=preg_replace('/[^a-z0-9\s-]/','',$t); $t=preg_replace('/[\s-]+/','-',$t);
    return trim($t,'-');
}
function siteUrl(string $p=''): string { return BASE_PATH.'/'.ltrim($p,'/'); }
function redirect(string $p): void { header('Location:'.(str_starts_with($p,'http')?$p:siteUrl($p))); exit; }
function url(string $p=''): string { return rtrim(SITE_URL,'/').'/'.ltrim($p,'/'); }
function asset(string $p): string { return siteUrl('assets/'.$p); }
function timeAgo(string $d): string {
    $diff=time()-strtotime($d);
    if($diff<60) return 'Az önce';
    if($diff<3600) return floor($diff/60).' dakika önce';
    if($diff<86400) return floor($diff/3600).' saat önce';
    if($diff<604800) return floor($diff/86400).' gün önce';
    return date('d.m.Y',strtotime($d));
}
function excerpt(string $t, int $l=160): string { $t=strip_tags($t); return mb_strlen($t)<=$l?$t:mb_substr($t,0,$l).'...'; }
function isAdmin(): bool { return isset($_SESSION['admin_logged_in'])&&$_SESSION['admin_logged_in']===true; }
function requireAdmin(): void { if(session_status()===PHP_SESSION_NONE)session_start(); if(!isAdmin())redirect('admin/login.php'); }
function safeUpload(array $f, string $dir): string|false {
    $a=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp'];
    $ext=strtolower(pathinfo($f['name'],PATHINFO_EXTENSION));
    if(!isset($a[$ext]))return false;
    $fi=finfo_open(FILEINFO_MIME_TYPE); $m=finfo_file($fi,$f['tmp_name']); finfo_close($fi);
    if(!in_array($m,$a,true))return false;
    $n=bin2hex(random_bytes(8)).'.'.$ext;
    if(!move_uploaded_file($f['tmp_name'],rtrim($dir,'/').'/'.$n))return false;
    return $n;
}
function csrfToken(): string {
    if(session_status()===PHP_SESSION_NONE)session_start();
    if(empty($_SESSION['csrf_token']))$_SESSION['csrf_token']=bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}
function csrfCheck(): void {
    if(session_status()===PHP_SESSION_NONE)session_start();
    $t=$_POST['csrf_token']??$_SERVER['HTTP_X_CSRF_TOKEN']??'';
    if(!hash_equals($_SESSION['csrf_token']??'',$t)){http_response_code(403);die('CSRF hatası.');}
}
function getSiteSetting(string $k, string $d=''): string {
    static $s=null;
    if($s===null){try{$s=db()->query("SELECT `key`,`value` FROM settings")->fetchAll(PDO::FETCH_KEY_PAIR)?:[];}catch(PDOException $e){$s=[];}}
    return $s[$k]??$d;
}
define('THEME_DIR',__DIR__.'/themes/');
function getCurrentTheme(): string { return getSiteSetting('current_theme')?:'default'; }
function themePath(string $f): string {
    $t=preg_replace('/[^a-z0-9_-]/i','',getCurrentTheme());
    $p=THEME_DIR.$t.'/'.$f;
    return file_exists($p)?$p:THEME_DIR.'default/'.$f;
}