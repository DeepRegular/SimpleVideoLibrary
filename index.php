<?php
declare(strict_types=1);

$CONFIG = array_replace(
    require __DIR__ . '/config.default.php',
    is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : []
);

/*
 * upgrade-insecure-requests は HTTPS のときだけ付ける
 * (HTTPで付けると、CSS・動画・検索フォームが全部HTTPSへ向いて壊れる)
 */
$isHttps =
    (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

header(
    "Content-Security-Policy: "
    . "default-src 'self'; "
    . "script-src 'self'; "
    . "style-src 'self' 'unsafe-inline'; "
    . "img-src 'self' data: blob:; "
    . "media-src 'self' blob:; "
    . "font-src 'self'; "
    . "connect-src 'self'; "
    . "object-src 'none'; "
    . "base-uri 'self'; "
    . "frame-ancestors 'none'; "
    . "form-action 'self'"
    . ($isHttps ? '; upgrade-insecure-requests' : '')
);

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

$SiteTitle = (string)$CONFIG['site_title'];

$INDEX_FILE = __DIR__ . '/index.json';

define('PAGE_LIMIT', max(1, (int)$CONFIG['page_limit']));
define('LATEST_LIMIT', max(1, (int)$CONFIG['latest_limit']));

$TEMPLATE = [
    'index'   => 'index.html',
    'search'  => 'search.html',
    'episode' => 'episode.html',
];

if (!file_exists($INDEX_FILE)) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    die("index.json がありません。php build_index.php を実行してください。\n");
}

$INDEX = json_decode((string)file_get_contents($INDEX_FILE), true);

if (!is_array($INDEX)) {
    error_log('index.json broken - fallback empty array');
    $INDEX = [];
}

$category = getParam('category');
$series   = getParam('series');
$id       = getParam('id');
$search   = trim(getParam('search'));

$page       = getPage('page');
$pageTitle  = getPage('page_title');
$pageSeries = getPage('page_series');

$route = detectRoute($category, $series, $id, $search);

switch ($route) {

    case 'top':
        renderTop($INDEX);
        break;

    case 'category':
        renderCategory($INDEX, $category, $page);
        break;

    case 'series':
        renderSeries($INDEX, $category, $series, $page);
        break;

    case 'series_from_search':
        renderSeriesFromSearch($INDEX, $series, $page);
        break;

    case 'watch':
        renderWatch($INDEX, $id);
        break;

    case 'search':
        renderSearch($INDEX, $search, $pageTitle, $pageSeries);
        break;

    default:
        redirectHome();
}

/* =========================
 * INPUT
 *======================== */

/*
 * ?id[]=x のような配列は無視する
 */
function getParam(string $key): string
{
    $v = $_GET[$key] ?? '';

    return is_string($v) ? $v : '';
}

function getPage(string $key): int
{
    return max(1, (int)getParam($key));
}

/* =========================
 * ROUTE
 *======================== */

function detectRoute(string $category, string $series, string $id, string $search): string
{
    if ($id !== '') {
        return 'watch';
    }

    /*
     * シリーズ優先
     * search付きでもシリーズ画面へ行く
     */
    if ($series !== '' && $category === '') {
        return 'series_from_search';
    }

    if ($category !== '' && $series !== '') {
        return 'series';
    }

    if ($category !== '') {
        return 'category';
    }

    if ($search !== '') {
        return 'search';
    }

    return 'top';
}

/* =========================
 * SEARCH UTIL
 *======================== */

function normalize(string $s): string
{
    $s = mb_convert_kana($s, 'asKV', 'UTF-8');
    $s = mb_strtolower($s, 'UTF-8');

    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
    $s = preg_replace('/\s+/u', ' ', $s);

    return trim($s);
}

function splitKeywords(string $q): array
{
    $q = normalize($q);
    if ($q === '') return [];
    return explode(' ', $q);
}

function matchKeywords(string $target, array $keywords): bool
{
    if (empty($keywords)) return false;

    $target = normalize($target);

    foreach ($keywords as $word) {
        if (!str_contains($target, $word)) {
            return false;
        }
    }

    return true;
}

/* =========================
 * DATA
 *======================== */

