<?php
/**
 * Сборка js/content.js из data/main.json, data/lunch.json и data/points.json.
 * Имена констант те же, что читает js/main.js, — сайт и анимации не меняются,
 * данные доступны сразу, без fetch. Скрытые блюда и пустые разделы в файл не попадают.
 */
declare(strict_types=1);

function js_value($v): string
{
    // JSON — корректный JS. Экранируем <, >, & на всякий случай.
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_PRETTY_PRINT);
}

/** Блюдо в формате, который ждёт main.js. */
function gen_item(array $it): array
{
    $out = ['id' => $it['id'], 'name' => $it['name']];
    if (($it['sub'] ?? '') !== '') $out['sub'] = $it['sub'];
    $out['w'] = $it['w'] ?? '';
    $out['p'] = $it['p'];
    if (!empty($it['opts'])) {
        $out['opts'] = array_map(fn($o) => [$o['label'], $o['w'], $o['p'], (bool) $o['hot']], $it['opts']);
    }
    if (!empty($it['from'])) $out['from'] = true;
    if (!empty($it['hot'])) $out['hot'] = true;
    if (!empty($it['new'])) $out['new'] = true;
    if (($it['img'] ?? '') !== '') $out['img'] = $it['img'];
    if (($it['d'] ?? '') !== '') $out['d'] = $it['d'];
    return $out;
}

function build_content(): string
{
    $main = read_json(section_path('main'));
    $lunch = read_json(section_path('lunch'));
    $contacts = read_json(SITE_ROOT . '/data/points.json');
    unset($contacts['_readme']);

    $menu = [];
    $dishes = [];
    foreach ($main['menu']['categories'] ?? [] as $c) {
        $items = array_values(array_filter($c['items'] ?? [], fn($it) => empty($it['hidden'])));
        foreach ($items as $it) $dishes[$it['id']] = $it;
        // Скрытый или пустой раздел не показываем: вкладка без блюд сломала бы навигацию
        if (!empty($c['hidden']) || !$items) continue;
        $cat = ['id' => $c['id'], 'title' => $c['title']];
        if (($c['short'] ?? '') !== '') $cat['short'] = $c['short'];
        if (($c['note'] ?? '') !== '') $cat['note'] = $c['note'];
        if (($c['type'] ?? '') === 'list') $cat['plain'] = true;
        $cat['items'] = array_map('gen_item', $items);
        $menu[] = $cat;
    }

    $sides = [];
    foreach ($lunch['sides'] ?? [] as $s) {
        if (!empty($s['hidden'])) continue;
        $sides[] = ['id' => $s['id'], 'name' => $s['name'], 'sub' => $s['sub'] ?? '', 'img' => $s['img'] ?? ''];
    }
    $mains = [];
    foreach ($lunch['mains'] ?? [] as $m) {
        if (!empty($m['hidden'])) continue;
        $row = ['id' => $m['id'], 'name' => $m['name'], 'sub' => $m['sub'] ?? '', 'sauce' => $m['sauce'] ?? '',
            'w' => (int) $m['w'], 'p' => (int) $m['p']];
        if (!empty($m['hot'])) $row['hot'] = true;
        if (!empty($m['new'])) $row['new'] = true;
        $row['img'] = $m['img'] ?? '';
        $mains[] = $row;
        $dishes[$m['id']] = ['w' => (string) $m['w'], 'p' => $m['p'], 'hot' => !empty($m['hot']), 'img' => $m['img'] ?? '', 'opts' => []];
    }

    // Витрина: название и подпись свои, цена, вес, фото и «острое» — из самого блюда
    $showcase = [];
    foreach ($main['showcase'] ?? [] as $s) {
        if (!empty($s['hidden']) || !isset($dishes[$s['ref']])) continue;
        $d = $dishes[$s['ref']];
        $row = ['id' => $s['ref'], 'name' => $s['name'], 'sub' => $s['sub'] ?? '', 'w' => $d['w'] ?? '', 'p' => $d['p']];
        if (!empty($d['from']) || !empty($d['opts'])) $row['from'] = true;
        if (!empty($d['hot'])) $row['hot'] = true;
        if (($s['tag'] ?? '') !== '') $row['tag'] = $s['tag'];
        $row['img'] = $d['img'] ?? '';
        $showcase[] = $row;
    }

    $parts = [
        "/* ─────────────────────────────────────────────────────────────",
        "   ЧЕВАПНО МЕСТО · данные главной страницы",
        "   Файл генерируется админкой, не редактировать вручную.",
        "   Источник: data/main.json (меню, витрина, бегущие строки),",
        "   data/lunch.json (ланчи), data/points.json (точки и доставка).",
        "   Пересобрать вручную: php admin/tools/build-content.php",
        "   ───────────────────────────────────────────────────────────── */",
        '',
        'const CONTACTS = ' . js_value($contacts) . ';',
        '',
        'const MENU = ' . js_value($menu) . ';',
        '',
        'const MENU_FOOT = ' . js_value((string) ($main['menu']['foot'] ?? '')) . ';',
        '',
        'const SHOWCASE = ' . js_value($showcase) . ';',
        '',
        'const LUNCH_SIDES = ' . js_value($sides) . ';',
        '',
        'const LUNCH_MAINS = ' . js_value($mains) . ';',
        '',
        'const LUNCH_NOTE = ' . js_value((string) ($lunch['note'] ?? '')) . ';',
        '',
        'const MARQUEE_TOP = ' . js_value(array_values($main['marquee']['top'] ?? [])) . ';',
        'const MARQUEE_BOTTOM = ' . js_value(array_values($main['marquee']['bottom'] ?? [])) . ';',
        '',
    ];
    return implode("\n", $parts);
}

