<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

app_session();

$action = (string) ($_POST['action'] ?? $_GET['action'] ?? '');

/* ---------------- 只读镜像保护 ---------------- */
if (mirror_readonly() && $action !== 'logout') {
    if ($action === 'login') {
        redirect('index.php?msg=' . rawurlencode('本站为只读镜像，请在主站 eve.yzz.me 管理内容'));
    }
    json_err('本站为只读镜像，请在主站 eve.yzz.me 管理内容', 403);
}

/* ---------------- 登录 / 退出（表单提交） ---------------- */
if ($action === 'login') {
    if (!csrf_check()) {
        redirect('index.php?login=1&err=1');
    }
    $password = (string) ($_POST['password'] ?? '');
    $back = strip_query_params(safe_back('index.php'), ['login', 'err']);
    if (admin_login($password)) {
        $sep = str_contains($back, '?') ? '&' : '?';
        redirect($back . $sep . 'msg=' . rawurlencode('登录成功，现在可以管理文件了'));
    }
    $sep = str_contains($back, '?') ? '&' : '?';
    redirect($back . $sep . 'login=1&err=1');
}

if ($action === 'logout') {
    $token = (string) ($_GET['csrf'] ?? '');
    if ($token !== '' && hash_equals(csrf_token(), $token)) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
        }
        session_destroy();
    }
    redirect('index.php');
}

/* ---------------- 以下操作需要管理员 ---------------- */
if (!is_admin()) {
    if ($action === 'upload') {
        json_err('登录状态已失效，请刷新页面重新登录', 401);
    }
    json_err('请先登录管理员账号', 401);
}

if (!csrf_check()) {
    json_err('会话已过期，请刷新页面后重试', 403);
}

$currentDir = (string) ($_POST['dir'] ?? 'root');

