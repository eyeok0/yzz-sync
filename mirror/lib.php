<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

if (getenv('YZZ_DEBUG') === '1') {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
}
header_remove('X-Powered-By');

if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool
    {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}

define('APP_ROOT', __DIR__);
define('DATA_DIR', APP_ROOT . '/data');
define('FILES_DIR', APP_ROOT . '/files');
define('DB_FILE', DATA_DIR . '/db.json');
define('AUTH_FILE', DATA_DIR . '/auth.json');
define('LOCK_FILE', DATA_DIR . '/.lock');
define('UPLOAD_DIR', DATA_DIR . '/uploads');

/* ------------------------------------------------------------------ */
/* 会话与鉴权                                                          */
/* ------------------------------------------------------------------ */

function app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('yzzdisk');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => $https,
    ]);
    session_start();
}

function mirror_readonly(): bool
{
    return defined('MIRROR_READONLY') && MIRROR_READONLY;
}

function is_admin(): bool
{
    if (mirror_readonly()) {
        return false;
    }
    app_session();
    return !empty($_SESSION['admin']);
}

function admin_hash(): string
{
    if (is_file(AUTH_FILE)) {
        $raw = @file_get_contents(AUTH_FILE);
        $data = json_decode((string) $raw, true);
        if (is_array($data) && !empty($data['hash']) && is_string($data['hash'])) {
            return $data['hash'];
        }
    }
    return ADMIN_PASSWORD_HASH;
}

function admin_login(string $password): bool
{
    app_session();

    $until = (int) ($_SESSION['login_block_until'] ?? 0);
    if ($until > time()) {
        return false;
    }

    if ($password !== '' && password_verify($password, admin_hash())) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        $_SESSION['login_fails'] = 0;
        $_SESSION['login_block_until'] = 0;
        unset($_SESSION['csrf']);
        return true;
    }

    $fails = (int) ($_SESSION['login_fails'] ?? 0) + 1;
    $_SESSION['login_fails'] = $fails;
    if ($fails >= 8) {
        $_SESSION['login_block_until'] = time() + 600;
    }
    usleep(400000);
    return false;
}

function csrf_token(): string
{
    app_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_check(): bool
{
    app_session();
    $token = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($token) && $token !== '' && !empty($_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], $token);
}

/* ------------------------------------------------------------------ */
/* 数据存储                                                            */
/* ------------------------------------------------------------------ */

function ensure_dirs(): void
{
    foreach ([DATA_DIR, FILES_DIR, UPLOAD_DIR] as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }
    if (!is_file(DB_FILE)) {
        db_save(['id' => 'root', 'type' => 'dir', 'name' => '', 'ctime' => time(), 'children' => []]);
    }
}

function db_load(): array
{
    ensure_dirs();
    $raw = @file_get_contents(DB_FILE);
    $db = json_decode((string) $raw, true);
    if (!is_array($db) || ($db['type'] ?? '') !== 'dir' || !isset($db['children'])) {
        $db = ['id' => 'root', 'type' => 'dir', 'name' => '', 'ctime' => time(), 'children' => []];
    }
    if (!isset($db['notes']) || !is_array($db['notes'])) {
        $db['notes'] = [];
    }
    if (!isset($db['links']) || !is_array($db['links'])) {
        $db['links'] = [];
    }
    return $db;
}

function db_save(array $db): void
{
    $json = json_encode(
        $db,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
    );
    $tmp = DB_FILE . '.tmp';
    file_put_contents($tmp, (string) $json, LOCK_EX);
    if (function_exists('chmod')) {
        try { @chmod($tmp, 0664); } catch (\Throwable $e) { /* chmod disabled on shared hosting */ }
    }
    rename($tmp, DB_FILE);
}

/**
 * 在排他锁内读取、修改并保存数据库。
 */