function write_content(): void
{
    atomic_write(SITE_ROOT . '/js/content.js', build_content());
    write_seo();
    bust_assets();
}

/**
 * Метка версии у CSS и JS в HTML: href="css/style.css?v=1a2b3c4d".
 * На хостинге статику отдаёт nginx с кэшем на недели, и без метки браузер
 * показывал бы старые цены. Метка — по содержимому файла, меняется только если файл изменился.
 */
function bust_assets(): void
{
    foreach (['index.html', 'menu.html'] as $page) {
        $path = SITE_ROOT . '/' . $page;
        $html = @file_get_contents($path);
        if ($html === false) continue;
        $new = preg_replace_callback(
            '#(src|href)="((?:css|js)/[A-Za-z0-9_./-]+\.(?:css|js))(?:\?v=[0-9a-f]*)?"#',
            function ($m) {
                $file = SITE_ROOT . '/' . $m[2];
                if (!is_file($file)) return $m[0];
                return $m[1] . '="' . $m[2] . '?v=' . substr(md5_file($file), 0, 8) . '"';
            },
            $html
        );
        if ($new !== null && $new !== $html) {
            try { atomic_write($path, $new); } catch (AppError $e) { error_log('[assets] ' . $e->getMessage()); }
        }
    }
}

/* ─────────────────────────────────────────────────────────────
   Поисковики: разметка schema.org, метатеги для соцсетей,
   robots.txt и sitemap.xml. Всё собирается из data/points.json,
   поэтому адреса, часы и телефоны в поиске всегда совпадают с сайтом.
   Адрес сайта — поле "site" в data/points.json.
   ───────────────────────────────────────────────────────────── */

const SEO_DAYS = ['Пн' => 'Monday', 'Вт' => 'Tuesday', 'Ср' => 'Wednesday', 'Чт' => 'Thursday', 'Пт' => 'Friday', 'Сб' => 'Saturday', 'Вс' => 'Sunday'];

/** «Вс — Чт», «12:00 — 00:00» → OpeningHoursSpecification. Диапазон дней может переходить через неделю. */
function seo_hours(array $hours): array
{
    $order = array_keys(SEO_DAYS);
    $out = [];
    foreach ($hours as $row) {
        [$days, $time] = array_pad((array) $row, 2, '');
        if (!preg_match_all('/Пн|Вт|Ср|Чт|Пт|Сб|Вс/u', (string) $days, $m) || !$m[0]) continue;
        $d = $m[0];
        $list = $d;
        if (count($d) === 2 && preg_match('/[—–-]/u', (string) $days)) {
            $list = [];
            $i = array_search($d[0], $order, true);
            $end = array_search($d[1], $order, true);
            for ($k = 0; $k < 7; $k++) {
                $list[] = $order[$i];
                if ($i === $end) break;
                $i = ($i + 1) % 7;
            }
        }
        if (!preg_match('/(\d{1,2}:\d{2})\D+(\d{1,2}:\d{2})/u', (string) $time, $t)) continue;
        $out[] = [
            '@type' => 'OpeningHoursSpecification',
            'dayOfWeek' => array_map(fn($x) => 'https://schema.org/' . SEO_DAYS[$x], $list),
            'opens' => $t[1],
            'closes' => $t[2],
        ];
    }
    return $out;
}

function seo_restaurant(array $p, int $i, array $c, string $site): array
{
    $tel = preg_replace('/[^\d+]/', '', (string) ($p['phone'] ?? ''));
    $r = [
        '@type' => 'Restaurant',
        '@id' => $site . '#point-' . ($i + 1),
        'name' => 'Чевапно Место',
        'description' => !empty($p['note']) ? 'Сербское бистро. ' . $p['note'] : 'Сербское бистро: чевапи, плескавица, питы, чорбы на мангале.',
        'url' => $site,
        'image' => $site . 'assets/img/og-image.jpg',
        'servesCuisine' => ['Сербская кухня', 'Балканская кухня', 'Гриль'],
        'priceRange' => '₽₽',
        'address' => [
            '@type' => 'PostalAddress',
            'streetAddress' => (string) ($p['address'] ?? ''),
            'addressLocality' => (string) ($c['city'] ?? ''),
            'addressCountry' => 'RU',
        ],
        'hasMenu' => $site . (!empty($p['menu']) ? $p['menu'] : '#menu'),
        'parentOrganization' => ['@id' => $site . '#org'],
    ];
    if ($tel) $r['telephone'] = $tel;
    $h = seo_hours($p['hours'] ?? []);
    if ($h) $r['openingHoursSpecification'] = $h;
    return $r;
}