function getCategories(array $index): array
{
    $out = [];

    foreach ($index as $i) {
        $c = $i['category'] ?? '';
        if ($c === '') continue;
        $out[$c] = true;
    }

    // "2024" のような数字だけの名前は配列キーで int になるため文字列へ戻す
    $categories = array_map('strval', array_keys($out));
    sort($categories, SORT_NATURAL | SORT_FLAG_CASE);

    return $categories;
}

function filterCategory(array $index, string $category): array
{
    return array_values(array_filter(
        $index,
        static fn($i) => ($i['category'] ?? '') === $category
    ));
}

function filterSeries(array $index, string $category, string $series): array
{
    return array_values(array_filter(
        $index,
        static fn($i) =>
        ($i['category'] ?? '') === $category &&
        seriesName($i) === $series
    ));
}

function seriesName(array $item): string
{
    $name = (string)($item['series'] ?? '');

    return $name !== '' ? $name : 'Other';
}

/*
 * 縦動画や上下を切った映画（1920x800等）もあるので、高さだけでは決めない
 */
function qualityBadge(array $item): string
{
    $w = (int)($item['width'] ?? 0);
    $h = (int)($item['height'] ?? 0);

    if ($h <= 0) return '';

    $long  = max($w, $h);
    $short = $w > 0 ? min($w, $h) : $h;

    if ($long >= 3840 || $short >= 2160) $quality = '4K';
    elseif ($long >= 2560 || $short >= 1440) $quality = '1440p';
    elseif ($long >= 1920 || $short >= 1080) $quality = '1080p';
    elseif ($long >= 1280 || $short >= 720) $quality = '720p';
    else $quality = 'SD';

    return "<span class='quality-badge'>{$quality}</span>";
}

/*
 * サムネイルが無いときに src='' を出すと、ページ自身を画像として取りに行く
 */
function thumbImg(array $item, string $safeTitle): string
{
    $thumb = htmlspecialchars(toWebPath((string)($item['thumb'] ?? '')), ENT_QUOTES, 'UTF-8');

    return $thumb !== ''
    ? "<img src='{$thumb}' class='content-thumb' alt='{$safeTitle}'>"
    : '';
}

/* =========================
 * PAGINATION
 *======================== */

function paginate(array $items, int $page, int $limit): array
{
    $total = count($items);

    // 範囲外のページは最終ページに寄せる
    $page = min($page, max(1, (int)ceil($total / $limit)));

    $paged = array_slice(
        $items,
        ($page - 1) * $limit,
        $limit
    );

    return [$paged, $total, $page];
}

/*
 * ページ番号は最大 9 枠
 * (先頭・最終・現在位置の前後だけを出し、間は「…」にする)
 */
function pagination(int $page, int $total, int $limit, string $key = 'page'): string
{
    if ($total <= $limit) return '';

    $pages = (int)ceil($total / $limit);

    $q = $_GET;
    unset($q[$key]);

    $link = static function (int $to, string $label, string $rel = '') use ($q, $key): string {
        $q[$key] = $to;
        $safeUrl = htmlspecialchars('?' . http_build_query($q), ENT_QUOTES, 'UTF-8');

        $attr = $rel === '' ? "class='page-link'" : "class='page-link page-step' rel='{$rel}'";

        return "<a {$attr} href='{$safeUrl}'>{$label}</a>";
    };

    $html = "<nav class='pagination' aria-label='ページ送り'><div class='pagination-list'>";

    // 端のページでも枠を残し、ボタンの位置がずれないようにする
    $html .= $page > 1
    ? $link($page - 1, '‹ 前へ', 'prev')
    : "<span class='page-link page-step page-disabled'>‹ 前へ</span>";

    foreach (pageNumbers($page, $pages) as $i) {

        if ($i === 0) {
            $html .= "<span class='page-gap'>…</span>";
            continue;
        }

        $html .= $i === $page
        ? "<span class='page-link page-current' aria-current='page'>{$i}</span>"
        : $link($i, (string)$i);
    }

    $html .= $page < $pages
    ? $link($page + 1, '次へ ›', 'next')
    : "<span class='page-link page-step page-disabled'>次へ ›</span>";

    $html .= '</div>';

    if ($pages > 9) {
        $html .= pageJump($page, $pages, $key, $q);
    }

    return $html . '</nav>';
}

/*
 * 表示するページ番号の並び。0 は「…」
 */