function db_mutate(callable $fn)
{
    ensure_dirs();
    $lock = fopen(LOCK_FILE, 'c');
    if ($lock) {
        flock($lock, LOCK_EX);
    }
    try {
        $db = db_load();
        $result = $fn($db);
        db_save($db);
        return $result;
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function new_id(): string
{
    return bin2hex(random_bytes(8));
}

/* ------------------------------------------------------------------ */
/* 文件名与类型                                                        */
/* ------------------------------------------------------------------ */

function u_len(string $s): int
{
    return function_exists('mb_strlen') ? (int) mb_strlen($s, 'UTF-8') : strlen($s);
}

function u_sub(string $s, int $start, int $len): string
{
    return function_exists('mb_substr') ? mb_substr($s, $start, $len, 'UTF-8') : substr($s, $start, $len);
}

function u_lower(string $s): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

function clean_name(string $name, string $fallback = '未命名'): string
{
    $name = str_replace(["\0", "\r", "\n", "\t"], ' ', $name);
    $name = preg_replace('/[\/\\\\:*?"<>|]+/u', '_', $name) ?? $name;
    $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
    $name = trim($name, " .\t");
    if ($name === '' || $name === '.' || $name === '..') {
        $name = $fallback;
    }
    if (u_len($name) > 120) {
        $name = u_sub($name, 0, 120);
    }
    return $name;
}

function ext_of(string $name): string
{
    $base = basename($name);
    $pos = strrpos($base, '.');
    if ($pos === false || $pos === 0 || $pos === strlen($base) - 1) {
        return '';
    }
    return u_lower(substr($base, $pos + 1));
}

function storage_ext(string $name): string
{
    $ext = preg_replace('/[^a-z0-9]/', '', ext_of($name)) ?? '';
    return substr($ext, 0, 12);
}

function is_blocked_name(string $name): bool
{
    $lower = u_lower(trim($name));
    if (str_starts_with($lower, '.ht')) {
        return true;
    }
    $blocked = [
        'php', 'php2', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht',
        'phar', 'phps', 'cgi', 'fcgi', 'pl', 'py', 'rb', 'sh', 'bash', 'zsh',
        'exe', 'msi', 'bat', 'cmd', 'com', 'scr', 'vbs', 'js', 'jsp', 'asp',
        'aspx', 'htaccess', 'htpasswd', 'user.ini', 'ini', 'shtml', 'stm',
    ];
    return in_array(ext_of($lower), $blocked, true);
}

function file_kind(string $name): string
{
    $ext = ext_of($name);
    $map = [
        'image'   => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'ico', 'heic', 'avif', 'tif', 'tiff'],
        'video'   => ['mp4', 'mkv', 'mov', 'avi', 'wmv', 'flv', 'webm', 'm4v', 'ts', 'rmvb', 'mpg', 'mpeg', '3gp'],
        'audio'   => ['mp3', 'wav', 'flac', 'aac', 'ogg', 'm4a', 'wma', 'ape', 'opus'],
        'archive' => ['zip', 'rar', '7z', 'tar', 'gz', 'bz2', 'xz', 'iso', 'tgz', 'cab'],
        'pdf'     => ['pdf'],
        'doc'     => ['doc', 'docx', 'rtf', 'odt', 'pages', 'wps'],
        'sheet'   => ['xls', 'xlsx', 'csv', 'ods', 'numbers', 'et'],
        'slide'   => ['ppt', 'pptx', 'odp', 'key', 'dps'],
        'code'    => ['txt', 'md', 'json', 'xml', 'html', 'htm', 'css', 'php', 'py', 'js', 'ts', 'java', 'c', 'cpp', 'h', 'go', 'rs', 'sql', 'yml', 'yaml', 'log', 'conf', 'ini', 'sh', 'bat'],
        'apk'     => ['apk', 'ipa', 'exe', 'msi', 'dmg', 'deb', 'rpm'],
        'font'    => ['ttf', 'otf', 'woff', 'woff2'],
    ];
    foreach ($map as $kind => $list) {
        if (in_array($ext, $list, true)) {
            return $kind;
        }
    }
    return 'file';
}

function kind_label(string $kind): string
{
    return [
        'image' => '图片', 'video' => '视频', 'audio' => '音频', 'archive' => '压缩包',
        'pdf' => 'PDF', 'doc' => '文档', 'sheet' => '表格', 'slide' => '演示文稿',
        'code' => '文本', 'apk' => '安装包', 'font' => '字体', 'file' => '文件', 'dir' => '文件夹',
    ][$kind] ?? '文件';
}

/* ------------------------------------------------------------------ */
/* 目录树                                                              */
/* ------------------------------------------------------------------ */

function node_find(array $node, string $id): ?array
{
    if (($node['id'] ?? '') === $id) {
        return $node;
    }
    foreach (($node['children'] ?? []) as $child) {
        $found = node_find($child, $id);
        if ($found !== null) {
            return $found;
        }
    }
    return null;
}

/** 返回从根到目标节点的路径数组；未找到返回 null */
function node_path(array $root, string $id, array $trail = []): ?array
{
    $trail[] = $root;
    if (($root['id'] ?? '') === $id) {
        return $trail;
    }
    foreach (($root['children'] ?? []) as $child) {
        if (($child['type'] ?? '') !== 'dir') {
            continue;
        }
        $found = node_path($child, $id, $trail);
        if ($found !== null) {
            return $found;
        }
    }
    return null;
}

function tree_add(array &$node, string $parentId, array $child): bool
{
    if (($node['id'] ?? '') === $parentId && ($node['type'] ?? '') === 'dir') {
        $node['children'][] = $child;
        return true;
    }
    foreach ($node['children'] as $i => $c) {
        if (($c['type'] ?? '') === 'dir' && tree_add($node['children'][$i], $parentId, $child)) {
            return true;
        }
    }
    return false;
}

function tree_remove(array &$node, string $id): bool
{
    foreach ($node['children'] as $i => $child) {
        if (($child['id'] ?? '') === $id) {
            array_splice($node['children'], $i, 1);
            return true;
        }
        if (($child['type'] ?? '') === 'dir' && tree_remove($node['children'][$i], $id)) {
            return true;
        }
    }
    return false;
}

/** 在 $node 的子树中查找 $id，并对其执行 $fn（引用修改） */
function tree_update(array &$node, string $id, callable $fn): bool
{
    if (($node['id'] ?? '') === $id) {
        $fn($node);
        return true;
    }
    foreach ($node['children'] as $i => $child) {
        if (($child['id'] ?? '') === $id) {
            $fn($node['children'][$i]);
            return true;
        }
        if (($child['type'] ?? '') === 'dir' && tree_update($node['children'][$i], $id, $fn)) {
            return true;
        }
    }
    return false;
}

/** 收集子树中所有文件节点 */
function node_files(array $node): array
{
    $files = [];
    if (($node['type'] ?? '') === 'file') {
        return [$node];
    }
    foreach (($node['children'] ?? []) as $child) {
        $files = array_merge($files, node_files($child));
    }
    return $files;
}

function node_stats(array $node): array
{
    $count = 0;
    $bytes = 0;
    $dirs = 0;
    foreach (($node['children'] ?? []) as $child) {
        if (($child['type'] ?? '') === 'dir') {
            $dirs++;
            $sub = node_stats($child);
            $count += $sub['count'];
            $bytes += $sub['bytes'];
            $dirs += $sub['dirs'];
        } else {
            $count++;
            $bytes += (int) ($child['size'] ?? 0);
        }
    }
    return ['count' => $count, 'bytes' => $bytes, 'dirs' => $dirs];
}

/** 全局搜索，返回 [node, pathNames[]] 列表 */
function search_tree(array $node, string $keyword, array $trail = []): array
{
    $out = [];
    foreach (($node['children'] ?? []) as $child) {
        $name = (string) ($child['name'] ?? '');
        $hit = u_lower($name) !== '' && str_contains(u_lower($name), u_lower($keyword));
        if ($hit) {
            $out[] = ['node' => $child, 'path' => $trail];
        }
        if (($child['type'] ?? '') === 'dir') {
            $out = array_merge($out, search_tree($child, $keyword, array_merge($trail, [$name])));
        }
    }
    return $out;
}

/** 笔记全文搜索（标题 + 正文），按更新时间倒序 */
function search_notes(array $notes, string $keyword): array
{
    $kw = u_lower($keyword);
    if ($kw === '') {
        return [];
    }
    $out = [];
    foreach ($notes as $note) {
        $title = u_lower((string) ($note['title'] ?? ''));
        $body = u_lower((string) ($note['body'] ?? ''));
        if (str_contains($title, $kw) || str_contains($body, $kw)) {
            $out[] = $note;
        }
    }
    usort($out, static function (array $a, array $b): int {
        return ((int) ($b['mtime'] ?? $b['ctime'] ?? 0)) <=> ((int) ($a['mtime'] ?? $a['ctime'] ?? 0));
    });
    return $out;
}

/** 链接搜索（标题 + 网址 + 备注），按添加时间倒序 */
function search_links(array $links, string $keyword): array
{
    $kw = u_lower($keyword);
    if ($kw === '') {
        return [];
    }
    $out = [];
    foreach ($links as $link) {
        $haystack = u_lower(implode(' ', [
            (string) ($link['title'] ?? ''),
            (string) ($link['url'] ?? ''),
            (string) ($link['desc'] ?? ''),
        ]));
        if (str_contains($haystack, $kw)) {
            $out[] = $link;
        }
    }
    usort($out, static function (array $a, array $b): int {
        return ((int) ($b['ctime'] ?? 0)) <=> ((int) ($a['ctime'] ?? 0));
    });
    return $out;
}

/** 校验并规范化用户填写的网址，只允许 http / https */
function clean_url(string $url): string
{
    $url = preg_replace('/\s+/u', '', $url) ?? '';
    if ($url === '' || u_len($url) > 2000) {
        return '';
    }
    $scheme = u_lower((string) parse_url($url, PHP_URL_SCHEME));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return '';
    }
    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return '';
    }
    return $url;
}

