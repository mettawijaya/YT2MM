<?php
declare(strict_types=1);

/**
 * Backend lokal untuk downloader YouTube (yt-dlp + ffmpeg).
 * Hanya untuk dipakai pribadi di komputer sendiri (XAMPP / localhost).
 */

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const MAX_AGE_SECONDS = 3600; // job lama (> 1 jam) dihapus otomatis

define('IS_WIN', stripos(PHP_OS, 'WIN') === 0);
define('BIN_DIR', p(__DIR__ . '/bin'));
define('DL_DIR', p(__DIR__ . '/downloads'));
define('YTDLP', BIN_DIR . DIRECTORY_SEPARATOR . (IS_WIN ? 'yt-dlp.exe' : 'yt-dlp'));
define('FFMPEG_LOCAL', BIN_DIR . DIRECTORY_SEPARATOR . (IS_WIN ? 'ffmpeg.exe' : 'ffmpeg'));

/* ---------- Utilitas ---------- */

function p(string $path): string
{
    return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
}

function out(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(int $code, string $message): void
{
    out(['error' => $message], $code);
}

/** Jalankan perintah tanpa shell, kembalikan [exit_code, stdout, stderr]. */
function run_capture(array $cmd, int $timeout = 60): array
{
    $outFile = tempnam(sys_get_temp_dir(), 'ytdo');
    $errFile = tempnam(sys_get_temp_dir(), 'ytde');
    $proc = @proc_open($cmd, [1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']], $pipes);
    if (!is_resource($proc)) {
        @unlink($outFile);
        @unlink($errFile);
        return [-1, '', 'Gagal menjalankan program.'];
    }
    $start = time();
    $exit = -1;
    while (true) {
        $st = proc_get_status($proc);
        if (!$st['running']) {
            $exit = $st['exitcode'];
            break;
        }
        if (time() - $start > $timeout) {
            proc_terminate($proc);
            $exit = -2;
            break;
        }
        usleep(100000);
    }
    proc_close($proc);
    $o = (string) @file_get_contents($outFile);
    $e = (string) @file_get_contents($errFile);
    @unlink($outFile);
    @unlink($errFile);
    if ($exit === -2) {
        $e = 'Waktu habis saat menunggu yt-dlp.';
    }
    return [$exit, $o, $e];
}

function last_error(string $stderr): string
{
    if (preg_match_all('/^ERROR:\s*(.+)$/m', $stderr, $m) && $m[1]) {
        return trim((string) end($m[1]));
    }
    $stderr = trim($stderr);
    return $stderr !== '' ? mb_substr($stderr, -300) : 'yt-dlp gagal tanpa pesan error.';
}

function require_ytdlp(): void
{
    if (!is_file(YTDLP)) {
        fail(500, 'yt-dlp tidak ditemukan. Letakkan ' . basename(YTDLP) . ' di folder bin/.');
    }
}

/** Ubah berbagai bentuk link YouTube menjadi URL baku, atau null jika tidak valid. */
function canonical_url(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (!preg_match('~^https?://~i', $raw)) {
        $raw = 'https://' . $raw;
    }
    $parts = parse_url($raw);
    if (!$parts || empty($parts['host'])) {
        return null;
    }
    $host = preg_replace('/^(www\.|m\.|music\.)/', '', strtolower($parts['host']));
    $path = $parts['path'] ?? '';
    $id = null;

    if ($host === 'youtu.be') {
        $id = explode('/', trim($path, '/'))[0];
    } elseif ($host === 'youtube.com') {
        if ($path === '/watch') {
            parse_str($parts['query'] ?? '', $q);
            $id = $q['v'] ?? null;
        } elseif (preg_match('~^/(?:shorts|embed|live|v)/([^/?]+)~', $path, $m)) {
            $id = $m[1];
        }
    }
    if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) {
        return null;
    }
    return 'https://www.youtube.com/watch?v=' . $id;
}

function sanitize_title(string $t): string
{
    $t = preg_replace('/[\x00-\x1f\x7f<>:"\/\\\\|?*]+/u', ' ', $t) ?? '';
    $t = trim(preg_replace('/\s+/u', ' ', $t) ?? '');
    $t = trim(mb_substr($t, 0, 120), " .");
    return $t !== '' ? $t : 'video';
}

function job_dir(?string $id): ?string
{
    if (!is_string($id) || !preg_match('/^[a-f0-9]{16}$/', $id)) {
        return null;
    }
    $dir = DL_DIR . DIRECTORY_SEPARATOR . $id;
    return is_dir($dir) ? $dir : null;
}

function rrmdir(string $dir): void
{
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $f;
        is_dir($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

function cleanup_old_jobs(): void
{
    foreach (glob(DL_DIR . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (!preg_match('/^[a-f0-9]{16}$/', basename($dir))) {
            continue;
        }
        $log = $dir . DIRECTORY_SEPARATOR . 'log.txt';
        $mtime = is_file($log) ? (int) filemtime($log) : (int) filemtime($dir);
        if (time() - $mtime > MAX_AGE_SECONDS) {
            rrmdir($dir);
        }
    }
}

function find_output(string $dir): ?string
{
    foreach (scandir($dir) ?: [] as $f) {
        if (preg_match('/^file\.(mp4|mp3|m4a|webm|mkv|opus|ogg)$/', $f)) {
            return $dir . DIRECTORY_SEPARATOR . $f;
        }
    }
    return null;
}

/** Baca log yt-dlp dan simpulkan status pekerjaan. */
function job_state(string $dir): array
{
    $log = (string) @file_get_contents($dir . DIRECTORY_SEPARATOR . 'log.txt');
    $meta = json_decode((string) @file_get_contents($dir . DIRECTORY_SEPARATOR . 'meta.json'), true) ?: [];

    if (str_contains($log, '__DONE__')) {
        return ['state' => 'done', 'percent' => 100];
    }
    if (str_contains($log, '__ERROR__')) {
        return ['state' => 'error', 'error' => last_error($log)];
    }

    $parts = 1;
    if (preg_match('/Downloading \d+ format\(s\): ([^\r\n]+)/', $log, $m)) {
        $parts = substr_count($m[1], '+') + 1;
    }
    $index = max(1, preg_match_all('/\[download\] Destination:/', $log));
    $pct = 0.0;
    if (preg_match_all('/\[download\]\s+([\d.]+)%/', $log, $m) && $m[1]) {
        $pct = (float) end($m[1]);
    }

    $converting = (bool) preg_match('/\[(Merger|ExtractAudio|VideoConvertor|FixupM4a|Fixup\w*)\]/', $log);
    $overall = (min($index, $parts) - 1 + $pct / 100) / $parts * 100;

    return [
        'state' => $converting ? 'converting' : 'downloading',
        'percent' => $converting ? 99 : min(99, round($overall, 1)),
        'type' => $meta['type'] ?? 'video',
    ];
}

/** Kutip argumen untuk skrip batch (Windows) atau sh (lainnya). */
function q(string $arg): string
{
    if (IS_WIN) {
        return '"' . str_replace(['"', '%'], ['', '%%'], $arg) . '"';
    }
    return escapeshellarg($arg);
}

/** Jalankan skrip di latar belakang agar PHP tidak menunggu. */
function launch_background(string $dir, string $commandLine, string $log): void
{
    if (IS_WIN) {
        $bat = $dir . DIRECTORY_SEPARATOR . 'job.bat';
        $script = "@echo off\r\nchcp 65001 >nul\r\n"
            . $commandLine . "\r\n"
            . 'if errorlevel 1 (echo __ERROR__>> ' . q($log) . ') else (echo __DONE__>> ' . q($log) . ")\r\n";
        file_put_contents($bat, $script);
        pclose(popen('start "" /B ' . q($bat), 'r'));
    } else {
        $sh = $dir . DIRECTORY_SEPARATOR . 'job.sh';
        $script = "#!/bin/sh\n" . $commandLine . "\n"
            . 'if [ $? -eq 0 ]; then echo __DONE__ >> ' . q($log) . '; else echo __ERROR__ >> ' . q($log) . "; fi\n";
        file_put_contents($sh, $script);
        exec('sh ' . q($sh) . ' > /dev/null 2>&1 &');
    }
}

/* ---------- Pengaman: hanya localhost ---------- */

$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($ip, ['127.0.0.1', '::1'], true)) {
    fail(403, 'Hanya bisa diakses dari komputer ini.');
}
$host = strtolower((string) preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
if (!in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
    fail(403, 'Host tidak diizinkan. Buka lewat http://localhost/.');
}

$action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');

// Unduhan file lewat tautan biasa; aksi lain wajib membawa header khusus (anti-CSRF).
if ($action !== 'file' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'ytdl') {
    fail(400, 'Permintaan tidak valid.');
}

if (!is_dir(DL_DIR)) {
    @mkdir(DL_DIR, 0775, true);
}

/* ---------- Aksi ---------- */

switch ($action) {
    case 'ping': {
        $res = ['ytdlp' => is_file(YTDLP), 'ytdlp_version' => null, 'ffmpeg' => false];
        if ($res['ytdlp']) {
            [$c, $o] = run_capture([YTDLP, '--version'], 20);
            $res['ytdlp_version'] = $c === 0 ? trim($o) : null;
        }
        if (is_file(FFMPEG_LOCAL)) {
            $res['ffmpeg'] = true;
        } else {
            $res['ffmpeg'] = run_capture(['ffmpeg', '-version'], 10)[0] === 0;
        }
        out($res);
    }

    case 'update': {
        require_ytdlp();
        set_time_limit(120);
        [$c, $o, $e] = run_capture([YTDLP, '-U'], 100);
        out(['ok' => $c === 0, 'message' => trim($o . "\n" . $e)]);
    }

    case 'info': {
        set_time_limit(90);
        $url = canonical_url((string) ($_POST['url'] ?? ''));
        if (!$url) {
            fail(400, 'Link YouTube tidak valid. Contoh: https://www.youtube.com/watch?v=...');
        }
        require_ytdlp();
        [$c, $o, $e] = run_capture(
            [YTDLP, '--dump-single-json', '--no-playlist', '--no-warnings', '--encoding', 'utf-8', $url],
            60
        );
        if ($c !== 0) {
            fail(502, last_error($e));
        }
        $j = json_decode($o, true);
        if (!is_array($j)) {
            fail(502, 'Respons yt-dlp tidak bisa dibaca.');
        }
        $heights = [];
        foreach ($j['formats'] ?? [] as $f) {
            if (!empty($f['height']) && ($f['vcodec'] ?? 'none') !== 'none') {
                $heights[(int) $f['height']] = true;
            }
        }
        $heights = array_keys($heights);
        rsort($heights);
        $thumb = (string) ($j['thumbnail'] ?? '');
        out([
            'url' => $url,
            'title' => (string) ($j['title'] ?? 'Tanpa judul'),
            'uploader' => (string) ($j['uploader'] ?? $j['channel'] ?? ''),
            'duration' => (int) ($j['duration'] ?? 0),
            'thumbnail' => preg_match('~^https://~', $thumb) ? $thumb : '',
            'heights' => $heights,
        ]);
    }

    case 'start': {
        $url = canonical_url((string) ($_POST['url'] ?? ''));
        if (!$url) {
            fail(400, 'Link YouTube tidak valid.');
        }
        require_ytdlp();
        cleanup_old_jobs();

        $type = ($_POST['type'] ?? '') === 'audio' ? 'audio' : 'video';
        $quality = (string) ($_POST['quality'] ?? 'best');
        if (!in_array($quality, ['best', '2160', '1440', '1080', '720', '480', '360'], true)) {
            $quality = 'best';
        }
        $afmt = ($_POST['audio_format'] ?? '') === 'm4a' ? 'm4a' : 'mp3';

        $id = bin2hex(random_bytes(8));
        $dir = DL_DIR . DIRECTORY_SEPARATOR . $id;
        if (!@mkdir($dir, 0775, true)) {
            fail(500, 'Tidak bisa membuat folder kerja di downloads/.');
        }
        $log = $dir . DIRECTORY_SEPARATOR . 'log.txt';
        file_put_contents($log, '');
        file_put_contents(
            $dir . DIRECTORY_SEPARATOR . 'meta.json',
            json_encode(['title' => sanitize_title((string) ($_POST['title'] ?? '')), 'type' => $type], JSON_UNESCAPED_UNICODE)
        );

        $args = ['--no-playlist', '--no-warnings', '--newline', '--progress', '--encoding', 'utf-8',
            '--no-mtime', '--concurrent-fragments', '4'];
        if (is_file(FFMPEG_LOCAL)) {
            array_push($args, '--ffmpeg-location', BIN_DIR);
        }
        if ($type === 'audio') {
            if ($afmt === 'm4a') {
                array_push($args, '-f', 'bestaudio[ext=m4a]/bestaudio/best', '-x', '--audio-format', 'm4a');
            } else {
                array_push($args, '-f', 'bestaudio/best', '-x', '--audio-format', 'mp3', '--audio-quality', '0');
            }
        } else {
            $h = $quality === 'best' ? '' : '[height<=' . $quality . ']';
            array_push(
                $args,
                '-f', 'bv*' . $h . '+ba/b' . $h,
                '-S', 'vcodec:h264,res,acodec:m4a',
                '--merge-output-format', 'mp4'
            );
        }
        array_push($args, '-o', $dir . DIRECTORY_SEPARATOR . 'file.%(ext)s', $url);

        $cmd = q(YTDLP) . ' ' . implode(' ', array_map('q', $args)) . ' > ' . q($log) . ' 2>&1';
        launch_background($dir, $cmd, $log);
        out(['job' => $id]);
    }

    case 'status': {
        $dir = job_dir($_GET['job'] ?? null);
        if (!$dir) {
            fail(404, 'Pekerjaan tidak ditemukan (mungkin sudah dibersihkan).');
        }
        $st = job_state($dir);
        if ($st['state'] === 'done') {
            $file = find_output($dir);
            if (!$file) {
                fail(500, 'Unduhan selesai tetapi file hasil tidak ditemukan.');
            }
            $meta = json_decode((string) @file_get_contents($dir . DIRECTORY_SEPARATOR . 'meta.json'), true) ?: [];
            $st['filename'] = ($meta['title'] ?? 'video') . '.' . pathinfo($file, PATHINFO_EXTENSION);
            $st['size'] = filesize($file);
        }
        out($st);
    }

    case 'file': {
        $dir = job_dir($_GET['job'] ?? null);
        if (!$dir || job_state($dir)['state'] !== 'done' || !($file = find_output($dir))) {
            fail(404, 'File tidak tersedia.');
        }
        $meta = json_decode((string) @file_get_contents($dir . DIRECTORY_SEPARATOR . 'meta.json'), true) ?: [];
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $types = ['mp4' => 'video/mp4', 'mkv' => 'video/x-matroska', 'webm' => 'video/webm',
            'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'opus' => 'audio/ogg', 'ogg' => 'audio/ogg'];
        $name = ($meta['title'] ?? 'video') . '.' . $ext;
        $ascii = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $name);

        header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
        header('Content-Length: ' . filesize($file));
        header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        readfile($file);
        exit;
    }

    default:
        fail(400, 'Aksi tidak dikenal.');
}