function pageNumbers(int $page, int $pages): array
{
    if ($pages <= 9) return range(1, $pages);

    $from = max(3, min($page - 2, $pages - 6));
    $to   = $from + 4;

    return [
        1,
        $from === 3 ? 2 : 0,
        ...range($from, $to),
        $to === $pages - 2 ? $pages - 1 : 0,
        $pages,
    ];
}

/*
 * ページ番号を入力して移動するフォーム
 */
function pageJump(int $page, int $pages, string $key, array $query): string
{
    $html = "<form class='page-jump' method='get'>";

    foreach ($query as $name => $value) {

        if (!is_string($value)) continue;

        $safeName  = htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8');
        $safeValue = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

        $html .= "<input type='hidden' name='{$safeName}' value='{$safeValue}'>";
    }

    return $html
    . "<input class='page-input' type='number' name='{$key}' value='{$page}'"
    . " min='1' max='{$pages}' required aria-label='ページ番号'>"
    . "<span>/ {$pages} ページ</span>"
    . "<button class='page-link' type='submit'>移動</button>"
    . '</form>';
}

/* =========================
 * TOP
 *======================== */

function renderTop(array $index): void
{
    global $SiteTitle, $TEMPLATE;

    usort(
        $index,
        static fn($a, $b) =>
    ($b['created_at'] ?? 0) <=> ($a['created_at'] ?? 0)
    );

    $latest = array_slice($index, 0, LATEST_LIMIT);

    echo renderTemplate($TEMPLATE['index'], [
        'PageTitle'    => $SiteTitle,
        'Menu'         => buildMenu(getCategories($index)),
        'SectionTitle' => '<h2 class="section-title">▶ 新着動画</h2>',
        'Breadcrumbs'  => buildBreadcrumbs([
            ['label' => 'Home', 'url' => null],
        ]),
        'ContentsList' => buildVideoCards($latest),
        'Pagination'   => '',
        'SearchQuery'  => '',
        'EmptyState'   => $latest ? 'hidden' : '',
    ]);
}

/* =========================
 * CATEGORY
 *======================== */

function renderCategory(array $index, string $category, int $page): void
{
    global $SiteTitle, $TEMPLATE;

    $files = filterCategory($index, $category);

    $map = [];
    foreach ($files as $f) {
        $map[seriesName($f)][] = $f;
    }

    $seriesList = [];
    foreach ($map as $series => $items) {
        $seriesList[] = [
            'series' => $series,
            'items'  => $items,
        ];
    }

    [$paged, $total, $page] = paginate($seriesList, $page, PAGE_LIMIT);

    echo renderTemplate($TEMPLATE['index'], [
        'PageTitle'   => $category . ' | ' . $SiteTitle,
        'Menu'        => buildMenu(getCategories($index)),
        'Breadcrumbs' => buildBreadcrumbs([
            ['label' => 'Home', 'url' => './'],
            ['label' => $category, 'url' => null],
        ]),
        'ContentsList'=> buildSeriesCards($category, $paged),
        'Pagination'  => pagination($page, $total, PAGE_LIMIT),
        'SearchQuery' => '',
        'EmptyState'  => $total > 0 ? 'hidden' : '',
    ]);
}

/* =========================
 * SERIES
 *======================== */

function renderSeries(array $index, string $category, string $series, int $page): void
{
    global $SiteTitle, $TEMPLATE;

    $files = filterSeries($index, $category, $series);

    [$paged, $total, $page] = paginate($files, $page, PAGE_LIMIT);

    echo renderTemplate($TEMPLATE['index'], [
        'PageTitle'   => $category . ' | ' . $series . ' | ' . $SiteTitle,
        'Menu'        => buildMenu(getCategories($index)),
        'Breadcrumbs' => buildBreadcrumbs([
            ['label' => 'Home', 'url' => './'],
            ['label' => $category, 'url' => '?category=' . urlencode($category)],
            ['label' => $series, 'url' => null],
        ]),
        'ContentsList'=> buildVideoCards($paged),
        'Pagination'  => pagination($page, $total, PAGE_LIMIT),
        'SearchQuery' => '',
        'EmptyState'  => $total > 0 ? 'hidden' : '',
    ]);
}

/* =========================
 * SERIES FROM SEARCH
 *======================== */