/** 取网址的显示主机名（去掉 www.） */
function link_host(string $url): string
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    if ($host === '') {
        return $url;
    }
    return preg_replace('/^www\./i', '', $host) ?? $host;
}

/* ------------------------------------------------------------------ */
/* 显示辅助                                                            */
/* ------------------------------------------------------------------ */

function format_size(int $bytes): string
{
    if ($bytes <= 0) {
        return '0 B';
    }
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = (int) floor(log($bytes, 1024));
    $i = min($i, count($units) - 1);
    $value = $bytes / (1024 ** $i);
    $digits = $i === 0 ? 0 : ($value >= 100 ? 0 : ($value >= 10 ? 1 : 2));
    return number_format($value, $digits) . ' ' . $units[$i];
}

function format_time(int $ts): string
{
    if ($ts <= 0) {
        return '—';
    }
    $diff = time() - $ts;
    if ($diff >= 0 && $diff < 60) {
        return '刚刚';
    }
    if ($diff >= 0 && $diff < 3600) {
        return intdiv($diff, 60) . ' 分钟前';
    }
    if ($diff >= 0 && $diff < 86400 && date('Y', $ts) === date('Y')) {
        return '今天 ' . date('H:i', $ts);
    }
    if (date('Y', $ts) === date('Y')) {
        return date('m-d H:i', $ts);
    }
    return date('Y-m-d', $ts);
}

