<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

app_session();

$id = (string) ($_GET['id'] ?? '');
$db = db_load();
$file = $id !== '' ? node_find($db, $id) : null;

if ($file === null || ($file['type'] ?? '') !== 'file') {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>文件不存在</title>'
        . '<div style="font:16px/1.7 system-ui,sans-serif;max-width:420px;margin:16vh auto;text-align:center;color:#334155">'
        . '<h2 style="font-size:20px">文件不存在或已被删除</h2>'
        . '<p><a href="index.php" style="color:#2f6bff">返回文件列表</a></p></div>';
    exit;
}

$path = storage_path($file);
if (!is_file($path) || !is_readable($path)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo '文件数据缺失，请联系管理员。';
    exit;
}

// 下载计数
db_mutate(static function (array &$db) use ($id): void {
    tree_update($db, $id, static function (array &$node): void {
        $node['downloads'] = (int) ($node['downloads'] ?? 0) + 1;
    });
});

$name = (string) ($file['name'] ?? 'download');
$ext = ext_of($name);

$mimeMap = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
    'webp' => 'image/webp', 'bmp' => 'image/bmp', 'avif' => 'image/avif',
    'pdf' => 'application/pdf', 'txt' => 'text/plain', 'mp4' => 'video/mp4',
    'mp3' => 'audio/mpeg', 'zip' => 'application/zip',
];
$inlineSafe = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif'];
$inline = isset($_GET['inline']) && in_array($ext, $inlineSafe, true);
$mime = $inline ? ($mimeMap[$ext] ?? 'application/octet-stream') : 'application/octet-stream';

$asciiName = preg_replace('/[^\x20-\x7e]/', '_', $name) ?? 'download';
$asciiName = str_replace(['"', '\\'], '_', $asciiName);
$asciiName = $asciiName !== '' ? $asciiName : 'download';

session_write_close();
ignore_user_abort(false);
set_time_limit(0);

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
    . '; filename="' . $asciiName . '"'
    . "; filename*=UTF-8''" . rawurlencode($name));
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; img-src \'self\' data:; style-src \'unsafe-inline\'; sandbox');
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');

$handle = fopen($path, 'rb');
if ($handle === false) {
    http_response_code(500);
    exit;
}
while (!feof($handle)) {
    $buffer = fread($handle, 256 * 1024);
    if ($buffer === false) {
        break;
    }
    echo $buffer;
    flush();
    if (connection_aborted()) {
        break;
    }
}
fclose($handle);