function renderSeriesFromSearch(array $index, string $series, int $page): void
{
    global $SiteTitle, $TEMPLATE;

    $search     = trim(getParam('search'));
    $pageTitle  = getPage('page_title');
    $pageSeries = getPage('page_series');

    $files = array_values(array_filter(
        $index,
        static fn($i) => seriesName($i) === $series
    ));

    [$paged, $total, $page] = paginate($files, $page, PAGE_LIMIT);

    echo renderTemplate($TEMPLATE['index'], [
        'PageTitle'   => $series . ' | ' . $SiteTitle,
        'Menu'        => buildMenu(getCategories($index)),
        'Breadcrumbs' => buildBreadcrumbs([
            ['label' => 'Home', 'url' => './'],
            [
                'label' => '検索結果',
                'url' => './?' . http_build_query([
                    'search'      => $search,
                    'page_title'  => $pageTitle,
                    'page_series' => $pageSeries,
                ]),
            ],
            ['label' => $series, 'url' => null],
        ]),
        'ContentsList'=> buildVideoCards($paged),
        'Pagination'  => pagination($page, $total, PAGE_LIMIT),
        'SearchQuery' => '',
        'EmptyState'  => $total > 0 ? 'hidden' : '',
    ]);
}

/* =========================
 * WATCH
 *======================== */

function renderWatch(array $index, string $id): void
{
    global $SiteTitle, $TEMPLATE;

    $item = null;

    foreach ($index as $i) {
        if (($i['id'] ?? '') === $id) {
            $item = $i;
            break;
        }
    }

    if (!$item) {
        redirectHome();
    }

    $filePath = (string)($item['file'] ?? '');

    if ($filePath === '' || !file_exists($filePath)) {
        redirectHome();
    }

    $category = (string)($item['category'] ?? '');
    $series   = seriesName($item);
    $title    = (string)($item['title'] ?? '');

    $list = filterSeries($index, $category, $series);

    $pos = array_search($id, array_column($list, 'id'), true);

    $prevItem = $pos !== false ? ($list[$pos - 1] ?? null) : null;
    $nextItem = $pos !== false ? ($list[$pos + 1] ?? null) : null;

    $isSingle = $series === $title && count($list) === 1;

    if ($isSingle) {
        // 単発 → カテゴリへ
        $seriesUrl = '?category=' . urlencode($category);
        $seriesLabel = $category;
    } else {
        // 通常 → シリーズへ
        $seriesUrl = '?category=' . urlencode($category) . '&series=' . urlencode($series);
        $seriesLabel = $series;
    }

    $breadcrumbs = $isSingle
    ? [
        ['label' => 'Home', 'url' => './'],
        ['label' => $category, 'url' => '?category=' . urlencode($category)],
        ['label' => $title, 'url' => null],
    ]
    : [
        ['label' => 'Home', 'url' => './'],
        ['label' => $category, 'url' => '?category=' . urlencode($category)],
        ['label' => $series, 'url' => $seriesUrl],
        ['label' => $title, 'url' => null],
    ];

    $nav = [
        'prev'          => $prevItem['id'] ?? null,
        'next'          => $nextItem['id'] ?? null,
        'current_title' => $title,
        'series_url'    => $seriesUrl,
        'series_label'  => $seriesLabel,
    ];

    echo renderTemplate($TEMPLATE['episode'], [
        'PageTitle' => ($isSingle ? $title : $series . ' | ' . $title) . ' | ' . $SiteTitle,
        'Menu' => buildMenu(getCategories($index)),
        'Breadcrumbs' => buildBreadcrumbs($breadcrumbs),
        'MovieURL' => htmlspecialchars(toWebPath($filePath), ENT_QUOTES, 'UTF-8'),
        'ThumbnailURL' => htmlspecialchars(toWebPath((string)($item['thumb'] ?? '')), ENT_QUOTES, 'UTF-8'),
        'Episode' => htmlspecialchars($id, ENT_QUOTES, 'UTF-8'),
        'SubNav' => buildSubnav($index, $nav),
    ]);
}

/* =========================
 * SEARCH
 *======================== */