function sort_children(array $children, string $sort): array
{
    usort($children, static function (array $a, array $b) use ($sort): int {
        $aDir = ($a['type'] ?? '') === 'dir';
        $bDir = ($b['type'] ?? '') === 'dir';
        if ($aDir !== $bDir) {
            return $aDir ? -1 : 1;
        }
        if ($sort === 'time') {
            return ((int) ($b['ctime'] ?? 0)) <=> ((int) ($a['ctime'] ?? 0));
        }
        if ($sort === 'size') {
            return ((int) ($b['size'] ?? 0)) <=> ((int) ($a['size'] ?? 0));
        }
        return strnatcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });
    return $children;
}

/* ------------------------------------------------------------------ */
/* HTTP 辅助                                                           */
/* ------------------------------------------------------------------ */

function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_err(string $message, int $status = 400): void
{
    json_out(['ok' => false, 'error' => $message], $status);
}

function safe_back(string $fallback = './'): string
{
    $back = (string) ($_POST['back'] ?? $_GET['back'] ?? '');
    if ($back === '' || preg_match('#^(/|\.\.|//|[a-z]+:)#i', $back)) {
        return $fallback;
    }
    return $back;
}

/** 从相对 URL 的查询串中移除指定参数 */
function strip_query_params(string $url, array $remove): string
{
    $pos = strpos($url, '?');
    if ($pos === false) {
        return $url;
    }
    $base = substr($url, 0, $pos);
    parse_str(substr($url, $pos + 1), $params);
    foreach ($remove as $key) {
        unset($params[$key]);
    }
    return $base . ($params ? '?' . http_build_query($params) : '');
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = @scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path) && !is_link($path)) {
            rrmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function storage_path(array $file): string
{
    return FILES_DIR . '/' . (string) ($file['storage'] ?? '');
}

/** 清理超过指定时间的分片目录与完成标记，避免占用 inode */
function cleanup_stale_uploads(int $ttlSeconds = 172800): void
{
    $entries = @scandir(UPLOAD_DIR);
    if ($entries === false) {
        return;
    }
    $now = time();
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || $entry === '.htaccess') {
            continue;
        }
        $path = UPLOAD_DIR . '/' . $entry;
        $mtime = @filemtime($path);
        if ($mtime === false || $mtime > $now - $ttlSeconds) {
            continue;
        }
        if (is_dir($path) && !is_link($path)) {
            rrmdir($path);
        } else {
            @unlink($path);
        }
    }
}
