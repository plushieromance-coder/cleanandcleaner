<?php
/**
 * debug_grid.php — Grid sorununu tespit etmek için geçici debug sayfası
 * Kullanım: Bu dosyayı sitenin root'una at, tarayıcıda aç.
 * İşin bittikten sonra SİL.
 */
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';

$colsDesktop = getSiteSetting('layout_cols_desktop');
$colsMobile  = getSiteSetting('layout_cols_mobile');
$layout      = _getLayoutSettings(db());
$showSidebar = ($layout['layout_sidebar'] ?? '1') === '1';

$gridDesktop = $showSidebar ? max(1, (int)($colsDesktop ?: 3) - 1) : (int)($colsDesktop ?: 3);
$gridClass   = 'grid grid--dyn grid--d' . $gridDesktop . ' grid--m' . ($colsMobile ?: 1);

// CSS dosyasında grid--dyn tanımı var mı kontrol et
$cssPath     = __DIR__ . '/templates/assets/css/main.css'; // ← yolu kontrol et
$cssExists   = file_exists($cssPath);
$cssHasDyn   = $cssExists && strpos(file_get_contents($cssPath), 'grid--dyn') !== false;
$cssSnippet  = '';
if ($cssExists) {
    preg_match_all('/\.grid--dyn[^}]+\}/', file_get_contents($cssPath), $m);
    $cssSnippet = implode("\n", $m[0] ?? []);
}
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title>Grid Debug</title>
<style>
body { font-family: monospace; padding: 30px; background: #0f172a; color: #e2e8f0; }
h2 { color: #f97316; border-bottom: 1px solid #334155; padding-bottom: 8px; }
.ok  { color: #4ade80; } .err { color: #f87171; } .warn { color: #fbbf24; }
table { border-collapse: collapse; width: 100%; margin-bottom: 30px; }
td, th { border: 1px solid #334155; padding: 8px 14px; text-align: left; }
th { background: #1e293b; color: #94a3b8; }
pre { background: #1e293b; padding: 16px; border-radius: 6px; overflow-x:auto; font-size:.85rem; }
.box { background:#1e293b; border-radius:8px; padding:16px; margin-bottom:20px; }

/* Test grid'i */
.test-grid-d3 { display:grid; grid-template-columns:repeat(3,1fr); gap:12px; }
.test-grid-d2 { display:grid; grid-template-columns:repeat(2,1fr); gap:12px; }
.test-card { background:#f97316; border-radius:6px; padding:20px; text-align:center; font-weight:bold; color:#fff; }
</style>
</head>
<body>

<h2>🔍 Grid Debug Sayfası</h2>

<!-- 1. DB Değerleri -->
<h2>1. Veritabanı Değerleri</h2>
<table>
<tr><th>Key</th><th>DB'den Gelen Değer</th><th>Durum</th></tr>
<tr>
    <td>layout_cols_desktop</td>
    <td><?= var_export($colsDesktop, true) ?></td>
    <td><?= $colsDesktop ? '<span class="ok">✓ Var</span>' : '<span class="err">✗ NULL / Boş — DB\'de kayıtlı değil</span>' ?></td>
</tr>
<tr>
    <td>layout_cols_mobile</td>
    <td><?= var_export($colsMobile, true) ?></td>
    <td><?= $colsMobile ? '<span class="ok">✓ Var</span>' : '<span class="err">✗ NULL / Boş — DB\'de kayıtlı değil</span>' ?></td>
</tr>
<tr>
    <td>layout_sidebar</td>
    <td><?= var_export($layout['layout_sidebar'] ?? null, true) ?></td>
    <td><?= isset($layout['layout_sidebar']) ? '<span class="ok">✓ Var</span>' : '<span class="warn">⚠ layout\'ta yok</span>' ?></td>
</tr>
</table>

<!-- 2. Hesaplanan Değerler -->
<h2>2. PHP'de Hesaplanan Değerler</h2>
<table>
<tr><th>Değişken</th><th>Değer</th></tr>
<tr><td>$showSidebar</td><td><?= $showSidebar ? '<span class="ok">true</span>' : '<span class="warn">false</span>' ?></td></tr>
<tr><td>$gridDesktop (sidebar etkisi sonrası)</td><td><strong><?= $gridDesktop ?></strong></td></tr>
<tr><td>$gridClass (HTML\'e yazılan class)</td><td><code><?= $gridClass ?></code></td></tr>
</table>

<!-- 3. CSS Durumu -->
<h2>3. CSS Dosyası Durumu</h2>
<div class="box">
    <p>CSS yolu: <code><?= $cssPath ?></code></p>
    <p>Dosya var mı: <?= $cssExists ? '<span class="ok">✓ Evet</span>' : '<span class="err">✗ HAYIR — yol yanlış olabilir</span>' ?></p>
    <p>grid--dyn tanımı var mı: <?= $cssHasDyn ? '<span class="ok">✓ Evet</span>' : '<span class="err">✗ HAYIR — CSS\'e eklenmemiş veya yanlış dosya</span>' ?></p>
    <?php if ($cssSnippet): ?>
    <pre><?= htmlspecialchars($cssSnippet) ?></pre>
    <?php elseif ($cssExists): ?>
    <p class="err">CSS dosyasında hiç grid--dyn kuralı bulunamadı!</p>
    <?php endif ?>
</div>

<!-- 4. Canlı Grid Testi (hardcoded) -->
<h2>4. Canlı Görsel Test (CSS'ten bağımsız, inline style)</h2>
<p class="warn">Bu kutular inline style ile 3 kolonlu olmalı. Eğer 3 kolon görüyorsan sorun CSS'te, tek kolon görüyorsan tarayıcıda başka bir şey override ediyor.</p>
<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:30px">
    <div class="test-card">1</div>
    <div class="test-card">2</div>
    <div class="test-card">3</div>
    <div class="test-card">4</div>
    <div class="test-card">5</div>
    <div class="test-card">6</div>
</div>

<!-- 5. Asıl Class ile Test -->
<h2>5. "<?= $gridClass ?>" Class ile Test</h2>
<p class="warn">Sitenin main.css'i yüklü değil burada — sadece class adının doğru üretildiğini görürsün.</p>
<div class="<?= $gridClass ?>">
    <div class="test-card">A</div>
    <div class="test-card">B</div>
    <div class="test-card">C</div>
    <div class="test-card">D</div>
</div>

<!-- 6. _getLayoutSettings dönüşü -->
<h2>6. _getLayoutSettings() Tam Çıktısı</h2>
<pre><?= htmlspecialchars(print_r($layout, true)) ?></pre>

<!-- 7. CSS yolu bulmak için -->
<h2>7. CSS Dosya Yolu Bulucu</h2>
<?php
$candidates = [
    __DIR__ . '/templates/assets/css/main.css',
    __DIR__ . '/assets/css/main.css',
    __DIR__ . '/public/css/main.css',
    __DIR__ . '/css/main.css',
    __DIR__ . '/static/css/main.css',
    __DIR__ . '/templates/css/main.css',
];
?>
<table>
<tr><th>Aday Yol</th><th>Durum</th></tr>
<?php foreach ($candidates as $c): ?>
<tr>
    <td><code><?= $c ?></code></td>
    <td><?= file_exists($c) ? '<span class="ok">✓ BULUNDU</span>' : '<span class="err">✗ yok</span>' ?></td>
</tr>
<?php endforeach ?>
</table>

</body>
</html>
