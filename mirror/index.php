<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

app_session();

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function badge_svg(string $kind, array $node): string
{
    if (($node['type'] ?? '') === 'dir') {
        return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7.5A2.5 2.5 0 0 1 5.5 5h4l2 2h7A2.5 2.5 0 0 1 21 9.5v7A2.5 2.5 0 0 1 18.5 19h-13A2.5 2.5 0 0 1 3 16.5v-9Z"/></svg>';
    }
    $ext = u_lower(ext_of((string) ($node['name'] ?? '')));
    $label = $ext !== '' ? u_sub($ext, 0, 4) : 'file';
    return '<span class="badge-text">' . h($label) . '</span>';
}

$db = db_load();
$view = (string) ($_GET['view'] ?? 'files');
if (!in_array($view, ['files', 'notes', 'links'], true)) {
    $view = 'files';
}
$q = trim((string) ($_GET['q'] ?? ''));
$sort = (string) ($_GET['sort'] ?? 'name');
if (!in_array($sort, ['name', 'time', 'size'], true)) {
    $sort = 'name';
}

$curId = (string) ($_GET['p'] ?? '');
$cur = $curId === '' ? $db : node_find($db, $curId);
if ($cur === null || ($cur['type'] ?? '') !== 'dir') {
    $cur = $db;
}
$curId = (string) $cur['id'];

$crumbs = node_path($db, $curId) ?? [$db];
$stats = node_stats($cur);
$isAdmin = is_admin();
$isSearch = $q !== '';

$results = $view === 'files' && $isSearch ? search_tree($db, $q) : [];
$children = sort_children($cur['children'] ?? [], $sort);

$notes = $db['notes'];
usort($notes, static function (array $a, array $b): int {
    return ((int) ($b['mtime'] ?? $b['ctime'] ?? 0)) <=> ((int) ($a['mtime'] ?? $a['ctime'] ?? 0));
});
$links = $db['links'];
usort($links, static function (array $a, array $b): int {
    return ((int) ($b['ctime'] ?? 0)) <=> ((int) ($a['ctime'] ?? 0));
});
$noteCount = count($notes);
$linkCount = count($links);
$rootStats = node_stats($db);
$noteList = $view === 'notes' && $isSearch ? search_notes($notes, $q) : $notes;
$linkList = $view === 'links' && $isSearch ? search_links($links, $q) : $links;

$backUrl = 'index.php' . (empty($_GET) ? '' : '?' . http_build_query($_GET));
$flash = (string) ($_GET['msg'] ?? '');
$flashType = (string) ($_GET['type'] ?? 'ok');
if (isset($_GET['err']) && !isset($_GET['msg'])) {
    $flash = '密码错误，请重试';
    $flashType = 'error';
}

$roleText = $isAdmin ? '管理员' : '访客';
$viewLabel = ['files' => '全部文件', 'notes' => '文本笔记', 'links' => '网页链接'][$view] ?? '';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h(SITE_NAME) ?> · <?= h($viewLabel) ?><?= $isSearch ? ' · 搜索' : '' ?></title>
<meta name="description" content="<?= h(SITE_SLOGAN) ?>">
<meta name="theme-color" content="#2f6bff">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' rx='14' fill='%232f6bff'/%3E%3Cpath d='M20 40h24a8 8 0 0 0 .8-16 12 12 0 0 0-23-1A8.5 8.5 0 0 0 20 40Z' fill='%23fff'/%3E%3C/svg%3E">
<script>
  (function () {
    try {
      var t = localStorage.getItem('yzz-theme');
      if (!t) t = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
      document.documentElement.dataset.theme = t;
    } catch (e) {}
  })();
</script>
<link rel="stylesheet" href="assets/style.css?v=2">
</head>
<body>