function renderSearch(array $index, string $search, int $pageTitle, int $pageSeries): void
{
    global $SiteTitle, $TEMPLATE;

    $keywords = splitKeywords($search);

    $titleMatches = array_values(array_filter(
        $index,
        static fn($i) => matchKeywords((string)($i['title'] ?? ''), $keywords)
    ));

    $seriesMap = [];

    foreach ($index as $item) {
        if (matchKeywords((string)($item['series'] ?? ''), $keywords)) {
            $seriesMap[seriesName($item)][] = $item;
        }
    }

    $seriesList = [];
    foreach ($seriesMap as $name => $items) {
        $seriesList[] = [
            'series' => $name,
            'items'  => $items,
        ];
    }

    [$seriesPaged, $seriesTotal, $pageSeries] = paginate($seriesList, $pageSeries, PAGE_LIMIT);
    [$titlePaged, $titleTotal, $pageTitle] = paginate($titleMatches, $pageTitle, PAGE_LIMIT);

    echo renderTemplate($TEMPLATE['search'], [
        'PageTitle'       => '検索: ' . $search . ' | ' . $SiteTitle,
        'Menu'            => buildMenu(getCategories($index)),
        'SearchQuery'     => htmlspecialchars($search, ENT_QUOTES, 'UTF-8'),
        'SeriesCount'     => $seriesTotal,
        'SeriesResults'   => buildSeriesCards(
            '',
            $seriesPaged,
            [
                'search'      => $search,
                'page_title'  => $pageTitle,
                'page_series' => $pageSeries,
            ]
        ),
        'SeriesPagination'=> pagination($pageSeries, $seriesTotal, PAGE_LIMIT, 'page_series'),
        'TitleCount'      => $titleTotal,
        'TitleResults'    => buildVideoCards($titlePaged),
        'TitlePagination' => pagination($pageTitle, $titleTotal, PAGE_LIMIT, 'page_title'),
        'EmptyState'      => ($titleTotal + $seriesTotal) > 0 ? 'hidden' : '',
    ]);
}

/* =========================
 * UI
 *======================== */

function buildMenu(array $categories): string
{
    $html = '';

    foreach ($categories as $c) {
        $name = htmlspecialchars($c, ENT_QUOTES, 'UTF-8');
        $url = '?category=' . rawurlencode($c);

        $html .= "<li class='nav-item'><a class='nav-link' href='{$url}'>{$name}</a></li>";
    }

    return $html;
}

function buildBreadcrumbs(array $items): string
{
    $html = '';

    foreach ($items as $i) {
        $label = htmlspecialchars((string)($i['label'] ?? ''), ENT_QUOTES, 'UTF-8');
        $url = $i['url'] ?? null;

        if (!empty($url)) {
            $safeUrl = htmlspecialchars((string)$url, ENT_QUOTES, 'UTF-8');
            $html .= "<li class='breadcrumbs-item'><a href='{$safeUrl}'>{$label}</a></li>";
        } else {
            $html .= "<li class='breadcrumbs-item'><span>{$label}</span></li>";
        }
    }

    return $html;
}

/* =========================
 * SERIES CARDS
 *======================== */

function buildSeriesCards(
    string $category,
    array $seriesList,
    array $extraQuery = []
): string
{
    $html = '';

    foreach ($seriesList as $s) {

        $series = (string)($s['series'] ?? '');
        $items  = $s['items'] ?? [];

        if (!is_array($items) || empty($items)) {
            continue;
        }

        $first = reset($items);

        $title = htmlspecialchars(
            $series,
            ENT_QUOTES,
            'UTF-8'
        );

        $isDirectWatch =
        (($first['title'] ?? '') === $series) &&
        (count($items) === 1);

        $badge = $isDirectWatch ? qualityBadge($first) : '';
        $img   = thumbImg($first, $title);

        if ($isDirectWatch) {

            $url = '?id=' . rawurlencode((string)($first['id'] ?? ''));

        } else {

            $params = $extraQuery;

            if ($category !== '') {
                $params['category'] = $category;
            }

            $params['series'] = $series;

            $url = '?' . http_build_query($params);
        }

        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

        $html .= "
        <li class='content-card'>
        <a class='content-link' href='{$safeUrl}'>
        <figure class='content-thumb-wrap'>
        {$badge}
        {$img}
        </figure>
        <span class='content-title'>{$title}</span>
        </a>
        </li>";
    }

    return $html;
}

/* =========================
 * VIDEO CARDS
 *======================== */

