<?php
/**
 * 站点配置
 * ------------------------------------------------------------
 * 修改这里即可调整站点信息。修改后重新上传本文件即可生效。
 */

// 站点名称（显示在页面顶部与浏览器标题）
define('SITE_NAME', 'Eyeoko 云盘');

// 一句话简介
define('SITE_SLOGAN', '上传、整理、分享，一处搞定');

// 页脚文字
define('FOOTER_TEXT', 'Eyeoko 云盘 · 基于 PHP 的轻量文件分享空间');

// 初始管理员密码（已加密，明文为 Yongshu@2026）
// 首次登录后请在「管理 → 修改密码」中修改，之后本行不再生效。
define('ADMIN_PASSWORD_HASH', '$2y$12$PwTDfkQkHI2FA5I/EYhSleTH3fc2iaoCC5hM2bOV.5VV.TbNWVw5e');

// 分片上传的单片大小（MB）。若服务器限制更严，可调小到 1。
define('CHUNK_MB', 2);

// 单文件上限（MB），仅用于前端提示，服务器仍以 PHP 配置为准
define('MAX_FILE_MB', 1024);

// 只读镜像开关：本站由 eve.yzz.me 定时同步，禁止任何写操作与管理员登录。
// 如需恢复可写，把 true 改为 false 并重新上传本文件。
define('MIRROR_READONLY', true);

// 时区
date_default_timezone_set('Asia/Shanghai');