<header class="topbar">
  <div class="topbar-inner">
    <a class="brand" href="index.php" aria-label="<?= h(SITE_NAME) ?>">
      <span class="brand-logo" aria-hidden="true">
        <svg viewBox="0 0 24 24"><path d="M7 18h10.2a3.8 3.8 0 0 0 .4-7.58A6 6 0 0 0 6.1 9.4 4.3 4.3 0 0 0 7 18Z"/></svg>
      </span>
      <span class="brand-text">
        <strong><?= h(SITE_NAME) ?></strong>
        <small><?= h(SITE_SLOGAN) ?></small>
      </span>
    </a>

    <form class="search" method="get" action="index.php" role="search">
      <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
      <?php if ($view !== 'files'): ?><input type="hidden" name="view" value="<?= h($view) ?>"><?php endif; ?>
      <input type="search" name="q" value="<?= h($q) ?>" placeholder="<?= $view === 'notes' ? '搜索笔记标题或内容…' : ($view === 'links' ? '搜索链接标题、网址或备注…' : '搜索文件或文件夹…') ?>" autocomplete="off">
      <?php if ($isSearch): ?><a class="search-clear" href="index.php<?= $view !== 'files' ? '?view=' . h($view) : '' ?>" title="清除搜索">×</a><?php endif; ?>
    </form>

    <div class="top-actions">
      <button class="icon-ghost" id="themeToggle" type="button" aria-label="切换深色模式" title="切换深色模式">
        <svg class="ico-sun" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4.2"/><path d="M12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5 5l1.4 1.4M17.6 17.6 19 19M19 5l-1.4 1.4M6.4 17.6 5 19"/></svg>
        <svg class="ico-moon" viewBox="0 0 24 24"><path d="M20.5 14.5A8.5 8.5 0 0 1 9.5 3.5a8.5 8.5 0 1 0 11 11Z"/></svg>
      </button>
      <?php if ($isAdmin): ?>
        <span class="admin-chip" title="当前已登录管理员"><i></i>管理员</span>
        <button class="icon-ghost" id="btnPassword" type="button" title="修改密码" aria-label="修改密码">
          <svg viewBox="0 0 24 24"><circle cx="8" cy="15" r="4"/><path d="m11 12 8-8M16.5 6.5 19 9M14 9l2 2"/></svg>
        </button>
        <a class="btn ghost sm" href="action.php?action=logout&csrf=<?= h(csrf_token()) ?>">退出</a>
      <?php elseif (!mirror_readonly()): ?>
        <button class="btn ghost sm" type="button" data-open-login>管理员登录</button>
      <?php endif; ?>
    </div>
  </div>
</header>