function buildVideoCards(array $items): string
{
    $html = '';

    foreach ($items as $i) {

        $title = htmlspecialchars((string)($i['title'] ?? ''), ENT_QUOTES, 'UTF-8');

        $badge = qualityBadge($i);
        $img   = thumbImg($i, $title);

        $vid = rawurlencode((string)($i['id'] ?? ''));

        $html .= "
        <li class='content-card'>
        <a class='content-link' href='?id={$vid}'>
        <figure class='content-thumb-wrap'>
        {$badge}
        {$img}
        </figure>
        <span class='content-title'>{$title}</span>
        </a>
        </li>";
    }

    return $html;
}

/* =========================
 * SUBNAV
 *======================== */

function buildSubnav(array $index, array $nav): string
{
    $html = '';

    $currentTitle = htmlspecialchars((string)($nav['current_title'] ?? ''), ENT_QUOTES, 'UTF-8');

    $map = array_column($index, null, 'id');

    $makeItem = static function (?array $item) use ($currentTitle) {
        if ($item) {
            $title = htmlspecialchars((string)($item['title'] ?? ''), ENT_QUOTES, 'UTF-8');
            $id = rawurlencode((string)($item['id'] ?? ''));
            return "<a class='subnav-link' href='?id={$id}'>{$title}</a>";
        }
        return "<span class='subnav-link subnav-dummy'>{$currentTitle}</span>";
    };

    $prevItem = null;
    $nextItem = null;

    if (!empty($nav['prev'])) {
        $prevItem = $map[$nav['prev']] ?? null;
    }

    if (!empty($nav['next'])) {
        $nextItem = $map[$nav['next']] ?? null;
    }

    $seriesLabel = htmlspecialchars((string)($nav['series_label'] ?? ''), ENT_QUOTES, 'UTF-8');
    $seriesUrl = htmlspecialchars((string)($nav['series_url'] ?? './'), ENT_QUOTES, 'UTF-8');

    $html .= "<li class='subnav-item subnav-left'>{$makeItem($prevItem)}</li>";
    $html .= "<li class='subnav-item subnav-center'><a class='subnav-link subnav-series' href='{$seriesUrl}'>{$seriesLabel}</a></li>";
    $html .= "<li class='subnav-item subnav-right'>{$makeItem($nextItem)}</li>";

    return $html;
}

/* =========================
 * TEMPLATE
 *======================== */

function renderTemplate(string $file, array $vars = []): string
{
    $path = __DIR__ . '/template/' . $file;

    if (!is_file($path)) {
        throw new RuntimeException("Template not found: {$file}");
    }

    $html = (string)file_get_contents($path);

    $defaults = [
        'PageTitle' => '',
        'SectionTitle' => '',
        'Breadcrumbs' => '',
        'Pagination' => '',
        'SearchQuery' => '',
        'Menu' => '',
        'ContentsList' => '',
        'MovieURL' => '',
        'ThumbnailURL' => '',
        'Episode' => '',
        'SubNav' => '',
        'SeriesCount' => '',
        'SeriesResults' => '',
        'SeriesPagination' => '',
        'TitleCount' => '',
        'TitleResults' => '',
        'TitlePagination' => '',
        'EmptyState' => '',
    ];

    $vars = array_merge($defaults, $vars);

    // 検索語やファイル名が入るため、ここで必ずエスケープする
    $vars['PageTitle'] = htmlspecialchars((string)$vars['PageTitle'], ENT_QUOTES, 'UTF-8');

    return preg_replace_callback(
        '/{{\s*(\w+)\s*}}/',
        static fn($m) => (string)($vars[$m[1]] ?? ''),
        $html
    );
}

/* =========================
 * PATH
 *======================== */

function toWebPath(string $path): string
{
    if ($path === '') return '';

    $path = str_replace('\\', '/', $path);

    /*
     * このフォルダの中なら相対URLにする
     * (DOCUMENT_ROOT がシンボリックリンクや Alias だと前方一致しないため)
     */
    $base = str_replace('\\', '/', __DIR__) . '/';

    if (str_starts_with($path, $base)) {
        return implode('/', array_map('rawurlencode', explode('/', substr($path, strlen($base)))));
    }

    $docRoot = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT'] ?? ''), '/');

    if ($docRoot !== '' && str_starts_with($path, $docRoot . '/')) {
        $path = substr($path, strlen($docRoot));
    }

    return implode('/', array_map('rawurlencode', explode('/', $path)));
}

/* =========================
 * REDIRECT
 *======================== */

function redirectHome(): never
{
    header('Location: ./', true, 302);
    exit;
}
