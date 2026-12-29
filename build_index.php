<?php
declare(strict_types=1);

/*
 * Videos/ を走査して index.json とサムネイルを作る（コマンドライン専用）
 *
 *   php build_index.php
 */

/* =====================================================
 * LONG RUN SAFE
 * ===================================================== */

@set_time_limit(0);

if (function_exists('ini_set')) {
    @ini_set('memory_limit', '-1');
}

/*
 * build_index.php はCLI実行前提
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run from CLI only.\n");
}

/* =====================================================
 * ENV
 * ===================================================== */

chdir(__DIR__);

/* =====================================================
 * CONFIG
 * ===================================================== */

$CONFIG = array_replace(
    require __DIR__ . '/config.default.php',
    is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : []
);

date_default_timezone_set((string)$CONFIG['timezone']);

$VIDEO_DIR = __DIR__ . '/Videos';
$THUMB_DIR = __DIR__ . '/thumbnails';
$META_CACHE_DIR = __DIR__ . '/meta_cache';
$OUTPUT    = __DIR__ . '/index.json';

$LOCK_FILE = __DIR__ . '/build.lock';

$FFMPEG  = (string)$CONFIG['ffmpeg'];
$FFPROBE = (string)$CONFIG['ffprobe'];

$EXTS = $CONFIG['extensions'];

/* =====================================================
 * INIT
 * ===================================================== */

if (!is_dir($VIDEO_DIR)) {
    fwrite(STDERR, "ERROR: Videos directory not found.\n");
    exit(1);
}

/*
 * コマンドが無いまま進むと、動画が1本も載らない index.json になるため先に確かめる
 */
foreach (['ffmpeg' => $FFMPEG, 'ffprobe' => $FFPROBE] as $name => $command) {

    try {
        $found = runCommand([$command, '-version'])[0] === 0;
    } catch (RuntimeException) {
        $found = false;
    }

    if (!$found) {
        fwrite(STDERR, "ERROR: Cannot run {$name} ({$command}). Set '{$name}' in config.php.\n");
        exit(1);
    }
}

if (!is_dir($THUMB_DIR)) {
    mkdir($THUMB_DIR, 0755, true);
}

if (!is_dir($META_CACHE_DIR)) {
    mkdir($META_CACHE_DIR, 0755, true);
}

/* =====================================================
 * LOCK
 * ===================================================== */

$lockFp = fopen($LOCK_FILE, 'c');

if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    exit("Already running.\n");
}

/*
 * ロックファイルは消さない
 * (消すと、直後に開いた別プロセスと二重起動になりうる)
 */
register_shutdown_function(function () use ($lockFp) {

    if (is_resource($lockFp)) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
});

/* =====================================================
 * START
 * ===================================================== */

$startTime = microtime(true);

echo "Loading old index...\n";

$oldIndex = loadOldIndex($OUTPUT);
$oldMap   = buildMap($oldIndex);

echo "Scanning videos...\n";

$files = scanVideos($VIDEO_DIR, $EXTS);

$total = count($files);

if ($total === 0) {
    exit("No video files found.\n");
}

echo "Found {$total} files.\n\n";

/* =====================================================
 * BUILD LOOP
 * ===================================================== */

$index = [];
$current = 0;

$countUnchanged = 0;
$countUpdated   = 0;
$countNew       = 0;
$countRemoved   = 0;
$countThumbNew  = 0;
$countThumbHit  = 0;
$countThumbFail = 0;
$countErrors    = 0;

$seen = [];

/*
 * id → file の持ち主表
 * 別フォルダに同じ動画のコピーがあると id が衝突するため、
 * 先に登録済みのファイルを優先し、後から来た方の id を変える
 */
$idOwner = [];

foreach ($files as $row) {
    $oldId = $oldMap[$row['file']]['id'] ?? null;

    if (is_string($oldId) && $oldId !== '' && !isset($idOwner[$oldId])) {
        $idOwner[$oldId] = $row['file'];
    }
}