/** Блок между <!-- seo:start --> и <!-- seo:end -->: ссылка canonical, метатеги для соцсетей, JSON-LD. */
function seo_block(string $html, string $page, array $c, string $site): string
{
    preg_match('#<title>(.*?)</title>#su', $html, $mt);
    preg_match('#<meta name="description" content="([^"]*)"#u', $html, $md);
    $title = html_entity_decode($mt[1] ?? 'Чевапно Место', ENT_QUOTES, 'UTF-8');
    $desc = html_entity_decode($md[1] ?? '', ENT_QUOTES, 'UTF-8');
    $url = $site . ($page === 'index.html' ? '' : $page);
    $points = $c['points'] ?? [];

    if ($page === 'index.html') {
        $graph = [
            ['@type' => 'WebSite', '@id' => $site . '#site', 'url' => $site, 'name' => 'Чевапно Место', 'inLanguage' => 'ru'],
            [
                '@type' => 'Organization', '@id' => $site . '#org', 'name' => 'Чевапно Место', 'url' => $site,
                'logo' => $site . 'assets/img/logo-main-white.png',
                'sameAs' => array_values(array_filter(array_map(fn($s) => $s['href'] ?? '', $c['socials'] ?? []))),
            ] + (!empty($c['legal']['name']) ? ['legalName' => $c['legal']['name'], 'taxID' => (string) ($c['legal']['inn'] ?? '')] : []),
        ];
        foreach ($points as $i => $p) $graph[] = seo_restaurant($p, $i, $c, $site);
    } else {
        // Страница меню — точка со своим меню (5-я Просека)
        $graph = [];
        foreach ($points as $i => $p) if (!empty($p['menu']) && $p['menu'] === $page) $graph[] = seo_restaurant($p, $i, $c, $site);
        $graph[] = [
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Главная', 'item' => $site],
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Меню', 'item' => $url],
            ],
        ];
    }
    $ld = json_encode(['@context' => 'https://schema.org', '@graph' => $graph],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_PRETTY_PRINT);
    $e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $lines = [
        '<!-- seo:start — блок обновляется автоматически из data/points.json -->',
        '<link rel="canonical" href="' . $e($url) . '">',
        '<meta property="og:type" content="website">',
        '<meta property="og:site_name" content="Чевапно Место">',
        '<meta property="og:locale" content="ru_RU">',
        '<meta property="og:title" content="' . $e($title) . '">',
        '<meta property="og:description" content="' . $e($desc) . '">',
        '<meta property="og:url" content="' . $e($url) . '">',
        '<meta property="og:image" content="' . $e($site . 'assets/img/og-image.jpg') . '">',
        '<meta property="og:image:width" content="1200">',
        '<meta property="og:image:height" content="630">',
        '<meta name="twitter:card" content="summary_large_image">',
        '<script type="application/ld+json">',
        $ld,
        '</script>',
        '<!-- seo:end -->',
    ];
    return implode("\n", $lines);
}

/** Обновить SEO во всех файлах. Ошибка здесь не мешает сохранению меню — только пишется в журнал. */
function write_seo(): void
{
    try {
        $c = read_json(SITE_ROOT . '/data/points.json');
    } catch (AppError $e) {
        return;
    }
    $site = trim((string) ($c['site'] ?? ''));
    if ($site === '') return;
    $site = rtrim($site, '/') . '/';

    foreach (['index.html', 'menu.html'] as $page) {
        $path = SITE_ROOT . '/' . $page;
        $html = @file_get_contents($path);
        if ($html === false || !str_contains($html, '<!-- seo:start')) continue;
        $new = preg_replace_callback('#<!-- seo:start.*?<!-- seo:end -->#su', fn() => seo_block($html, $page, $c, $site), $html, 1);
        if ($new !== null && $new !== $html) {
            try { atomic_write($path, $new); } catch (AppError $e) { error_log('[seo] ' . $e->getMessage()); }
        }
    }

    $robots = "User-agent: *\nAllow: /\nDisallow: /admin/\nDisallow: /data/_backups/\n\nSitemap: {$site}sitemap.xml\n";
    $today = date('Y-m-d');
    $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
        . "  <url>\n    <loc>{$site}</loc>\n    <lastmod>{$today}</lastmod>\n    <changefreq>weekly</changefreq>\n    <priority>1.0</priority>\n  </url>\n"
        . "  <url>\n    <loc>{$site}menu.html</loc>\n    <lastmod>{$today}</lastmod>\n    <changefreq>weekly</changefreq>\n    <priority>0.8</priority>\n  </url>\n"
        . "</urlset>\n";
    foreach (['robots.txt' => $robots, 'sitemap.xml' => $sitemap] as $f => $body) {
        $path = SITE_ROOT . '/' . $f;
        if (is_file($path) && file_get_contents($path) === $body) continue;
        try { atomic_write($path, $body); } catch (AppError $e) { error_log('[seo] ' . $e->getMessage()); }
    }
}
