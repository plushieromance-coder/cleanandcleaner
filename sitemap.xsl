<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0"
  xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
  xmlns:sm="http://www.sitemaps.org/schemas/sitemap/0.9"
  xmlns:news="http://www.google.com/schemas/sitemap-news/0.9"
  xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"
  exclude-result-prefixes="sm news image">

  <xsl:output method="html" version="5.0" encoding="UTF-8" indent="yes"/>

  <!-- ══════════════════════════════════════════════
       ROOT TEMPLATE
  ══════════════════════════════════════════════ -->
  <xsl:template match="/">
    <html lang="tr">
      <head>
        <meta charset="UTF-8"/>
        <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
        <title>Site Haritası</title>
        <link rel="preconnect" href="https://fonts.googleapis.com"/>
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin="anonymous"/>
        <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600&amp;family=DM+Mono:wght@400;500&amp;display=swap" rel="stylesheet"/>
        <style>
          *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

          :root {
            --bg:       #f8f8f6;
            --surface:  #ffffff;
            --border:   #e8e6e1;
            --border2:  #f0ede8;
            --text:     #1a1a18;
            --muted:    #7a7870;
            --accent:   #2563eb;
            --accent-l: #eff4ff;
            --tag-bg:   #f1f0ec;
            --radius:   10px;
            --shadow:   0 1px 3px rgba(0,0,0,.06), 0 4px 16px rgba(0,0,0,.04);
          }

          body {
            font-family: 'DM Sans', sans-serif;
            background: var(--bg);
            color: var(--text);
            min-height: 100vh;
            padding: 0 0 64px;
            -webkit-font-smoothing: antialiased;
          }

          /* ── Header ── */
          .header {
            background: var(--surface);
            border-bottom: 1px solid var(--border);
            padding: 32px 48px;
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 24px;
            flex-wrap: wrap;
          }
          .header-left h1 {
            font-size: 22px;
            font-weight: 600;
            letter-spacing: -.3px;
            color: var(--text);
          }
          .header-left p {
            font-size: 13.5px;
            color: var(--muted);
            margin-top: 6px;
            font-weight: 400;
            line-height: 1.5;
          }
          .header-left p a {
            color: var(--accent);
            text-decoration: none;
            border-bottom: 1px solid transparent;
            transition: border-color .15s;
          }
          .header-left p a:hover { border-color: var(--accent); }
          .header-badge {
            background: var(--tag-bg);
            border: 1px solid var(--border);
            border-radius: 6px;
            padding: 8px 16px;
            font-size: 12px;
            color: var(--muted);
            font-family: 'DM Mono', monospace;
            white-space: nowrap;
            align-self: flex-start;
          }

          /* ── Wrapper ── */
          .wrap { max-width: 1040px; margin: 0 auto; padding: 40px 48px 0; }

          /* ── Stats bar ── */
          .stats {
            display: flex;
            gap: 12px;
            margin-bottom: 28px;
            flex-wrap: wrap;
          }
          .stat {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 14px 20px;
            min-width: 140px;
            flex: 1;
          }
          .stat-val {
            font-size: 26px;
            font-weight: 600;
            letter-spacing: -.5px;
            color: var(--text);
            font-variant-numeric: tabular-nums;
          }
          .stat-lbl {
            font-size: 12px;
            color: var(--muted);
            margin-top: 3px;
            font-weight: 500;
            text-transform: uppercase;
            letter-spacing: .5px;
          }

          /* ── Card ── */
          .card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            overflow: hidden;
            box-shadow: var(--shadow);
          }

          /* ── Table ── */
          table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13.5px;
          }
          thead tr {
            background: var(--bg);
            border-bottom: 1px solid var(--border);
          }
          thead th {
            padding: 12px 20px;
            text-align: left;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: .6px;
            color: var(--muted);
          }
          tbody tr {
            border-bottom: 1px solid var(--border2);
            transition: background .1s;
          }
          tbody tr:last-child { border-bottom: none; }
          tbody tr:hover { background: #fafaf8; }
          td {
            padding: 13px 20px;
            vertical-align: middle;
          }

          /* ── URL cell ── */
          .url-cell a {
            color: var(--accent);
            text-decoration: none;
            font-family: 'DM Mono', monospace;
            font-size: 12.5px;
            word-break: break-all;
            transition: opacity .15s;
          }
          .url-cell a:hover { opacity: .7; }

          /* ── Badges ── */
          .badge {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 20px;
            font-size: 11.5px;
            font-weight: 500;
            font-family: 'DM Mono', monospace;
          }
          .badge-blue  { background: var(--accent-l); color: var(--accent); }
          .badge-gray  { background: var(--tag-bg);   color: var(--muted); }
          .badge-green { background: #f0fdf4;          color: #16a34a; }
          .badge-amber { background: #fffbeb;          color: #b45309; }

          /* ── Date ── */
          .date-cell {
            color: var(--muted);
            font-size: 12.5px;
            font-family: 'DM Mono', monospace;
            white-space: nowrap;
          }

          /* ── Priority dot ── */
          .prio {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 12.5px;
            font-family: 'DM Mono', monospace;
            color: var(--muted);
          }
          .prio-dot {
            width: 8px; height: 8px;
            border-radius: 50%;
            flex-shrink: 0;
          }
          .prio-high   { background: #22c55e; }
          .prio-med    { background: #f59e0b; }
          .prio-low    { background: #94a3b8; }

          /* ── Section title ── */
          .section-title {
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: .7px;
            color: var(--muted);
            margin-bottom: 12px;
            padding-left: 2px;
          }

          /* ── Index grid ── */
          .index-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
            gap: 12px;
          }
          .index-item {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 20px;
            text-decoration: none;
            transition: border-color .15s, box-shadow .15s;
            display: block;
          }
          .index-item:hover {
            border-color: var(--accent);
            box-shadow: 0 0 0 3px rgba(37,99,235,.08);
          }
          .index-item-icon {
            font-size: 22px;
            margin-bottom: 10px;
            display: block;
          }
          .index-item-label {
            font-size: 14px;
            font-weight: 600;
            color: var(--text);
          }
          .index-item-url {
            font-size: 11px;
            color: var(--muted);
            font-family: 'DM Mono', monospace;
            margin-top: 4px;
            word-break: break-all;
          }
          .index-item-date {
            font-size: 11px;
            color: var(--muted);
            margin-top: 8px;
          }

          /* ── Empty state ── */
          .empty {
            text-align: center;
            padding: 64px 20px;
            color: var(--muted);
            font-size: 13.5px;
          }

          /* ── News card ── */
          .news-title {
            font-weight: 500;
            color: var(--text);
            font-size: 13.5px;
          }
          .news-meta {
            font-size: 11.5px;
            color: var(--muted);
            margin-top: 2px;
          }

          @media (max-width: 640px) {
            .header { padding: 24px 20px; }
            .wrap   { padding: 24px 20px 0; }
            thead th:nth-child(n+3),
            td:nth-child(n+3) { display: none; }
          }
        </style>
      </head>
      <body>

        <!-- Header -->
        <div class="header">
          <div class="header-left">
            <h1>Site Haritası</h1>
            <p>XML sitemap — <a href="https://www.sitemaps.org" target="_blank">sitemaps.org</a> standardına uygun.</p>
          </div>
          <div class="header-badge">sitemap.xml</div>
        </div>

        <div class="wrap">
          <!-- INDEX -->
          <xsl:if test="sm:sitemapindex">
            <xsl:apply-templates select="sm:sitemapindex"/>
          </xsl:if>

          <!-- URLSET -->
          <xsl:if test="sm:urlset">
            <xsl:apply-templates select="sm:urlset"/>
          </xsl:if>
        </div>

      </body>
    </html>
  </xsl:template>

  <!-- ══════════════════════════════════════════════
       SITEMAP INDEX
  ══════════════════════════════════════════════ -->
  <xsl:template match="sm:sitemapindex">
    <xsl:variable name="count" select="count(sm:sitemap)"/>

    <!-- Stats -->
    <div class="stats">
      <div class="stat">
        <div class="stat-val"><xsl:value-of select="$count"/></div>
        <div class="stat-lbl">Alt Sitemap</div>
      </div>
    </div>

    <p class="section-title">Sitemap İndeksi</p>
    <div class="index-grid">
      <xsl:for-each select="sm:sitemap">
        <xsl:variable name="url" select="sm:loc"/>
        <xsl:variable name="type">
          <xsl:choose>
            <xsl:when test="contains($url,'type=posts')">posts</xsl:when>
            <xsl:when test="contains($url,'type=pages')">pages</xsl:when>
            <xsl:when test="contains($url,'type=categories')">categories</xsl:when>
            <xsl:when test="contains($url,'type=news')">news</xsl:when>
            <xsl:otherwise>sitemap</xsl:otherwise>
          </xsl:choose>
        </xsl:variable>
        <xsl:variable name="icon">
          <xsl:choose>
            <xsl:when test="$type='posts'">📄</xsl:when>
            <xsl:when test="$type='pages'">🗂</xsl:when>
            <xsl:when test="$type='categories'">🏷</xsl:when>
            <xsl:when test="$type='news'">📰</xsl:when>
            <xsl:otherwise>🗺</xsl:otherwise>
          </xsl:choose>
        </xsl:variable>
        <xsl:variable name="label">
          <xsl:choose>
            <xsl:when test="$type='posts'">Yazılar</xsl:when>
            <xsl:when test="$type='pages'">Sayfalar</xsl:when>
            <xsl:when test="$type='categories'">Kategoriler</xsl:when>
            <xsl:when test="$type='news'">Haberler</xsl:when>
            <xsl:otherwise>Sitemap</xsl:otherwise>
          </xsl:choose>
        </xsl:variable>
        <a class="index-item" href="{$url}">
          <span class="index-item-icon"><xsl:value-of select="$icon"/></span>
          <div class="index-item-label"><xsl:value-of select="$label"/></div>
          <div class="index-item-url"><xsl:value-of select="$url"/></div>
          <xsl:if test="sm:lastmod">
            <div class="index-item-date"><xsl:value-of select="sm:lastmod"/></div>
          </xsl:if>
        </a>
      </xsl:for-each>
    </div>
  </xsl:template>

  <!-- ══════════════════════════════════════════════
       URL SET  (posts / pages / categories)
  ══════════════════════════════════════════════ -->
  <xsl:template match="sm:urlset">
    <xsl:variable name="total" select="count(sm:url)"/>
    <xsl:variable name="isNews" select="count(sm:url/news:news) > 0"/>

    <!-- Stats -->
    <div class="stats">
      <div class="stat">
        <div class="stat-val"><xsl:value-of select="$total"/></div>
        <div class="stat-lbl">Toplam URL</div>
      </div>
      <xsl:if test="not($isNews)">
        <div class="stat">
          <div class="stat-val">
            <xsl:value-of select="count(sm:url[sm:priority &gt;= 0.8])"/>
          </div>
          <div class="stat-lbl">Yüksek Öncelik</div>
        </div>
        <div class="stat">
          <div class="stat-val">
            <xsl:value-of select="count(sm:url[sm:lastmod])"/>
          </div>
          <div class="stat-lbl">Tarihli URL</div>
        </div>
      </xsl:if>
    </div>

    <div class="card">
      <!-- News sitemap -->
      <xsl:if test="$isNews">
        <table>
          <thead>
            <tr>
              <th>Başlık</th>
              <th>URL</th>
              <th>Yayın Tarihi</th>
            </tr>
          </thead>
          <tbody>
            <xsl:for-each select="sm:url">
              <tr>
                <td>
                  <div class="news-title"><xsl:value-of select="news:news/news:title"/></div>
                  <xsl:if test="news:news/news:keywords">
                    <div class="news-meta">
                      <span class="badge badge-gray"><xsl:value-of select="news:news/news:keywords"/></span>
                    </div>
                  </xsl:if>
                </td>
                <td class="url-cell">
                  <a href="{sm:loc}" target="_blank"><xsl:value-of select="sm:loc"/></a>
                </td>
                <td class="date-cell">
                  <xsl:value-of select="substring(news:news/news:publication_date,1,10)"/>
                </td>
              </tr>
            </xsl:for-each>
          </tbody>
        </table>
        <xsl:if test="$total = 0">
          <div class="empty">Son 48 saatte yayınlanmış içerik bulunamadı.</div>
        </xsl:if>
      </xsl:if>

      <!-- Normal sitemap -->
      <xsl:if test="not($isNews)">
        <table>
          <thead>
            <tr>
              <th>URL</th>
              <th>Son Güncelleme</th>
              <th>Sıklık</th>
              <th>Öncelik</th>
            </tr>
          </thead>
          <tbody>
            <xsl:for-each select="sm:url">
              <tr>
                <td class="url-cell">
                  <a href="{sm:loc}" target="_blank"><xsl:value-of select="sm:loc"/></a>
                </td>
                <td class="date-cell">
                  <xsl:choose>
                    <xsl:when test="sm:lastmod">
                      <xsl:value-of select="substring(sm:lastmod,1,10)"/>
                    </xsl:when>
                    <xsl:otherwise>—</xsl:otherwise>
                  </xsl:choose>
                </td>
                <td>
                  <xsl:choose>
                    <xsl:when test="sm:changefreq">
                      <span class="badge badge-gray"><xsl:value-of select="sm:changefreq"/></span>
                    </xsl:when>
                    <xsl:otherwise><span style="color:var(--muted)">—</span></xsl:otherwise>
                  </xsl:choose>
                </td>
                <td>
                  <xsl:if test="sm:priority">
                    <div class="prio">
                      <span class="prio-dot">
                        <xsl:attribute name="class">
                          prio-dot
                          <xsl:choose>
                            <xsl:when test="sm:priority &gt;= 0.8"> prio-high</xsl:when>
                            <xsl:when test="sm:priority &gt;= 0.6"> prio-med</xsl:when>
                            <xsl:otherwise> prio-low</xsl:otherwise>
                          </xsl:choose>
                        </xsl:attribute>
                      </span>
                      <xsl:value-of select="sm:priority"/>
                    </div>
                  </xsl:if>
                </td>
              </tr>
            </xsl:for-each>
          </tbody>
        </table>
      </xsl:if>
    </div>
  </xsl:template>

</xsl:stylesheet>