<main class="wrap">

  <nav class="viewbar" aria-label="内容分类">
    <a class="viewtab <?= $view === 'files' ? 'active' : '' ?>" href="index.php">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7.5A2.5 2.5 0 0 1 5.5 5h4l2 2h7A2.5 2.5 0 0 1 21 9.5v7A2.5 2.5 0 0 1 18.5 19h-13A2.5 2.5 0 0 1 3 16.5v-9Z"/></svg>
      文件<em><?= $rootStats['count'] ?></em>
    </a>
    <a class="viewtab <?= $view === 'notes' ? 'active' : '' ?>" href="index.php?view=notes">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3.5h8l4 4v13A1.5 1.5 0 0 1 16.5 22h-11A1.5 1.5 0 0 1 4 20.5v-15A2 2 0 0 1 6 3.5Z"/><path d="M13.5 3.5V8H18M8 12h8M8 16h5"/></svg>
      笔记<em><?= $noteCount ?></em>
    </a>
    <a class="viewtab <?= $view === 'links' ? 'active' : '' ?>" href="index.php?view=links">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 13.5a4 4 0 0 0 5.7 0l3-3a4 4 0 1 0-5.7-5.7l-1.4 1.4"/><path d="M14 10.5a4 4 0 0 0-5.7 0l-3 3a4 4 0 1 0 5.7 5.7l1.4-1.4"/></svg>
      链接<em><?= $linkCount ?></em>
    </a>
  </nav>

  <?php if ($view === 'notes'): ?>

    <div class="page-head">
      <div>
        <div class="eyebrow"><?= $isSearch ? '笔记搜索' : '文本笔记' ?></div>
        <h1><?= $isSearch ? '“' . h($q) . '”' : '文本笔记' ?></h1>
        <p class="sub">
          <?= $isSearch
              ? '共找到 ' . count($noteList) . ' 条匹配笔记'
              : '共 ' . $noteCount . ' 篇笔记，访客可直接阅读，只有管理员可以编辑' ?>
        </p>
      </div>
      <div class="head-tools">
        <?php if ($isSearch): ?><a class="btn ghost" href="index.php?view=notes">← 全部笔记</a><?php endif; ?>
        <?php if ($isAdmin): ?><button class="btn primary" type="button" data-new-note>+ 写笔记</button><?php endif; ?>
      </div>
    </div>

    <?php if (!$noteList): ?>
      <section class="card">
        <div class="empty">
          <div class="empty-art">
            <svg viewBox="0 0 24 24"><path d="M6 3.5h8l4 4v13A1.5 1.5 0 0 1 16.5 22h-11A1.5 1.5 0 0 1 4 20.5v-15A2 2 0 0 1 6 3.5Z"/><path d="M13.5 3.5V8H18M8 12h8M8 16h5"/></svg>
          </div>
          <h3><?= $isSearch ? '没有找到相关笔记' : '还没有任何笔记' ?></h3>
          <?php if ($isSearch): ?>
            <p>换个关键词试试，或返回笔记列表。</p>
            <a class="btn primary" href="index.php?view=notes">全部笔记</a>
          <?php elseif ($isAdmin): ?>
            <p>点击「写笔记」记录一段文字，访客可以看到它。</p>
            <button class="btn primary" type="button" data-new-note>写第一篇笔记</button>
          <?php else: ?>
            <p>管理员还没有发布笔记，稍后再来看看吧。</p>
          <?php endif; ?>
        </div>
      </section>
    <?php else: ?>
      <div class="note-grid">
        <?php foreach ($noteList as $note): ?>
          <?php
            $noteId = (string) ($note['id'] ?? '');
            $noteTitle = (string) ($note['title'] ?? '');
            $noteBody = (string) ($note['body'] ?? '');
            $noteMtime = (int) ($note['mtime'] ?? $note['ctime'] ?? 0);
            $noteCtime = (int) ($note['ctime'] ?? 0);
          ?>
          <article class="note-card">
            <div class="note-head">
              <h3><?= h($noteTitle) ?></h3>
              <?php if ($isAdmin): ?>
                <div class="note-actions">
                  <button class="icon-btn" type="button" title="编辑笔记"
                          data-note-edit="<?= h($noteId) ?>"
                          data-title="<?= h($noteTitle) ?>"
                          data-body="<?= h($noteBody) ?>">
                    <svg viewBox="0 0 24 24"><path d="M4 20h4l10-10-4-4L4 16v4Z"/><path d="m14.5 5.5 4 4"/></svg>
                  </button>
                  <button class="icon-btn danger" type="button" title="删除笔记"
                          data-note-delete="<?= h($noteId) ?>"
                          data-title="<?= h($noteTitle) ?>">
                    <svg viewBox="0 0 24 24"><path d="M4 7h16M9 7V4.5h6V7M6.5 7l.8 12.2A2 2 0 0 0 9.3 21h5.4a2 2 0 0 0 2-1.8L17.5 7"/></svg>
                  </button>
                </div>
              <?php endif; ?>
            </div>
            <div class="note-body"><?= h($noteBody) ?></div>
            <div class="note-meta">
              <span><?= h(format_time($noteMtime)) ?></span>
              <?php if ($noteMtime > $noteCtime && $noteCtime > 0): ?>
                <span class="dot">·</span><span>已编辑</span>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

  <?php elseif ($view === 'links'): ?>

    <div class="page-head">
      <div>
        <div class="eyebrow"><?= $isSearch ? '链接搜索' : '网页链接' ?></div>
        <h1><?= $isSearch ? '“' . h($q) . '”' : '网页链接' ?></h1>
        <p class="sub">
          <?= $isSearch
              ? '共找到 ' . count($linkList) . ' 条匹配链接'
              : '共 ' . $linkCount . ' 个收藏链接，点击即可打开，只有管理员可以编辑' ?>
        </p>
      </div>
      <div class="head-tools">
        <?php if ($isSearch): ?><a class="btn ghost" href="index.php?view=links">← 全部链接</a><?php endif; ?>
        <?php if ($isAdmin): ?><button class="btn primary" type="button" data-new-link>+ 添加链接</button><?php endif; ?>
      </div>
    </div>

    <?php if (!$linkList): ?>
      <section class="card">
        <div class="empty">
          <div class="empty-art">
            <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/></svg>
          </div>
          <h3><?= $isSearch ? '没有找到相关链接' : '还没有收藏链接' ?></h3>
          <?php if ($isSearch): ?>
            <p>换个关键词试试，或返回链接列表。</p>
            <a class="btn primary" href="index.php?view=links">全部链接</a>
          <?php elseif ($isAdmin): ?>
            <p>把常用网站收藏到这里，访客也能一键打开。</p>
            <button class="btn primary" type="button" data-new-link>添加第一个链接</button>
          <?php else: ?>
            <p>管理员还没有添加链接，稍后再来看看吧。</p>
          <?php endif; ?>
        </div>
      </section>
    <?php else: ?>
      <div class="link-grid">
        <?php foreach ($linkList as $link): ?>
          <?php
            $linkId = (string) ($link['id'] ?? '');
            $linkTitle = (string) ($link['title'] ?? '');
            $linkUrl = (string) ($link['url'] ?? '');
            $linkDesc = (string) ($link['desc'] ?? '');
            $linkHost = link_host($linkUrl);
          ?>
          <article class="link-card">
            <a class="link-main" href="<?= h($linkUrl) ?>" target="_blank" rel="noopener noreferrer">
              <span class="link-icon" aria-hidden="true"><?= h(strtoupper(substr($linkHost, 0, 1))) ?></span>
              <span class="link-text">
                <span class="link-title"><?= h($linkTitle) ?></span>
                <span class="link-host"><?= h($linkHost) ?></span>
              </span>
              <svg class="link-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 17 17 7M9 7h8v8"/></svg>
            </a>
            <?php if ($linkDesc !== ''): ?><p class="link-desc"><?= h($linkDesc) ?></p><?php endif; ?>
            <div class="link-foot">
              <span><?= h(format_time((int) ($link['ctime'] ?? 0))) ?></span>
              <?php if ($isAdmin): ?>
                <div class="link-actions">
                  <button class="icon-btn" type="button" title="编辑链接"
                          data-link-edit="<?= h($linkId) ?>"
                          data-title="<?= h($linkTitle) ?>"
                          data-url="<?= h($linkUrl) ?>"
                          data-desc="<?= h($linkDesc) ?>">
                    <svg viewBox="0 0 24 24"><path d="M4 20h4l10-10-4-4L4 16v4Z"/><path d="m14.5 5.5 4 4"/></svg>
                  </button>
                  <button class="icon-btn danger" type="button" title="删除链接"
                          data-link-delete="<?= h($linkId) ?>"
                          data-title="<?= h($linkTitle) ?>">
                    <svg viewBox="0 0 24 24"><path d="M4 7h16M9 7V4.5h6V7M6.5 7l.8 12.2A2 2 0 0 0 9.3 21h5.4a2 2 0 0 0 2-1.8L17.5 7"/></svg>
                  </button>
                </div>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

  <?php else: ?>

  <?php if ($isSearch): ?>
    <div class="page-head">
      <div>
        <div class="eyebrow">搜索结果</div>
        <h1>“<?= h($q) ?>”</h1>
        <p class="sub">共找到 <?= count($results) ?> 项匹配内容</p>
      </div>
      <a class="btn ghost" href="index.php">← 返回文件列表</a>
    </div>

    <section class="card">
      <?php if (!$results): ?>
        <div class="empty">
          <div class="empty-art">⌕</div>
          <h3>没有找到相关文件</h3>
          <p>换个关键词试试，或返回首页浏览全部文件。</p>
          <a class="btn primary" href="index.php">浏览全部文件</a>
        </div>
      <?php else: ?>
        <div class="rows">
          <?php foreach ($results as $item): $node = $item['node']; ?>
            <div class="row">
              <div class="cell name">
                <?php if (($node['type'] ?? '') === 'dir'): ?>
                  <a class="entry" href="index.php?p=<?= h((string) $node['id']) ?>">
                    <span class="badge kind-dir"><?= badge_svg('dir', $node) ?></span>
                    <span class="entry-body">
                      <span class="entry-name"><?= h((string) $node['name']) ?></span>
                      <span class="entry-path"><?= h(implode(' / ', array_merge(['全部文件'], $item['path']))) ?></span>
                    </span>
                  </a>
                <?php else: ?>
                  <a class="entry" href="download.php?id=<?= h((string) $node['id']) ?>">
                    <span class="badge kind-<?= h(file_kind((string) $node['name'])) ?>"><?= badge_svg('file', $node) ?></span>
                    <span class="entry-body">
                      <span class="entry-name"><?= h((string) $node['name']) ?></span>
                      <span class="entry-path"><?= h(implode(' / ', array_merge(['全部文件'], $item['path']))) ?></span>
                    </span>
                  </a>
                <?php endif; ?>
              </div>
              <div class="cell size"><?= ($node['type'] ?? '') === 'dir' ? '文件夹' : h(format_size((int) $node['size'])) ?></div>
              <div class="cell time"><?= h(format_time((int) $node['ctime'])) ?></div>
              <div class="cell downloads"><?= ($node['type'] ?? '') === 'dir' ? '—' : h((string) ((int) ($node['downloads'] ?? 0))) . ' 次' ?></div>
              <div class="cell ops">
                <?php if (($node['type'] ?? '') === 'file'): ?>
                  <a class="btn mini" href="download.php?id=<?= h((string) $node['id']) ?>">下载</a>
                  <button class="icon-btn" type="button" data-copy="download.php?id=<?= h((string) $node['id']) ?>" title="复制下载链接">
                    <svg viewBox="0 0 24 24"><rect x="9" y="9" width="11" height="11" rx="2.5"/><path d="M15 5.5A2.5 2.5 0 0 0 12.5 3h-6A2.5 2.5 0 0 0 4 5.5v7A2.5 2.5 0 0 0 6.5 15"/></svg>
                  </button>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

  <?php else: ?>
    <?php if ($curId !== 'root'): ?>
    <nav class="crumbs" aria-label="路径">
      <a href="index.php">全部文件</a>
      <?php foreach (array_slice($crumbs, 1) as $i => $crumb): ?>
        <span class="sep">/</span>
        <?php if ($i === count($crumbs) - 2): ?>
          <span class="current"><?= h((string) $crumb['name']) ?></span>
        <?php else: ?>
          <a href="index.php?p=<?= h((string) $crumb['id']) ?>"><?= h((string) $crumb['name']) ?></a>
        <?php endif; ?>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>

    <div class="page-head compact">
      <div>
        <h1><?= $curId === 'root' ? '全部文件' : h((string) $cur['name']) ?></h1>
        <p class="sub"><?= $stats['count'] ?> 个文件 · <?= $stats['dirs'] ?> 个文件夹 · 共 <?= h(format_size($stats['bytes'])) ?></p>
      </div>
      <div class="head-tools">
        <label class="sort">
          <span>排序</span>
          <select id="sortSelect">
            <option value="name"<?= $sort === 'name' ? ' selected' : '' ?>>名称</option>
            <option value="time"<?= $sort === 'time' ? ' selected' : '' ?>>最近上传</option>
            <option value="size"<?= $sort === 'size' ? ' selected' : '' ?>>文件大小</option>
          </select>
        </label>
      </div>
    </div>

    <section class="card">
      <?php if ($isAdmin): ?>
        <div class="toolbar">
          <button class="btn primary" type="button" id="btnUpload">
            <svg viewBox="0 0 24 24"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v2.5A2.5 2.5 0 0 0 6.5 21h11a2.5 2.5 0 0 0 2.5-2.5V16"/></svg>
            上传文件
          </button>
          <button class="btn" type="button" id="btnNewFolder">
            <svg viewBox="0 0 24 24"><path d="M12 8v8M8 12h8"/><path d="M3 7.5A2.5 2.5 0 0 1 5.5 5h3.6l2 2H18.5A2.5 2.5 0 0 1 21 9.5v7A2.5 2.5 0 0 1 18.5 19h-13A2.5 2.5 0 0 1 3 16.5v-9Z"/></svg>
            新建文件夹
          </button>
          <span class="hint">也可以直接拖拽文件到页面任意位置上传</span>
        </div>
      <?php endif; ?>

      <?php if (!$children): ?>
        <div class="empty">
          <div class="empty-art">
            <svg viewBox="0 0 24 24"><path d="M3 7.5A2.5 2.5 0 0 1 5.5 5h4l2 2h7A2.5 2.5 0 0 1 21 9.5v7A2.5 2.5 0 0 1 18.5 19h-13A2.5 2.5 0 0 1 3 16.5v-9Z"/></svg>
          </div>
          <h3>这里还没有文件</h3>
          <?php if ($isAdmin): ?>
            <p>点击上方「上传文件」，或把文件拖进页面即可开始。</p>
          <?php else: ?>
            <p>管理员还没有上传内容，先随便逛逛吧。</p>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="table-head">
          <div class="cell name">名称</div>
          <div class="cell size">大小</div>
          <div class="cell time">修改时间</div>
          <div class="cell downloads">下载</div>
          <div class="cell ops">操作</div>
        </div>
        <div class="rows">
          <?php foreach ($children as $node): ?>
            <?php $isDir = ($node['type'] ?? '') === 'dir'; ?>
            <div class="row">
              <div class="cell name">
                <a class="entry" href="<?= $isDir ? 'index.php?p=' . h((string) $node['id']) : 'download.php?id=' . h((string) $node['id']) ?>">
                  <span class="badge <?= $isDir ? 'kind-dir' : 'kind-' . h(file_kind((string) $node['name'])) ?>"><?= badge_svg($isDir ? 'dir' : 'file', $node) ?></span>
                  <span class="entry-body">
                    <span class="entry-name"><?= h((string) $node['name']) ?></span>
                    <span class="entry-meta">
                      <?= $isDir ? '文件夹' : h(kind_label(file_kind((string) $node['name']))) ?>
                      · <?= h(format_time((int) $node['ctime'])) ?>
                    </span>
                  </span>
                </a>
              </div>
              <div class="cell size"><?= $isDir ? '—' : h(format_size((int) $node['size'])) ?></div>
              <div class="cell time"><?= h(format_time((int) $node['ctime'])) ?></div>
              <div class="cell downloads"><?= $isDir ? '—' : h((string) ((int) ($node['downloads'] ?? 0))) . ' 次' ?></div>
              <div class="cell ops">
                <?php if (!$isDir): ?>
                  <a class="btn mini" href="download.php?id=<?= h((string) $node['id']) ?>">下载</a>
                  <button class="icon-btn" type="button" data-copy="download.php?id=<?= h((string) $node['id']) ?>" title="复制下载链接">
                    <svg viewBox="0 0 24 24"><rect x="9" y="9" width="11" height="11" rx="2.5"/><path d="M15 5.5A2.5 2.5 0 0 0 12.5 3h-6A2.5 2.5 0 0 0 4 5.5v7A2.5 2.5 0 0 0 6.5 15"/></svg>
                  </button>
                <?php endif; ?>
                <?php if ($isAdmin): ?>
                  <button class="icon-btn" type="button" data-rename="<?= h((string) $node['id']) ?>" data-name="<?= h((string) $node['name']) ?>" title="重命名">
                    <svg viewBox="0 0 24 24"><path d="M4 20h4l10-10-4-4L4 16v4Z"/><path d="m14.5 5.5 4 4"/></svg>
                  </button>
                  <button class="icon-btn danger" type="button" data-delete="<?= h((string) $node['id']) ?>" data-name="<?= h((string) $node['name']) ?>" data-type="<?= $isDir ? 'dir' : 'file' ?>" title="删除">
                    <svg viewBox="0 0 24 24"><path d="M4 7h16M9 7V4.5h6V7M6.5 7l.8 12.2A2 2 0 0 0 9.3 21h5.4a2 2 0 0 0 2-1.8L17.5 7"/></svg>
                  </button>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <?php endif; ?>

  <footer class="foot">
    <span><?= h(FOOTER_TEXT) ?></span>
    <span class="dot">·</span>
    <span>当前身份：<?= h($roleText) ?></span>
  </footer>