foreach ($files as $row) {

    $current++;

    $file     = $row['file'];
    $category = $row['category'];

    $seen[$file] = true;

    showProgress($current, $total, $file);

    try {

        /*
         * JSONに書けない名前が1つでもあると全体の出力に失敗するため除外
         */
        if (preg_match('//u', $file) !== 1) {
            throw new RuntimeException('File name is not valid UTF-8');
        }

        $mtime = filemtime($file);
        $size  = filesize($file);

        if ($mtime === false || $size === false) {
            throw new RuntimeException('Cannot stat file');
        }

        /*
         * サムネイルが無い場合・idが重複している場合は作り直す
         */
        if (
            isset($oldMap[$file]) &&
            ($oldMap[$file]['mtime'] ?? null) === $mtime &&
            ($oldMap[$file]['size'] ?? null) === $size &&
            !empty($oldMap[$file]['thumb']) &&
            is_file($oldMap[$file]['thumb']) &&
            ($idOwner[$oldMap[$file]['id'] ?? ''] ?? null) === $file
        ) {
            $index[] = $oldMap[$file];
            $countUnchanged++;
            continue;
        }

        $isUpdate = isset($oldMap[$file]);

        $id = sha1(
            $size . '|' .
            $mtime . '|' .
            basename($file)
        );

        if (($idOwner[$id] ?? $file) !== $file) {
            $id = sha1($id . '|' . $file);
        }

        $idOwner[$id] = $file;

        $title = cleanTitle(
            pathinfo($file, PATHINFO_FILENAME)
        );

        // "1080p.mp4" のように全部消えてしまう名前は元のまま使う
        if ($title === '') {
            $title = pathinfo($file, PATHINFO_FILENAME);
        }

        $series = detectSeries(
            $file,
            $title,
            $category
        );

        if ($series === $category) {
            $series = $title;
        }

        $meta = getVideoMeta($file);

        $thumbInfo = generateThumbnail(
            $file,
            $id,
            $THUMB_DIR,
            $meta
        );

        if ($thumbInfo['status'] === 'new') {
            $countThumbNew++;
        } elseif ($thumbInfo['status'] === 'cache') {
            $countThumbHit++;
        } else {
            $countThumbFail++;
        }

        $index[] = [
            'id'         => $id,
            'file'       => $file,
            'thumb'      => $thumbInfo['path'],
            'title'      => $title,
            'series'     => $series,
            'category'   => $category,
            'ext'        => strtolower(pathinfo($file, PATHINFO_EXTENSION)),
            'mtime'      => $mtime,
            'size'       => $size,

            'created_at' => $meta['creation_time'],
            'duration'   => $meta['duration'],
            'width'      => $meta['width'],
            'height'     => $meta['height'],
            'sar'        => $meta['sar'],
            'dar'        => $meta['dar']
        ];

        if ($isUpdate) {
            $countUpdated++;
        } else {
            $countNew++;
        }

    } catch (Throwable $e) {

        $countErrors++;

        error_log("[ERROR] {$file} : " . $e->getMessage());
    }
}

/* =====================================================
 * SORT
 * ===================================================== */

// 自然順（第2話 → 第10話）。前後ナビの並びにもなる
usort(
    $index,
    fn($a, $b) =>
    strnatcasecmp($a['file'], $b['file']) ?: strcmp($a['file'], $b['file'])
);

/* =====================================================
 * SAVE
 * ===================================================== */

echo "\nWriting JSON...\n";

$tmp = $OUTPUT . '.tmp';

$json = json_encode(
    $index,
    JSON_UNESCAPED_UNICODE |
    JSON_PRETTY_PRINT |
    JSON_UNESCAPED_SLASHES
);

/*
 * 書き込みに失敗したら、今ある index.json には触らない
 */
if (
    $json === false ||
    file_put_contents($tmp, $json) !== strlen($json) ||
    !rename($tmp, $OUTPUT)
) {
    @unlink($tmp);
    fwrite(STDERR, "ERROR: Failed to write {$OUTPUT} " . json_last_error_msg() . "\n");
    exit(1);
}

/* =====================================================
 * CLEAN THUMBNAILS + META CACHE
 * 新しい index の保存後に、どこからも使われていない物だけ消す
 * ===================================================== */

$usedThumbs = array_fill_keys(array_column($index, 'thumb'), true);

foreach ($oldMap as $oldFile => $oldItem) {

    $oldThumb = (string)($oldItem['thumb'] ?? '');

    if (
        $oldThumb !== '' &&
        !isset($usedThumbs[$oldThumb]) &&
        dirname($oldThumb) === $THUMB_DIR &&
        is_file($oldThumb)
    ) {
        @unlink($oldThumb);
    }

    if (!isset($seen[$oldFile])) {

        $countRemoved++;

        $metaCacheFile =
        $META_CACHE_DIR . '/' . sha1((string)$oldFile) . '.json';

        if (file_exists($metaCacheFile)) {
            @unlink($metaCacheFile);
        }
    }
}

/* =====================================================
 * REPORT
 * ===================================================== */

$elapsed = round(microtime(true) - $startTime, 2);

