<?php
// index.php — v3: homepage-settings destekli, tüm bölümler DB'den yönetilir
// ─────────────────────────────────────────────────────────────────────────────
// PERFORMANS NOTU (header.php içinde uygulanmalı):
// Google Fonts'u render-blocking olmaktan çıkarmak için header.php'deki
// <link rel="stylesheet" href="fonts.googleapis.com/..."> satırını şununla değiştirin:
//
//   <link rel="preconnect" href="https://fonts.googleapis.com">
//   <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
//   <link rel="preload" as="style" onload="this.onload=null;this.rel='stylesheet'"
//         href="https://fonts.googleapis.com/css2?family=FONTADI&display=swap">
//   <noscript>
//     <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=FONTADI&display=swap">
//   </noscript>
//
// Sadece kullanılan font ağırlıklarını yükleyin (örn: wght@400;700).
// 300 ve 500 gerekli değilse kaldırın — her ağırlık ek HTTP isteği demek.
// ─────────────────────────────────────────────────────────────────────────────
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Kurulum tamamlanmamışsa install.php'ye yönlendir
if (!file_exists(__DIR__ . '/install.lock')) {
    header('Location: install.php');
    exit;
}

require_once __DIR__ . '/config.php';
session_start();

$pageTitle    ??= getSiteSetting('site_name') . ' | ' . getSiteSetting('SITE_TAGLINE');
$metaDesc     ??= getSiteSetting('SITE_DESCRIPTION');
$canonicalUrl ??= SITE_URL . '/';
$ogType       ??= 'website';
$ogImage      ??= null;
$noIndex      ??= false;
$metaKeywords ??= getSiteSetting('SITE_KEYWORDS');
$faqItems     ??= [];
$breadcrumbSchema ??= null;
$schema           ??= null;
$articleDate      ??= null;
$articleMod       ??= null;
$articleWordCount ??= null;
$currentPath      ??= '/';

$db = db();