</main>

<!-- 登录 -->
<dialog class="modal" id="loginDialog">
  <form method="post" action="action.php" class="modal-form">
    <div class="modal-head">
      <h3>管理员登录</h3>
      <button type="button" class="modal-close" data-close-dialog aria-label="关闭">×</button>
    </div>
    <p class="modal-sub">登录后可以上传、重命名和删除文件。</p>
    <input type="hidden" name="action" value="login">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="back" value="<?= h($backUrl) ?>">
    <input type="text" name="username" value="admin" autocomplete="username" hidden>
    <label class="field">
      <span>管理员密码</span>
      <input type="password" name="password" id="loginPassword" autocomplete="current-password" required>
    </label>
    <button class="btn primary block" type="submit">登录</button>
    <p class="modal-tip">登录后可上传文件、新建文件夹并管理已有内容。</p>
  </form>
</dialog>

<!-- 新建文件夹 -->
<dialog class="modal" id="folderDialog">
  <form class="modal-form" id="folderForm">
    <div class="modal-head">
      <h3>新建文件夹</h3>
      <button type="button" class="modal-close" data-close-dialog aria-label="关闭">×</button>
    </div>
    <p class="modal-sub">在当前目录下创建一个新的文件夹。</p>
    <label class="field">
      <span>文件夹名称</span>
      <input type="text" name="name" id="folderName" maxlength="120" placeholder="例如：学习资料" required>
    </label>
    <button class="btn primary block" type="submit">创建</button>
  </form>