echo "\nDONE\n";
echo "-------------------------------------------------\n";
echo "Total scanned     : {$total}\n";
echo "Unchanged         : {$countUnchanged}\n";
echo "Updated           : {$countUpdated}\n";
echo "New               : {$countNew}\n";
echo "Removed           : {$countRemoved}\n";
echo "Thumb new         : {$countThumbNew}\n";
echo "Thumb cached      : {$countThumbHit}\n";
echo "Thumb failed      : {$countThumbFail}\n";
echo "Errors            : {$countErrors}\n";
echo "Output            : {$OUTPUT}\n";
echo "Time              : {$elapsed} sec\n";
echo "-------------------------------------------------\n";

/* =====================================================
 * FUNCTIONS
 * ===================================================== */

function loadOldIndex(string $file): array
{
    if (!file_exists($file)) {
        return [];
    }

    $data = json_decode((string)file_get_contents($file), true);

    return is_array($data) ? $data : [];
}

function buildMap(array $items): array
{
    $map = [];

    foreach ($items as $i) {

        if (!empty($i['file'])) {
            $map[$i['file']] = $i;
        }
    }

    return $map;
}

function scanVideos(string $dir, array $exts): array
{
    $out = [];

    /*
     * glob() はパスに [ ] が含まれると一致しないため使わない
     */
    foreach (scandir($dir) ?: [] as $category) {

        $cat = $dir . '/' . $category;

        if ($category[0] === '.' || !is_dir($cat)) {
            continue;
        }

        if (!is_readable($cat)) {
            error_log("[ERROR] Cannot read directory: {$cat}");
            continue;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $cat,
                FilesystemIterator::SKIP_DOTS |
                FilesystemIterator::FOLLOW_SYMLINKS
            ),
            RecursiveIteratorIterator::LEAVES_ONLY,
            // 読めないサブフォルダがあっても全体を止めない
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        foreach ($it as $file) {

            if (!$file->isFile()) {
                continue;
            }

            $ext = strtolower($file->getExtension());

            if (!in_array($ext, $exts, true)) {
                continue;
            }

            $out[] = [
                'file'     => $file->getPathname(),
                'category' => $category
            ];
        }
    }

    return $out;
}

function cleanTitle(string $t): string
{
    $rm = [
        '1080p',
        '720p',
        '480p',
        'BluRay',
        'WEBRip',
        'WEB-DL',
        'x264',
        'x265',
        'h264',
        'h265'
    ];

    foreach ($rm as $r) {

        $t = preg_replace(
            '/\\b' . preg_quote($r, '/') . '\\b/i',
            '',
            $t
        );
    }

    return trim(
        preg_replace('/\s+/u', ' ', $t)
    );
}

function detectSeries(
    string $file,
    string $title,
    string $category
): string {

    if (
        preg_match(
            '/^(.+?)[\s\.\-_]*(S\d{1,2}E\d{1,2})/i',
            $title,
            $m
        )
    ) {
        return trim($m[1]);
    }

    global $VIDEO_DIR;

    /*
     * Videos からの相対パスで見る
     * (設置先の途中にも "Videos" があると取り違えるため)
     * カテゴリ/シリーズ/.../ファイル
     */
    $parts = explode(
        '/',
        str_replace('\\', '/', substr($file, strlen($VIDEO_DIR) + 1))
    );

    if (isset($parts[2])) {
        return $parts[1];
    }

    return $title;
}

/* =====================================================
 * META
 * ===================================================== */

/*
 * 外部コマンド実行
 * stderr を一時ファイルに受けるのは、両方パイプにして順番に読むと
 * 片方のバッファが埋まった時点で互いに待ち続けて止まるため
 */
function runCommand(array $cmd): array
{
    $errFp = tmpfile();

    if ($errFp === false) {
        throw new RuntimeException('Cannot create temporary file');
    }

    // 失敗は戻り値で見るので警告は出さない
    $p = @proc_open(
        $cmd,
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => $errFp
        ],
        $pipes
    );

    if (!is_resource($p)) {
        fclose($errFp);
        throw new RuntimeException("Cannot run {$cmd[0]}");
    }

    fclose($pipes[0]);

    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    $code = proc_close($p);

    rewind($errFp);
    $err = (string)stream_get_contents($errFp);
    fclose($errFp);

    return [$code, $out, $err];
}

