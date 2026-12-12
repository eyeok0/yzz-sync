# 两站数据同步（eve.yzz.me → eyeoko.free.nf）

把主站 **eve.yzz.me** 的文件与清单，每 30 分钟单向镜像到从站 **eyeoko.free.nf**。
从站保持只读，避免两边同时写入导致数据分叉或被覆盖。

## 结构

```
sync_disk.py              同步脚本（仅用 Python 标准库 ftplib）
backup_repo.py            站外备份：把主站数据/文件完整推到私有仓库
deploy_mirror_patch.py    把 mirror/ 下的只读补丁上传到从站
mirror/                   从站只读版源码（config.php / lib.php / index.php / action.php）
source/site/              网盘站点源码（已清理明文密码；data/ files/ 里不含实际数据）
.github/workflows/        GitHub Actions 定时任务
.env.local                本机凭据（已在 .gitignore，切勿提交）
```

> `source/site/config.php` 里的 `ADMIN_PASSWORD_HASH` 是占位符，部署前按文件内注释生成自己的 bcrypt 哈希。
> 真实站点的清单、文件本体、管理员密码都不在仓库里（公开仓库不保存这些数据）。

## 同步做了什么

1. 读取主站 `data/db.json`，收集被引用的文件（storage 名 + 大小）
2. 缺失或大小不一致的文件 → 从主站下载后上传到从站 `files/`
3. 备份从站旧清单到 `data/db.json.bak`，再原子替换 `data/db.json`
4. 删除从站上不再被引用的旧存储文件（只删 `16位hex.扩展名[.dat]` 形式的名字）
5. 校验：回读从站 `db.json` 与预期逐字节一致；`--verify` 时回读本次上传文件比对 sha256

### 图片为什么在从站多一个 `.dat`

InfinityFree 会在 FTP 上传时按扩展名重压缩 `.png` / `.jpg` 等位图（实测 370,337 → 583,518 字节）。
因此从站把这类文件存成 `<原名>.dat`（如 `dd5a76260772b338.jpg.dat`），字节完全保留。
下载仍走 `download.php`，浏览器拿到的文件名和内容都正确。

### 不会同步的东西

- `data/auth.json`：两站各自的管理员密码，互不影响
- `data/.htaccess`、`files/.htaccess`：各站自带的保护规则
- 从站的 `downloads` 下载计数：每次同步以主站为准（从站计数会被重置）

## 站外备份（私有仓库）

两家主机商都不提供备份，且条款允许**无预警终止并删除全部数据**。
因此每轮同步之后，`backup_repo.py` 会把主站的 `data/db.json` + `files/` 全量
推送到私有仓库 **`eyeok0/yzz-sync-backup`**，作为站外完整副本：

- 备份内容与主站逐文件一致（主站删掉的文件备份里也会清掉）
- 只读取主站、只写入备份仓库，不影响两个线上站点
- 本机手动运行：`python3 backup_repo.py`（读 `.env.local` 的 MASTER_* 与 `BACKUP_REPO`；
  token 用 `BACKUP_TOKEN` 环境变量或 `~/.config/yzz-sync/github_token`）

> 公开仓库 `yzz-sync` 只放代码，**永远不要**把真实数据提交进去；数据备份只在私有仓库。

## 本地使用

```bash
cd yzz-sync
chmod 600 .env.local          # 内含 FTP 凭据，权限收紧

python3 sync_disk.py --dry-run          # 只比对，列出将要做的改动
python3 sync_disk.py --verify           # 正式同步并校验内容
python3 sync_disk.py --dry-run --no-delete
```

凭据也可以用环境变量传入（优先级高于 `.env.local`）：

```bash
export MASTER_HOST=ftpupload.net MASTER_USER=... MASTER_PASS=...
export MIRROR_HOST=ftp.infinityfree.com MIRROR_USER=... MIRROR_PASS=...
```

## 部署到 GitHub Actions

1. 新建一个 GitHub 仓库（推荐 **Public**：公开仓库的 Actions 分钟数不限；私有仓库免费额度 2000 分钟/月，30 分钟一次大约会用到 1500~2200 分钟，可能超限）。代码里不含任何凭据，密码只存在 Secrets 中，公开仓库也不会泄露。
2. 仓库 → Settings → Secrets and variables → Actions → 新建 7 个 Secret：

   | Secret | 值 |
   |---|---|
   | `MASTER_HOST` | `ftpupload.net` |
   | `MASTER_USER` | `yzzme_43669162` |
   | `MASTER_PASS` | 主站 FTP 密码 |
   | `MIRROR_HOST` | `ftp.infinityfree.com` |
   | `MIRROR_USER` | `if0_36796648` |
   | `MIRROR_PASS` | 从站 FTP 密码 |
   | `BACKUP_TOKEN` | GitHub token（需对私有备份仓库 `eyeok0/yzz-sync-backup` 有写权限；建议用细粒度 PAT 限定到该仓库） |

3. 打开 Actions → `两站数据同步` → Run workflow，先勾选 `dry_run` 跑一次，确认输出符合预期。
4. 再不带 `dry_run` 跑一次正式同步。
5. 之后每 30 分钟自动执行。免费版 GitHub 的定时任务可能延迟几分钟到十几分钟，属正常现象。
6. 仓库连续 60 天无提交时，GitHub 会自动暂停定时工作流，需要到 Actions 页面点一下恢复（或定期手动跑一次）。

## 从站只读补丁

从站 `mirror/` 里的 4 个文件做了三处改动：

- `config.php`：新增 `define('MIRROR_READONLY', true);`
- `lib.php`：新增 `mirror_readonly()`；`is_admin()` 在只读模式下恒为 `false`
- `index.php`：只读模式下隐藏「管理员登录」按钮
- `action.php`：只读模式下拒绝登录和所有写操作，提示去主站管理

部署（会先备份从站原文件到 `backup/eyeoko-<时间戳>/`）：

```bash
python3 deploy_mirror_patch.py --dry-run
python3 deploy_mirror_patch.py
```

回滚：把 `backup/eyeoko-<时间戳>/` 里的文件重新上传回从站 `/htdocs` 即可。

## 已知限制

- 同步有延迟（最长约 30 分钟 + GitHub 调度延迟），不是实时。
- 从站只读；所有上传、改名、删除、笔记/链接编辑都必须在主站完成。
- 主站单文件超过 10 MB 时从站可能放不下（InfinityFree 限制），同步会直接报错而不会静默跳过。
- 从站的下载计数会被下次同步覆盖为主站的数值。
- 主站 `db.json` 结构异常或清单为空时，脚本会中止，避免误清空从站（确需清空可加 `--allow-empty`）。

## 故障排查

| 现象 | 处理 |
|---|---|
| `缺少环境变量 ...` | 检查 `.env.local` 或仓库 Secrets |
| 上传后大小异常 | 该扩展名仍被主机改写；把该扩展名加进 `sync_disk.py` 的 `REWRITTEN_EXTS` |
| `从站 db.json 与预期不一致` | 从站可能被人改过或同步中途断连；重跑一次 |
| FTP 偶发断连 | 脚本内置一次整体重试；仍失败再手动重跑 |