switch ($action) {

    /* ---------------- 新建文件夹 ---------------- */
    case 'mkdir': {
        $name = clean_name((string) ($_POST['name'] ?? ''));
        $result = db_mutate(static function (array &$db) use ($name, $currentDir): array {
            $parent = node_find($db, $currentDir);
            if ($parent === null || ($parent['type'] ?? '') !== 'dir') {
                return ['ok' => false, 'error' => '目标文件夹不存在'];
            }
            foreach ($parent['children'] as $child) {
                if (u_lower((string) $child['name']) === u_lower($name)) {
                    return ['ok' => false, 'error' => '当前目录已有同名项目'];
                }
            }
            $node = ['id' => new_id(), 'type' => 'dir', 'name' => $name, 'ctime' => time(), 'children' => []];
            tree_add($db, $currentDir, $node);
            return ['ok' => true, 'node' => $node];
        });
        json_out($result);
    }

    /* ---------------- 重命名 ---------------- */
    case 'rename': {
        $id = (string) ($_POST['id'] ?? '');
        $name = clean_name((string) ($_POST['name'] ?? ''));
        $result = db_mutate(static function (array &$db) use ($id, $name): array {
            $node = node_find($db, $id);
            if ($node === null) {
                return ['ok' => false, 'error' => '项目不存在'];
            }
            // 在整棵树中查找父级（含根）
            $walk = static function (array $n, string $target) use (&$walk): ?string {
                foreach (($n['children'] ?? []) as $child) {
                    if ((string) $child['id'] === $target) {
                        return (string) $n['id'];
                    }
                    if (($child['type'] ?? '') === 'dir') {
                        $found = $walk($child, $target);
                        if ($found !== null) {
                            return $found;
                        }
                    }
                }
                return null;
            };
            $parentId = $walk($db, $id);
            if ($parentId !== null) {
                $parentNode = node_find($db, $parentId);
                foreach (($parentNode['children'] ?? []) as $sibling) {
                    if ((string) $sibling['id'] !== $id && u_lower((string) $sibling['name']) === u_lower($name)) {
                        return ['ok' => false, 'error' => '同一目录下已有同名项目'];
                    }
                }
            }
            $updated = tree_update($db, $id, static function (array &$target) use ($name): void {
                $target['name'] = $name;
            });
            if (!$updated) {
                return ['ok' => false, 'error' => '项目不存在'];
            }
            return ['ok' => true, 'name' => $name];
        });
        json_out($result);
    }

    /* ---------------- 删除 ---------------- */
    case 'delete': {
        $id = (string) ($_POST['id'] ?? '');
        if ($id === 'root') {
            json_err('根目录不可删除');
        }
        $db = db_load();
        $node = node_find($db, $id);
        if ($node === null) {
            json_err('项目不存在', 404);
        }
        $files = node_files($node);
        $removed = db_mutate(static function (array &$db) use ($id): bool {
            return tree_remove($db, $id);
        });
        if (!$removed) {
            json_err('删除失败，请刷新后重试');
        }
        foreach ($files as $file) {
            $path = storage_path($file);
            if (is_file($path)) {
                @unlink($path);
            }
        }
        json_out(['ok' => true, 'removed' => count($files)]);
    }

    /* ---------------- 分片上传 ---------------- */
    case 'upload': {
        $uploadId = (string) ($_POST['upload_id'] ?? '');
        $index = filter_var($_POST['index'] ?? null, FILTER_VALIDATE_INT);
        $total = filter_var($_POST['total'] ?? null, FILTER_VALIDATE_INT);
        $displayName = clean_name((string) ($_POST['name'] ?? ''));

        if (!preg_match('/^[a-f0-9]{16,64}$/', $uploadId)) {
            json_err('上传标识无效');
        }
        if ($index === false || $total === false || $total < 1 || $total > 100000 || $index < 0 || $index >= $total) {
            json_err('分片参数无效');
        }
        if (is_blocked_name($displayName)) {
            json_err('出于安全考虑，该类型的文件不允许上传');
        }
        if (!isset($_FILES['chunk']) || !is_array($_FILES['chunk'])) {
            json_err('未接收到文件分片');
        }
        $chunk = $_FILES['chunk'];
        if (($chunk['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $messages = [
                UPLOAD_ERR_INI_SIZE => '分片超过服务器限制',
                UPLOAD_ERR_FORM_SIZE => '分片超过表单限制',
                UPLOAD_ERR_PARTIAL => '分片上传不完整，请重试',
                UPLOAD_ERR_NO_FILE => '没有收到分片',
                UPLOAD_ERR_NO_TMP_DIR => '服务器缺少临时目录',
                UPLOAD_ERR_CANT_WRITE => '服务器写入失败',
            ];
            json_err($messages[$chunk['error']] ?? '分片上传失败');
        }
        if ((int) $chunk['size'] > CHUNK_MB * 1024 * 1024 + 65536) {
            json_err('分片过大，请调小 CHUNK_MB');
        }
        if (!is_uploaded_file($chunk['tmp_name'])) {
            json_err('非法的上传请求');
        }

        if ($index === 0) {
            cleanup_stale_uploads();
        }

        $chunkDir = UPLOAD_DIR . '/' . $uploadId;
        if (!is_dir($chunkDir) && !@mkdir($chunkDir, 0775, true)) {
            json_err('无法创建临时目录');
        }
        $target = $chunkDir . '/' . $index;
        if (!move_uploaded_file($chunk['tmp_name'], $target)) {
            json_err('保存分片失败，请检查空间权限');
        }

        if ($index !== $total - 1) {
            json_out(['ok' => true, 'done' => false, 'received' => $index + 1, 'total' => $total]);
        }

        // 幂等：若本次上传之前已合并成功，直接返回成功结果，避免重复文件
        $marker = UPLOAD_DIR . '/' . $uploadId . '.done';
        if (is_file($marker)) {
            $done = json_decode((string) @file_get_contents($marker), true);
            if (is_array($done) && !empty($done['ok'])) {
                rrmdir($chunkDir);
                json_out($done);
            }
        }

        // 最后一片：确认分片齐全后合并
        $mergedSize = 0;
        for ($i = 0; $i < $total; $i++) {
            $part = $chunkDir . '/' . $i;
            if (!is_file($part)) {
                json_err('分片不完整，请重新上传（缺少第 ' . ($i + 1) . ' 片）');
            }
            $mergedSize += (int) filesize($part);
        }

        $storage = new_id() . (storage_ext($displayName) !== '' ? '.' . storage_ext($displayName) : '');
        $dest = FILES_DIR . '/' . $storage;
        $out = @fopen($dest, 'wb');
        if ($out === false) {
            json_err('无法写入文件，请检查空间权限或容量');
        }
        $writeOk = true;
        for ($i = 0; $i < $total; $i++) {
            $in = @fopen($chunkDir . '/' . $i, 'rb');
            if ($in === false) {
                $writeOk = false;
                break;
            }
            $copied = stream_copy_to_stream($in, $out);
            fclose($in);
            if ($copied === false) {
                $writeOk = false;
                break;
            }
        }
        fclose($out);
        rrmdir($chunkDir);

        if (!$writeOk || !is_file($dest) || (int) filesize($dest) !== $mergedSize) {
            @unlink($dest);
            json_err('文件合并失败，请重试');
        }

        $node = [
            'id'          => new_id(),
            'type'        => 'file',
            'name'        => $displayName,
            'size'        => $mergedSize,
            'storage'     => $storage,
            'ctime'       => time(),
            'downloads'   => 0,
        ];

        $saved = db_mutate(static function (array &$db) use ($node, $currentDir): bool {
            if (node_find($db, $currentDir) === null) {
                return false;
            }
            return tree_add($db, $currentDir, $node);
        });

        if (!$saved) {
            @unlink($dest);
            json_err('目标文件夹不存在，上传已取消');
        }

        $payload = [
            'ok'   => true,
            'done' => true,
            'node' => ['id' => $node['id'], 'name' => $node['name'], 'size' => $node['size']],
        ];
        @file_put_contents($marker, json_encode($payload, JSON_UNESCAPED_UNICODE), LOCK_EX);
        json_out($payload);
    }

    /* ---------------- 文本笔记 ---------------- */
    case 'note_save': {
        $id = (string) ($_POST['id'] ?? '');
        $title = clean_name((string) ($_POST['title'] ?? ''), '');
        $body = str_replace(["\r\n", "\r"], "\n", (string) ($_POST['body'] ?? ''));
        if ($title === '') {
            json_err('请填写笔记标题');
        }
        if (trim($body) === '') {
            json_err('请填写笔记内容');
        }
        if (strlen($body) > 200000) {
            json_err('笔记内容过长，请拆分成多篇');
        }
        $result = db_mutate(static function (array &$db) use ($id, $title, $body): array {
            $now = time();
            if ($id === '') {
                $note = [
                    'id'    => new_id(),
                    'title' => $title,
                    'body'  => $body,
                    'ctime' => $now,
                    'mtime' => $now,
                ];
                array_unshift($db['notes'], $note);
                return ['ok' => true, 'id' => $note['id'], 'created' => true];
            }
            foreach ($db['notes'] as $i => $note) {
                if ((string) ($note['id'] ?? '') === $id) {
                    $db['notes'][$i]['title'] = $title;
                    $db['notes'][$i]['body'] = $body;
                    $db['notes'][$i]['mtime'] = $now;
                    return ['ok' => true, 'id' => $id, 'created' => false];
                }
            }
            return ['ok' => false, 'error' => '笔记不存在，可能已被删除'];
        });
        json_out($result);
    }

    case 'note_delete': {
        $id = (string) ($_POST['id'] ?? '');
        $result = db_mutate(static function (array &$db) use ($id): array {
            foreach ($db['notes'] as $i => $note) {
                if ((string) ($note['id'] ?? '') === $id) {
                    array_splice($db['notes'], $i, 1);
                    return ['ok' => true];
                }
            }
            return ['ok' => false, 'error' => '笔记不存在'];
        });
        json_out($result);
    }

    /* ---------------- 网页链接 ---------------- */
    case 'link_save': {
        $id = (string) ($_POST['id'] ?? '');
        $title = clean_name((string) ($_POST['title'] ?? ''), '');
        $url = clean_url((string) ($_POST['url'] ?? ''));
        $desc = trim((string) ($_POST['desc'] ?? ''));
        if ($title === '') {
            json_err('请填写链接标题');
        }
        if ($url === '') {
            json_err('网址无效，请填写以 http:// 或 https:// 开头的完整地址');
        }
        if (u_len($desc) > 500) {
            json_err('备注过长，最多 500 个字');
        }
        $result = db_mutate(static function (array &$db) use ($id, $title, $url, $desc): array {
            $now = time();
            if ($id === '') {
                $link = [
                    'id'    => new_id(),
                    'title' => $title,
                    'url'   => $url,
                    'desc'  => $desc,
                    'ctime' => $now,
                ];
                array_unshift($db['links'], $link);
                return ['ok' => true, 'id' => $link['id'], 'created' => true];
            }
            foreach ($db['links'] as $i => $link) {
                if ((string) ($link['id'] ?? '') === $id) {
                    $db['links'][$i]['title'] = $title;
                    $db['links'][$i]['url'] = $url;
                    $db['links'][$i]['desc'] = $desc;
                    return ['ok' => true, 'id' => $id, 'created' => false];
                }
            }
            return ['ok' => false, 'error' => '链接不存在，可能已被删除'];
        });
        json_out($result);
    }

    case 'link_delete': {
        $id = (string) ($_POST['id'] ?? '');
        $result = db_mutate(static function (array &$db) use ($id): array {
            foreach ($db['links'] as $i => $link) {
                if ((string) ($link['id'] ?? '') === $id) {
                    array_splice($db['links'], $i, 1);
                    return ['ok' => true];
                }
            }
            return ['ok' => false, 'error' => '链接不存在'];
        });
        json_out($result);
    }

    /* ---------------- 修改密码 ---------------- */
    case 'password': {
        $current = (string) ($_POST['current'] ?? '');
        $new = (string) ($_POST['new'] ?? '');
        $repeat = (string) ($_POST['repeat'] ?? '');
        if (!password_verify($current, admin_hash())) {
            json_err('当前密码不正确');
        }
        if (strlen($new) < 6) {
            json_err('新密码至少需要 6 个字符');
        }
        if ($new !== $repeat) {
            json_err('两次输入的新密码不一致');
        }
        ensure_dirs();
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $ok = @file_put_contents(
            AUTH_FILE,
            json_encode(['hash' => $hash, 'updated' => time()], JSON_UNESCAPED_UNICODE),
            LOCK_EX
        );
        if ($ok === false) {
            json_err('保存失败，请检查 data 目录权限');
        }
        if (function_exists('chmod')) {
            try { @chmod(AUTH_FILE, 0664); } catch (\Throwable $e) { /* chmod disabled on shared hosting */ }
        }
        json_out(['ok' => true]);
    }

    default:
        json_err('未知操作', 404);
}