</dialog>

<!-- 重命名 -->
<dialog class="modal" id="renameDialog">
  <form class="modal-form" id="renameForm">
    <div class="modal-head">
      <h3>重命名</h3>
      <button type="button" class="modal-close" data-close-dialog aria-label="关闭">×</button>
    </div>
    <label class="field">
      <span>新的名称</span>
      <input type="text" name="name" id="renameName" maxlength="120" required>
    </label>
    <button class="btn primary block" type="submit">保存</button>
  </form>
</dialog>

<!-- 修改密码 -->
<dialog class="modal" id="passwordDialog">
  <form class="modal-form" id="passwordForm">
    <div class="modal-head">
      <h3>修改管理员密码</h3>
      <button type="button" class="modal-close" data-close-dialog aria-label="关闭">×</button>
    </div>
    <p class="modal-sub">修改后立即生效，请牢记新密码。</p>
    <label class="field">
      <span>当前密码</span>
      <input type="password" id="pwCurrent" autocomplete="current-password" required>
    </label>
    <label class="field">
      <span>新密码（至少 6 位）</span>
      <input type="password" id="pwNew" autocomplete="new-password" minlength="6" required>
    </label>
    <label class="field">
      <span>重复新密码</span>
      <input type="password" id="pwRepeat" autocomplete="new-password" minlength="6" required>
    </label>
    <button class="btn primary block" type="submit">保存新密码</button>
  </form>