function getVideoMeta(string $file): array
{
    global $FFPROBE, $META_CACHE_DIR;

    $id = sha1($file);

    $cache = $META_CACHE_DIR . '/' . $id . '.json';

    $mtime = filemtime($file);
    $size  = filesize($file);

    /*
     * 同じパスで中身が差し替わった場合は読み直す
     */
    if (file_exists($cache)) {

        $cached = json_decode((string)file_get_contents($cache), true);

        if (
            is_array($cached) &&
            isset($cached['meta']) &&
            ($cached['mtime'] ?? null) === $mtime &&
            ($cached['size'] ?? null) === $size
        ) {
            return $cached['meta'];
        }
    }

    $cmd = [
        $FFPROBE,
        '-v', 'error',
        '-select_streams', 'v:0',
        '-show_entries',
        'stream=width,height,sample_aspect_ratio,display_aspect_ratio:format=duration,creation_time:stream_tags=creation_time',
        '-of', 'json',
        $file
    ];

    [$code, $json, $err] = runCommand($cmd);

    if ($code !== 0) {
        error_log("[FFPROBE ERROR] {$file}\n" . $err);
    }

    $data = json_decode($json, true);

    $s = $data['streams'][0] ?? [];
    $f = $data['format'] ?? [];

    $rawTime =
    $f['tags']['creation_time']
    ?? $s['tags']['creation_time']
    ?? null;

    $created = $rawTime
    ? strtotime((string)$rawTime)
    : false;

    if (!$created || $created < 946684800) {
        $created = $mtime;
    }

    $meta = [
        'width'    => (int)($s['width'] ?? 0),
        'height'   => (int)($s['height'] ?? 0),
        'sar'      => $s['sample_aspect_ratio'] ?? '1:1',
        'dar'      => $s['display_aspect_ratio'] ?? null,
        'duration' => (float)($f['duration'] ?? 0),
        'creation_time' => $created,
    ];

    // 失敗した結果は残さない（次回また試す）
    if ($code === 0 && $meta['width'] > 0) {
        file_put_contents($cache, json_encode([
            'mtime' => $mtime,
            'size'  => $size,
            'meta'  => $meta,
        ]));
    }

    return $meta;
}

/* =====================================================
 * THUMBNAIL
 * ===================================================== */

function generateThumbnail(
    string $file,
    string $id,
    string $dir,
    array $meta
): array {

    global $FFMPEG;

    $thumb = $dir . '/' . $id . '.webp';

    if (
        file_exists($thumb) &&
        filemtime($thumb) >= filemtime($file)
    ) {
        return [
            'path'   => $thumb,
            'status' => 'cache'
        ];
    }

    $seek =
    $meta['duration'] > 0
    ? $meta['duration'] * 0.3
    : 1;

    $vf = 'scale=iw*sar:ih,scale=1280:-2,thumbnail=100';

    $cmd = [
        $FFMPEG,
        '-v', 'error',
        '-nostdin',
        '-y',
        '-ss', sprintf('%.3F', $seek),
        '-i', $file,
        '-vf', $vf,
        '-frames:v', '1',
        '-c:v', 'libwebp',
        '-q:v', '75',
        '-compression_level', '6',
        $thumb
    ];

    [$code, , $err] = runCommand($cmd);

    if ($code !== 0) {
        error_log("[FFMPEG ERROR] {$file}\n" . $err);
    }

    return ($code === 0 && file_exists($thumb))
    ? [
        'path'   => $thumb,
        'status' => 'new'
    ]
    : [
        'path'   => '',
        'status' => 'fail'
    ];
}

/* =====================================================
 * TERMINAL
 * ===================================================== */

function isInteractiveTerminal(): bool
{
    /*
     * CLI以外はTTY扱いしない
     */
    if (PHP_SAPI !== 'cli' || !defined('STDOUT')) {
        return false;
    }

    /*
     * PHP 7.2+
     * Windows対応
     */
    if (function_exists('stream_isatty')) {
        return @stream_isatty(STDOUT);
    }

    /*
     * Linux/macOS fallback
     */
    if (function_exists('posix_isatty')) {
        return @posix_isatty(STDOUT);
    }

    return false;
}

/* =====================================================
 * PROGRESS
 * ===================================================== */

function showProgress(
    int $c,
    int $t,
    string $f
): void {

    static $interactive = null;

    if ($interactive === null) {
        $interactive = isInteractiveTerminal();
    }

    $p = (int)(($c / $t) * 100);

    /*
     * 非TTY:
     * cron/systemd/docker/IIS等
     */
    if (!$interactive) {

        static $lastPercent = -1;

        if ($p !== $lastPercent) {

            $lastPercent = $p;

            echo sprintf(
                "[%3d%%] %s%s",
                $p,
                basename($f),
                PHP_EOL
            );
        }

        return;
    }

    /*
     * TTYのみANSI progress
     */
    $w = 30;

    $filled = (int)(($p / 100) * $w);

    printf(
        "\r\x1B[2K[%s%s] %3d%% %s",
        str_repeat('█', $filled),
        str_repeat('░', $w - $filled),
        $p,
        basename($f)
    );

    if ($c >= $t) {
        echo PHP_EOL;
    }
}
