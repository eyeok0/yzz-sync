<?php
/**
 * 站点配置
 * ------------------------------------------------------------
 * 修改这里即可调整站点信息。修改后重新上传本文件即可生效。
 */

// 站点名称（显示在页面顶部与浏览器标题）
define('SITE_NAME', 'YZZ 云盘');

// 一句话简介
define('SITE_SLOGAN', '上传、整理、分享，一处搞定');

// 页脚文字
define('FOOTER_TEXT', 'YZZ 云盘 · 基于 PHP 的轻量文件分享空间');

// 管理员密码哈希（bcrypt）。
// 公开仓库不附带任何可用密码，部署前请替换为你自己的哈希：
//   htpasswd -bnBC 12 "" '你的密码' | tr -d ':\n'
// 首次登录后仍建议在页面里再次修改密码。
define('ADMIN_PASSWORD_HASH', 'REPLACE_WITH_YOUR_OWN_BCRYPT_HASH');

// 分片上传的单片大小（MB）。若服务器限制更严，可调小到 1。
define('CHUNK_MB', 2);

// 单文件上限（MB），仅用于前端提示，服务器仍以 PHP 配置为准
define('MAX_FILE_MB', 1024);

// 时区
date_default_timezone_set('Asia/Shanghai');