</dialog>

<?php if ($isAdmin): ?>
<!-- 写 / 编辑笔记 -->
<dialog class="modal wide" id="noteDialog">
  <form class="modal-form" id="noteForm">
    <div class="modal-head">
      <h3 id="noteDialogTitle">写笔记</h3>
      <button type="button" class="modal-close" data-close-dialog aria-label="关闭">×</button>
    </div>
    <p class="modal-sub">笔记会直接显示在「笔记」页面，访客也可以阅读。</p>
    <input type="hidden" id="noteId">
    <label class="field">
      <span>标题</span>
      <input type="text" id="noteTitle" maxlength="120" placeholder="例如：常用命令速查" required>
    </label>
    <label class="field">
      <span>内容</span>
      <textarea id="noteBody" rows="12" maxlength="200000" placeholder="支持多行文本，换行会原样保留…" required></textarea>
    </label>
    <button class="btn primary block" type="submit">保存笔记</button>
  </form>
</dialog>

<!-- 添加 / 编辑链接 -->
<dialog class="modal" id="linkDialog">
  <form class="modal-form" id="linkForm">
    <div class="modal-head">
      <h3 id="linkDialogTitle">添加链接</h3>
      <button type="button" class="modal-close" data-close-dialog aria-label="关闭">×</button>
    </div>
    <p class="modal-sub">收藏常用网站，访客点击即可在新窗口打开。</p>
    <input type="hidden" id="linkId">
    <label class="field">
      <span>标题</span>
      <input type="text" id="linkTitle" maxlength="120" placeholder="例如：百度网盘" required>
    </label>
    <label class="field">
      <span>网址</span>
      <input type="url" id="linkUrl" maxlength="2000" placeholder="https://example.com" required>
    </label>
    <label class="field">
      <span>备注（可选）</span>
      <input type="text" id="linkDesc" maxlength="500" placeholder="一句话说明这个链接的用途">
    </label>
    <button class="btn primary block" type="submit">保存链接</button>
  </form>