// ── Ana sayfa bölüm ayarlarını çek (tek sorguda hep birden) ─
$hpRaw = $db->query("SELECT `key`,`value` FROM settings WHERE `key` LIKE 'hp_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
function hp(string $key, string $default = ''): string {
    global $hpRaw;
    return $hpRaw[$key] ?? $default;
}
function hpOn(string $key, string $default = '1'): bool {
    return hp($key, $default) === '1';
}

// ── Bölüm aktiflik kontrolleri ──────────────────────────────
$showHero     = hpOn('hp_hero_active');
$showCats     = hpOn('hp_cats_active');
$showFeatured = hpOn('hp_featured_active');
$showWhy      = hpOn('hp_why_active');
$showCta      = hpOn('hp_cta_active');
$showLatest   = hpOn('hp_latest_active');

// ── Veri sorguları (sadece aktif bölümler için) ─────────────
$featuredPosts = [];
if ($showFeatured) {
    $featuredLimit = (int)(hp('hp_featured_limit','6') ?: 6);
    $featuredPosts = $db->query("
        SELECT p.*,
               (SELECT c.name FROM categories c
                JOIN post_categories pc ON pc.category_id = c.id
                WHERE pc.post_id = p.id ORDER BY c.sort_order LIMIT 1) AS cat_name,
               (SELECT c.slug FROM categories c
                JOIN post_categories pc ON pc.category_id = c.id
                WHERE pc.post_id = p.id ORDER BY c.sort_order LIMIT 1) AS cat_slug
        FROM posts p
        WHERE p.status = 1 AND p.is_featured = 1
        ORDER BY p.created_at DESC
        LIMIT $featuredLimit
    ")->fetchAll();
}

$categories = [];
if ($showCats) {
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
        LIMIT 8
    ")->fetchAll();
}

$latestPosts = [];
if ($showLatest) {
    $latestLimit = (int)(hp('hp_latest_limit','3') ?: 3);
    $latestPosts = $db->query("
        SELECT p.*,
               (SELECT c.name FROM categories c
                JOIN post_categories pc ON pc.category_id = c.id
                WHERE pc.post_id = p.id ORDER BY c.sort_order LIMIT 1) AS cat_name,
               (SELECT c.slug FROM categories c
                JOIN post_categories pc ON pc.category_id = c.id
                WHERE pc.post_id = p.id ORDER BY c.sort_order LIMIT 1) AS cat_slug
        FROM posts p
        WHERE p.status = 1
        ORDER BY p.created_at DESC
        LIMIT $latestLimit
    ")->fetchAll();
}

$catPrefix = getSiteSetting('url_prefix_category', 'kategori');

include 'templates/header.php';
?>

<!-- ========== HERO ========== -->
<?php if ($showHero): ?>
<section class="hero">
    <div class="hero__accent"></div>
    <div class="container">
        <div class="hero__content">
            <?php if (hp('hp_hero_badge')): ?>
            <div class="hero__badge">
                <i class="fas fa-shield-alt"></i>
                <?= h(hp('hp_hero_badge')) ?>
            </div>
            <?php endif ?>
            <h1 id="lcp-hero"><?= h(hp('hp_hero_title', getSiteSetting('site_name'))) ?><br>
                <span><?= h(getSiteSetting('SITE_TAGLINE')) ?></span>
            </h1>
            <p class="hero__subtitle"><?= h(hp('hp_hero_subtitle', getSiteSetting('SITE_DESCRIPTION'))) ?></p>
            <div class="hero__buttons">
                <?php if (hp('hp_hero_btn1_text')): ?>
                <a href="<?= BASE_PATH . h(hp('hp_hero_btn1_url','/iletisim')) ?>" class="btn btn--primary btn--lg">
                    <i class="fas fa-phone"></i> <?= h(hp('hp_hero_btn1_text','Hemen Ulaşın')) ?>
                </a>
                <?php endif ?>
                <?php if (hp('hp_hero_btn2_text')): ?>
                <a href="<?= BASE_PATH . h(hp('hp_hero_btn2_url','/kategoriler')) ?>" class="btn btn--outline btn--lg"
                   style="border-color:rgba(255,255,255,.3);color:#fff">
                    <i class="fas fa-th-large"></i> <?= h(hp('hp_hero_btn2_text','Hizmetlerimiz')) ?>
                </a>
                <?php endif ?>
            </div>
            <?php if (hpOn('hp_hero_stats_active')): ?>
            <div class="hero__stats">
                <?php
                $stats = [
                    ['val'=>hp('hp_hero_stat1_value','500'),'suf'=>hp('hp_hero_stat1_suffix','+'),'lbl'=>hp('hp_hero_stat1_label','Mutlu Müşteri')],
                    ['val'=>hp('hp_hero_stat2_value','10'), 'suf'=>hp('hp_hero_stat2_suffix',''), 'lbl'=>hp('hp_hero_stat2_label','Yıllık Deneyim')],
                    ['val'=>hp('hp_hero_stat3_value','100'),'suf'=>hp('hp_hero_stat3_suffix','%'),'lbl'=>hp('hp_hero_stat3_label','Müşteri Memnuniyeti')],
                ];
                foreach ($stats as $s): ?>
                <div>
                    <span class="hero__stat-value"
                          data-count="<?= h($s['val']) ?>"
                          data-suffix="<?= h($s['suf']) ?>">
                        0<?= h($s['suf']) ?>
                    </span>
                    <span class="hero__stat-label"><?= h($s['lbl']) ?></span>
                </div>
                <?php endforeach ?>
            </div>
            <?php endif ?>
        </div>
    </div>
</section>
<?php endif ?>

<!-- ========== KATEGORİLER ========== -->
<?php if ($showCats && $categories): ?>
<section class="section section--gray">
    <div class="container">
        <div class="section__header">
            <span class="section__label"><?= h(hp('hp_cats_label','Ne Arıyorsunuz?')) ?></span>
            <h2 class="section__title"><?= h(hp('hp_cats_title','Hizmet & Ürün Kategorileri')) ?></h2>
            <?php if (hp('hp_cats_subtitle')): ?>
            <p class="section__subtitle"><?= h(hp('hp_cats_subtitle')) ?></p>
            <?php endif ?>
        </div>
        <div class="grid grid--4">
            <?php foreach ($categories as $cat): ?>
            <a href="<?= BASE_PATH ?>/<?= h($catPrefix) ?>/<?= h($cat['slug']) ?>" class="cat-card">
                <div class="cat-card__icon">
                    <i class="fas <?= h($cat['icon'] ?: 'fa-folder') ?>"></i>
                </div>
                <div class="cat-card__name"><?= h($cat['name']) ?></div>
                <div class="cat-card__count">
                    <?php
                    $directCount  = (int)($cat['direct_count'] ?? 0);
                    $totalCount   = (int)($cat['total_count']  ?? $directCount);
                    $childCount   = (int)($cat['child_count']  ?? 0);
                    $contentLabel = h(__lang('content_unit', 'içerik'));
                    $subLabel     = h(__lang('subcategory_unit', 'alt kategori'));

                    if ($directCount > 0) {
                        echo $directCount . ' ' . $contentLabel;
                        if ($childCount > 0) {
                            echo ' <span style="opacity:.7;margin-left:4px">· ' . $childCount . ' ' . $subLabel . '</span>';
                        }
                    } elseif ($totalCount > 0 && $childCount > 0) {
                        $inSubLabel = h(__lang('in_subcategories', 'alt kategorilerde'));
                        echo $totalCount . ' ' . $contentLabel . ' <span style="opacity:.7;margin-left:2px">(' . $inSubLabel . ')</span>';
                    } elseif ($childCount > 0) {
                        echo $childCount . ' ' . $subLabel;
                    } else {
                        echo '0 ' . $contentLabel;
                    }
                    ?>
                </div>
            </a>
            <?php endforeach ?>
        </div>
    </div>
</section>
<?php endif ?>

<!-- ========== NEDEN BİZ ========== -->
<?php if ($showWhy): ?>
<?php
$showWhyLeft  = hpOn('hp_why_left_active',  '1');
$showWhyRight = hpOn('hp_why_right_active', '1');
$whyColClass  = ($showWhyLeft && $showWhyRight) ? 'why-grid' : '';
?>
<section class="section">
    <div class="container">
        <?php if ($showWhyLeft || $showWhyRight): ?>
        <div class="<?= $whyColClass ?>">

            <?php if ($showWhyLeft): ?>
            <div>
                <span class="section__label"><?= h(hp('hp_why_label','Neden Biz?')) ?></span>
                <h2 class="section__title" style="text-align:left;margin-bottom:30px">
                    <?= h(hp('hp_why_title','Farkımızı Hissedeceksiniz')) ?>
                </h2>
                <div style="display:flex;flex-direction:column;gap:8px">
                    <?php
                    $features = [
                        ['n'=>1,'def_t'=>'Kalite Garantisi','def_d'=>'Tüm ürün ve hizmetlerimizde kalite standartlarımızdan ödün vermiyoruz.','def_i'=>'fa-medal'],
                        ['n'=>2,'def_t'=>'Hızlı Teslimat', 'def_d'=>'Siparişleriniz en kısa sürede hazırlanır ve güvenle teslim edilir.',  'def_i'=>'fa-clock'],
                        ['n'=>3,'def_t'=>'7/24 Destek',    'def_d'=>'Her türlü sorunuzda deneyimli ekibimiz yanınızda.',                   'def_i'=>'fa-headset'],
                        ['n'=>4,'def_t'=>'Uygun Fiyat',    'def_d'=>'Piyasanın en rekabetçi fiyatlarıyla en iyi hizmeti alırsınız.',       'def_i'=>'fa-tags'],
                    ];
                    foreach ($features as $f): ?>
                    <div class="feature">
                        <div class="feature__icon">
                            <i class="fas <?= h(hp('hp_why_f'.$f['n'].'_icon', $f['def_i'])) ?>"></i>
                        </div>
                        <div>
                            <div class="feature__title"><?= h(hp('hp_why_f'.$f['n'].'_title', $f['def_t'])) ?></div>
                            <div class="feature__desc"><?= h(hp('hp_why_f'.$f['n'].'_desc',  $f['def_d'])) ?></div>
                        </div>
                    </div>
                    <?php endforeach ?>
                </div>
            </div>
            <?php endif ?>

            <?php if ($showWhyRight): ?>
            <div class="why-card">
                <?php if (hp('hp_why_card_icon','fa-building')): ?>
                <i class="fas <?= h(hp('hp_why_card_icon','fa-building')) ?>"
                   style="font-size:6rem;color:var(--clr-primary);opacity:.2;display:block;margin-bottom:20px"></i>
                <?php endif ?>
                <h3 style="font-family:var(--ff-display);font-size:1.8rem;letter-spacing:1px;margin-bottom:10px">
                    <?= h(hp('hp_why_card_title', getSiteSetting('SITE_NAME'))) ?>
                </h3>
                <p style="color:var(--clr-gray);font-size:.9rem;margin-bottom:24px">
                    <?= h(hp('hp_why_card_desc', getSiteSetting('SITE_DESCRIPTION'))) ?>
                </p>
                <div style="display:flex;justify-content:center;gap:16px;flex-wrap:wrap">
                    <?php if (hp('hp_why_card_btn1_text','Hakkımızda')): ?>
                    <a href="<?= BASE_PATH . h(hp('hp_why_card_btn1_url','/hakkimizda')) ?>"
                       class="btn btn--primary">
                        <?= h(hp('hp_why_card_btn1_text','Hakkımızda')) ?>
                    </a>
                    <?php endif ?>
                    <?php $phone = getSiteSetting('site_phone'); if ($phone && hp('hp_why_card_btn2_text','Ara')): ?>
                    <a href="tel:<?= preg_replace('/\D/', '', $phone) ?>" class="btn btn--outline">
                        <i class="fas fa-phone"></i> <?= h(hp('hp_why_card_btn2_text','Ara')) ?>
                    </a>
                    <?php endif ?>
                </div>
            </div>
            <?php endif ?>

        </div>
        <?php endif ?>
    </div>
</section>
<?php endif ?>

<!-- ========== ÖNE ÇIKAN YAZILAR ========== -->
<?php if ($showFeatured && $featuredPosts): ?>
<section class="section section--gray">
    <div class="container">
        <div class="section__header">
            <span class="section__label"><?= h(hp('hp_featured_label','Öne Çıkanlar')) ?></span>
            <h2 class="section__title"><?= h(hp('hp_featured_title','Hizmetlerimiz & Ürünlerimiz')) ?></h2>
        </div>
        <div class="grid grid--3">
            <?php foreach ($featuredPosts as $i => $post): ?>
            <article class="card">
                <div class="card__img">
                    <?php if ($post['featured_img']): ?>
                        <?= imgTag($post['featured_img'], $post['title'], 'medium',
                            '', $i === 0 ? 'eager' : 'lazy', $i === 0 ? 'low' : 'auto') ?>
                    <?php else: ?>
                        <div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;background:var(--clr-light)">
                            <i class="fas fa-image" style="font-size:3rem;color:var(--clr-border)"></i>
                        </div>
                    <?php endif ?>
                </div>
                <div class="card__body">
                    <?php if ($post['cat_name']): ?>
                    <div class="card__cat"><?= h($post['cat_name']) ?></div>
                    <?php endif ?>
                    <h3 class="card__title">
                        <a href="<?= BASE_PATH ?>/<?= h($post['slug']) ?>"><?= h($post['title']) ?></a>
                    </h3>
                    <p class="card__excerpt"><?= h(excerpt($post['excerpt'] ?: $post['content'], 130)) ?></p>
                    <a href="<?= BASE_PATH ?>/<?= h($post['slug']) ?>" class="card__more">
                        <?= h(__lang('continue_reading','Devamını Oku')) ?> <i class="fas fa-arrow-right"></i>
                    </a>
                </div>
                <div class="card__footer">
                    <span><i class="fas fa-calendar-alt"></i> <?= date('d.m.Y', strtotime($post['created_at'])) ?></span>
                    <span><i class="fas fa-eye"></i> <?= $post['view_count'] ?> <?= h(__lang('views','görüntülenme')) ?></span>
                </div>
            </article>
            <?php endforeach ?>
        </div>
        <div class="text-center mt-3">
            <a href="<?= BASE_PATH ?>/kategoriler" class="btn btn--outline btn--lg">
                <?= h(__lang('nav_see_all_cats','Tüm Kategorileri Gör')) ?> <i class="fas fa-arrow-right"></i>
            </a>
        </div>
    </div>
</section>
<?php endif ?>

<!-- ========== CTA BANNER ========== -->
<?php if ($showCta): ?>
<section class="cta-banner">
    <div class="container">
        <h2><?= h(hp('hp_cta_title','Hemen Fiyat Teklifi Alın')) ?></h2>
        <p><?= h(hp('hp_cta_subtitle','Uzman ekibimiz size özel çözümler için hazır. Ücretsiz danışın.')) ?></p>
        <div style="display:flex;justify-content:center;gap:14px;flex-wrap:wrap">
            <?php if (hp('hp_cta_btn1_text')): ?>
            <a href="<?= BASE_PATH . h(hp('hp_cta_btn1_url','/iletisim')) ?>" class="btn btn--dark btn--lg">
                <i class="fas fa-paper-plane"></i> <?= h(hp('hp_cta_btn1_text','Mesaj Gönder')) ?>
            </a>
            <?php endif ?>
            <?php $phone = getSiteSetting('site_phone'); if ($phone): ?>
            <a href="tel:<?= preg_replace('/\D/', '', $phone) ?>" class="btn btn--lg" style="background:#fff;color:var(--clr-primary)">
                <i class="fas fa-phone"></i> <?= h(hp('hp_cta_btn2_text','Ara')) ?> <?= h(getSiteSetting('SITE_PHONE')) ?>
            </a>
            <?php endif ?>
        </div>
    </div>
</section>
<?php endif ?>

<!-- ========== SON YAZILAR ========== -->
<?php if ($showLatest && $latestPosts): ?>
<section class="section">
    <div class="container">
        <div class="section__header">
            <span class="section__label"><?= h(hp('hp_latest_label','Blog')) ?></span>
            <h2 class="section__title"><?= h(hp('hp_latest_title','Son Yazılar')) ?></h2>
        </div>
        <div class="grid grid--2">
            
            <?php foreach ($latestPosts as $post): ?>
            <article class="card">
                <div class="card__img">
                    <?php if ($post['featured_img']): ?>
                        <img 
src="<?= $post['featured_img'] ?>" 
alt="<?= htmlspecialchars($post['title']) ?>" 
loading="lazy"
width="600"
height="400">
                    <?php else: ?>
                        <div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;background:var(--clr-light)">
                            <i class="fas fa-file-alt" style="font-size:3rem;color:var(--clr-border)"></i>
                        </div>
                    <?php endif ?>
                </div>
                <div class="card__body">
                    <div class="card__cat"><?= h($post['cat_name'] ?? __lang('blog','Blog')) ?></div>
                    <h3 class="card__title">
                        <a href="<?= BASE_PATH ?>/<?= h($post['slug']) ?>"><?= h($post['title']) ?></a>
                    </h3>
                    <p class="card__excerpt"><?= h(excerpt($post['excerpt'] ?: $post['content'], 110)) ?></p>
                    <a href="<?= BASE_PATH ?>/<?= h($post['slug']) ?>" class="card__more">
                        <?= h(__lang('read_more','Oku')) ?> <i class="fas fa-arrow-right"></i>
                    </a>
                </div>
            </article>
            <?php endforeach ?>
        </div>
        <div class="text-center mt-3">
            <a href="<?= BASE_PATH ?>/<?= h(getSiteSetting('url_prefix_blog','blog')) ?>"
               class="btn btn--outline">
                <?= h(__lang('blog','Blog')) ?> <i class="fas fa-arrow-right"></i>
            </a>
        </div>
    </div>
</section>
<?php endif ?>

<?php include 'templates/footer.php'; ?>
