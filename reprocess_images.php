<?php
/**
 * reprocess_images.php — Web üzerinden çalışan görsel yeniden işleyici
 *
 * GÜVENLİK: Dosyayı sunucuya yükleyin, çalıştırın, sonra SİLİN.
 * URL: site.com/reprocess_images.php?token=BURAYA_TOKEN_YAZIN
 */
define('ACCESS_TOKEN', 'kf92mxq7');   // ← BUNU DEĞİŞTİRİN

if (($_GET['token'] ?? '') !== ACCESS_TOKEN) {
    http_response_code(403);
    die('<h2>403 Yetkisiz Erişim</h2><p>?token= parametresi eksik veya yanlış.</p>');
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/image_helpers.php';

@set_time_limit(0);
@ini_set('max_execution_time', 0);

$chunkSize   = (int)($_GET['chunk']  ?? 10);
$chunkOffset = (int)($_GET['offset'] ?? 0);

$engineDir = rtrim(UPLOAD_DIR, '/\\') . '/images/engine_images/';
$dbRelBase = 'uploads/images/engine_images/';

$allFiles = [];
if (is_dir($engineDir)) {
    $found    = glob($engineDir . 'engine_*.{jpg,jpeg,png,webp}', GLOB_BRACE) ?: [];
    $allFiles = array_values(array_filter($found, function($f) {
        return !preg_match('/-(large|medium|thumb)\.\w+$/', $f);
    }));
}

$total      = count($allFiles);
$chunk      = array_slice($allFiles, $chunkOffset, $chunkSize);
$isDone     = ($chunkOffset + $chunkSize) >= $total;
$nextOffset = $chunkOffset + $chunkSize;

$results = [];
foreach ($chunk as $absPath) {
    $filename  = basename($absPath);
    $relPath   = $dbRelBase . $filename;
    $r         = reprocessImageSizes($relPath);
    $results[] = ['file' => $filename, 'generated' => $r['generated'],
                  'skipped' => $r['skipped'], 'errors' => $r['errors']];
}

$gdOk   = extension_loaded('gd') && function_exists('imagecreatefromstring');
$webpOk = $gdOk && function_exists('imagewebp');

$processedSoFar = min($chunkOffset + $chunkSize, $total);
$pct     = $total > 0 ? round($processedSoFar / $total * 100) : 100;
$genSum  = array_sum(array_column($results, 'generated'));
$skipSum = array_sum(array_column($results, 'skipped'));
$errSum  = array_sum(array_map(fn($r) => count($r['errors']), $results));
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Görsel Yeniden İşleyici</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:system-ui,sans-serif;background:#0f172a;color:#e2e8f0;padding:24px}
h1{font-size:1.4rem;color:#f8fafc;margin-bottom:20px}
.card{background:#1e293b;border-radius:10px;padding:20px;margin-bottom:16px}
.badge{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.78rem;font-weight:700}
.ok{background:#166534;color:#bbf7d0}.warn{background:#854d0e;color:#fef08a}.err{background:#7f1d1d;color:#fca5a5}
.progress-wrap{background:#334155;border-radius:999px;height:12px;margin:12px 0;overflow:hidden}
.progress-bar{background:#22c55e;height:100%;border-radius:999px;transition:width .3s}
.log{font-size:.82rem;line-height:1.8;max-height:320px;overflow-y:auto}
.log-row{display:flex;gap:10px;padding:4px 0;border-bottom:1px solid #1e293b;align-items:center}
.log-row .fname{flex:1;color:#94a3b8;word-break:break-all}
.btn{display:inline-block;padding:12px 28px;background:#2563eb;color:#fff;border-radius:8px;
     text-decoration:none;font-weight:700;font-size:.95rem;margin-top:16px}
.btn:hover{opacity:.9}.btn-green{background:#16a34a}.btn-red{background:#dc2626}
.stat{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:16px}
.stat-box{background:#0f172a;border-radius:8px;padding:14px;text-align:center}
.stat-box strong{display:block;font-size:1.6rem;color:#38bdf8}
.stat-box span{font-size:.78rem;color:#64748b}
code{background:#0f172a;padding:2px 8px;border-radius:4px;font-size:.85rem}
</style>
</head>
<body>
<h1>🖼 Görsel Yeniden İşleyici</h1>

<div class="card">
  <strong>Sistem Kontrolü</strong><br><br>
  GD: <span class="badge <?= $gdOk?'ok':'err' ?>"><?= $gdOk?'✓ Mevcut':'✗ Eksik' ?></span> &nbsp;
  WebP: <span class="badge <?= $webpOk?'ok':'err' ?>"><?= $webpOk?'✓ Aktif':'✗ Yok' ?></span> &nbsp;
  Dizin: <span class="badge <?= is_dir($engineDir)?'ok':'err' ?>"><?= is_dir($engineDir)?'✓ Bulundu':'✗ Yok' ?></span>
</div>

<div class="card">
  <strong>İlerleme: <?= $processedSoFar ?> / <?= $total ?> görsel (% <?= $pct ?>)</strong>
  <div class="progress-wrap"><div class="progress-bar" style="width:<?= $pct ?>%"></div></div>
  <div class="stat">
    <div class="stat-box"><strong><?= $genSum ?></strong><span>Üretilen</span></div>
    <div class="stat-box"><strong><?= $skipSum ?></strong><span>Atlanan</span></div>
    <div class="stat-box"><strong style="<?= $errSum?'color:#f87171':'' ?>"><?= $errSum ?></strong><span>Hata</span></div>
  </div>
</div>

<?php if ($results): ?>
<div class="card">
  <strong>Bu Turda İşlenenler (<?= count($results) ?> görsel)</strong><br><br>
  <div class="log">
    <?php foreach ($results as $r): ?>
    <div class="log-row">
      <span class="fname"><?= htmlspecialchars($r['file']) ?></span>
      <span class="badge ok">+<?= $r['generated'] ?></span>
      <span class="badge warn">↷<?= $r['skipped'] ?></span>
      <?php if ($r['errors']): ?>
      <span class="badge err" title="<?= htmlspecialchars(implode(', ',$r['errors'])) ?>">✗<?= count($r['errors']) ?></span>
      <?php endif ?>
    </div>
    <?php endforeach ?>
  </div>
</div>
<?php endif ?>

<?php if ($isDone || $total === 0): ?>
<div class="card" style="border:2px solid #22c55e">
  <strong style="color:#4ade80;font-size:1.1rem">✓ Tüm görseller işlendi!</strong>
  <p style="margin-top:8px;color:#94a3b8;font-size:.9rem">
    Bu dosyayı sunucudan silin: <code>reprocess_images.php</code>
  </p>
</div>
<?php else: ?>
<div class="card">
  <strong>Sıradaki grup: <?= $nextOffset ?> – <?= min($nextOffset+$chunkSize,$total) ?> / <?= $total ?></strong>
  <p style="color:#fbbf24;font-size:.85rem;margin-top:8px" id="autoMsg">
    ⏳ 2 saniye sonra otomatik devam ediyor...
  </p>
  <br>
  <a class="btn btn-green"
     href="?token=<?= htmlspecialchars(ACCESS_TOKEN) ?>&offset=<?= $nextOffset ?>&chunk=<?= $chunkSize ?>">
    ▶ Şimdi Devam Et
  </a>
  &nbsp;
  <a class="btn btn-red"
     href="?token=<?= htmlspecialchars(ACCESS_TOKEN) ?>&offset=<?= $nextOffset ?>&chunk=<?= $chunkSize ?>&pause=1">
    ⏸ Durdur
  </a>
</div>
<?php if (!isset($_GET['pause'])): ?>
<script>
setTimeout(function(){
  window.location.href='?token=<?= ACCESS_TOKEN ?>&offset=<?= $nextOffset ?>&chunk=<?= $chunkSize ?>';
},2000);
</script>
<?php endif ?>
<?php endif ?>
<p style="margin-top:24px;color:#475569;font-size:.75rem">İşlem bitince bu dosyayı sunucudan silin.</p>
</body>
</html>
