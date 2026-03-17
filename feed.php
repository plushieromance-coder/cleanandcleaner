<?php
/**
 * feed.php — RSS 2.0 Feed — v2: post_categories destekli
 */
require_once __DIR__ . '/config.php';

$db    = db();
$posts = $db->query("
    SELECT p.title, p.slug, p.excerpt, p.content, p.featured_img,
           p.created_at, p.updated_at,
           GROUP_CONCAT(DISTINCT c.name ORDER BY c.sort_order SEPARATOR ', ') AS cat_names
    FROM posts p
    LEFT JOIN post_categories pc ON pc.post_id = p.id
    LEFT JOIN categories c ON c.id = pc.category_id
    WHERE p.status = 1
    GROUP BY p.id
    ORDER BY p.created_at DESC
    LIMIT 20
")->fetchAll();

header('Content-Type: application/rss+xml; charset=utf-8');
header('X-Robots-Tag: noindex');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<rss version="2.0"
     xmlns:content="http://purl.org/rss/1.0/modules/content/"
     xmlns:atom="http://www.w3.org/2005/Atom"
     xmlns:dc="http://purl.org/dc/elements/1.1/">
<channel>
    <title><?= h(getSiteSetting('site_name')) ?></title>
    <description><?= h(getSiteSetting('SITE_DESCRIPTION')) ?></description>
    <link><?= SITE_URL ?></link>
    <language>tr-TR</language>
    <lastBuildDate><?= date('r') ?></lastBuildDate>
    <atom:link href="<?= SITE_URL ?>/feed.xml" rel="self" type="application/rss+xml"/>
    <generator>PHP CMS</generator>

    <?php foreach ($posts as $post): ?>
    <?php
        $url     = SITE_URL . '/' . $post['slug'];
        $date    = date('r', strtotime($post['created_at']));
        $summary = h(excerpt($post['excerpt'] ?: $post['content'], 300));
        $cats    = $post['cat_names'] ? explode(', ', $post['cat_names']) : [];
    ?>
    <item>
        <title><?= h($post['title']) ?></title>
        <link><?= $url ?></link>
        <guid isPermaLink="true"><?= $url ?></guid>
        <pubDate><?= $date ?></pubDate>
        <description><?= $summary ?></description>
        <content:encoded><![CDATA[<?= $post['content'] ?>]]></content:encoded>
        <?php foreach ($cats as $cat): ?>
        <category><?= h($cat) ?></category>
        <?php endforeach ?>
        <?php if ($post['featured_img']): ?>
        <enclosure url="<?= SITE_URL ?>/uploads/<?= h($post['featured_img']) ?>"
                   type="image/jpeg" length="0"/>
        <?php endif ?>
    </item>
    <?php endforeach ?>

</channel>
</rss>