</dialog>
<?php endif; ?>

<!-- 上传面板 -->
<?php if ($isAdmin && $view === 'files'): ?>
<div class="upload-panel" id="uploadPanel" hidden>
  <div class="upload-head">
    <span class="upload-title">上传队列<span id="uploadCount"></span></span>
    <button type="button" class="modal-close" id="uploadClose" aria-label="收起">×</button>
  </div>
  <div class="upload-list" id="uploadList"></div>
  <div class="upload-foot">
    <span class="upload-status" id="uploadStatus">准备上传…</span>
    <button type="button" class="btn mini primary" id="uploadRefresh" hidden>刷新列表</button>
  </div>
</div>

<!-- 拖拽遮罩 -->
<div class="dropzone" id="dropzone" hidden>
  <div class="dropzone-inner">
    <div class="drop-art">
      <svg viewBox="0 0 24 24"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v2.5A2.5 2.5 0 0 0 6.5 21h11a2.5 2.5 0 0 0 2.5-2.5V16"/></svg>
    </div>
    <strong>松手即可上传到「<?= h($curId === 'root' ? '全部文件' : (string) $cur['name']) ?>」</strong>
    <span>支持一次拖入多个文件</span>
  </div>
</div>

<input type="file" id="fileInput" multiple hidden>
<?php endif; ?>
<div class="toast" id="toast" hidden></div>

<script>
window.APP = {
  csrf: <?= json_encode(csrf_token()) ?>,
  isAdmin: <?= $isAdmin ? 'true' : 'false' ?>,
  view: <?= json_encode($view) ?>,
  dir: <?= json_encode($curId) ?>,
  sort: <?= json_encode($sort) ?>,
  chunkMB: <?= (int) CHUNK_MB ?>,
  maxFileMB: <?= (int) MAX_FILE_MB ?>,
  flash: <?= json_encode($flash) ?>,
  flashType: <?= json_encode($flashType) ?>,
  openLogin: <?= (isset($_GET['login']) && !$isAdmin) ? 'true' : 'false' ?>
};
</script>
<script src="assets/app.js?v=2"></script>
</body>
</html>
