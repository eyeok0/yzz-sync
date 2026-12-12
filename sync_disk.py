#!/usr/bin/env python3
"""主从单向同步：eve.yzz.me（主站，可写） -> eyeoko.free.nf（从站，只读镜像）

只依赖 Python 标准库（ftplib），可在本机或 GitHub Actions 的 ubuntu runner 上直接运行。

同步顺序：
  1. 读取主站 data/db.json，收集所有被引用的文件（storage 名 + 大小）
  2. 把缺失/大小不一致的文件传到从站 files/（先文件）
  3. 备份从站旧 db.json，再原子替换为新的 db.json（后清单）
  4. 删除从站 files/ 里不再被引用的旧存储文件
  5. 校验：回读从站 db.json 与主站逐字节一致；--verify 时回读上传的文件比对 sha256

用法：
  export MASTER_HOST=ftpupload.net MASTER_USER=... MASTER_PASS=...
  export MIRROR_HOST=ftp.infinityfree.com MIRROR_USER=... MIRROR_PASS=...
  python3 sync_disk.py --dry-run --verbose
  python3 sync_disk.py --verify --verbose
"""
from __future__ import annotations

import argparse
import hashlib
import io
import json
import os
import posixpath
import re
import sys
import time
from ftplib import FTP, all_errors

STORAGE_RE = re.compile(r"^[0-9a-f]{16}\.[A-Za-z0-9]+(?:\.dat)?$")
# InfinityFree 会对 FTP 上传的位图做服务端重压缩（按扩展名判断）。
# 从站上把这类文件存成 <原名>.dat 可原样保留字节，下载时 download.php 仍按显示名给 Content-Type。
REWRITTEN_EXTS = {
    "png", "jpg", "jpeg", "jpe", "gif", "webp", "bmp", "ico",
    "tif", "tiff", "avif", "heic", "heif",
}
DEFAULT_MASTER_ROOT = "/htdocs"
DEFAULT_MIRROR_ROOT = "/htdocs"
DB_PATH = "data/db.json"
DB_BAK = "data/db.json.bak"
DB_TMP = "data/db.json.tmp"
FILES_DIR = "files"


def log(msg: str) -> None:
    print(msg, flush=True)


def load_env_file(path: str) -> None:
    """读取 KEY=VALUE 形式的本地 env 文件（已存在的环境变量优先）。"""
    if not os.path.isfile(path):
        return
    with open(path, "r", encoding="utf-8") as fh:
        for line in fh:
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, _, value = line.partition("=")
            key = key.strip()
            value = value.strip().strip('"').strip("'")
            if key and key not in os.environ:
                os.environ[key] = value


def required_env(name: str) -> str:
    value = os.environ.get(name, "").strip()
    if not value:
        raise SystemExit(f"缺少环境变量 {name}")
    return value


class Site:
    def __init__(self, label: str, host: str, user: str, password: str, root: str):
        self.label = label
        self.host = host
        self.user = user
        self.password = password
        self.root = root
        self.ftp: FTP | None = None

    def connect(self) -> None:
        last = None
        for attempt in range(1, 4):
            try:
                ftp = FTP()
                ftp.connect(self.host, 21, timeout=60)
                ftp.login(self.user, self.password)
                ftp.set_pasv(True)
                if self.root:
                    ftp.cwd(self.root)
                self.ftp = ftp
                return
            except Exception as exc:  # noqa: BLE001
                last = exc
                log(f"  [{self.label}] 连接失败（第 {attempt} 次）：{exc}")
                time.sleep(2 * attempt)
        raise RuntimeError(f"[{self.label}] 无法连接 {self.host}：{last}")

    def close(self) -> None:
        if self.ftp is not None:
            try:
                self.ftp.quit()
            except Exception:  # noqa: BLE001
                try:
                    self.ftp.close()
                except Exception:  # noqa: BLE001
                    pass
            self.ftp = None

    def list_sizes(self, path: str) -> dict[str, int]:
        """列出目录下的文件及大小（跳过子目录）。"""
        assert self.ftp is not None
        result: dict[str, int] = {}
        try:
            names = self.ftp.nlst(path)
        except all_errors as exc:
            message = str(exc)
            if "550" in message:  # 目录不存在或为空
                return result
            raise
        for full in names:
            base = posixpath.basename(full.rstrip("/"))
            if base in (".", ".."):
                continue
            try:
                size = self.ftp.size(full)
            except all_errors:
                continue  # 目录没有 SIZE
            if isinstance(size, int):
                result[base] = size
        return result

    def download(self, path: str) -> bytes:
        assert self.ftp is not None
        buf = io.BytesIO()
        self.ftp.retrbinary("RETR " + path, buf.write)
        return buf.getvalue()

    def upload(self, path: str, data: bytes) -> None:
        assert self.ftp is not None
        self.ftp.voidcmd("TYPE I")
        self.ftp.storbinary("STOR " + path, io.BytesIO(data))

    def size(self, path: str) -> int | None:
        assert self.ftp is not None
        try:
            return self.ftp.size(path)
        except all_errors:
            return None

    def delete(self, path: str) -> None:
        assert self.ftp is not None
        self.ftp.delete(path)

    def rename(self, src: str, dst: str) -> None:
        assert self.ftp is not None
        try:
            self.ftp.rename(src, dst)
        except all_errors:
            # 部分主机不支持覆盖式 rename：先删目标再改名
            try:
                self.ftp.delete(dst)
            except all_errors:
                pass
            self.ftp.rename(src, dst)

    def exists(self, path: str) -> bool:
        return self.size(path) is not None


def mirror_storage_name(storage: str) -> str:
    ext = storage.rsplit(".", 1)[-1].lower() if "." in storage else ""
    return storage + ".dat" if ext in REWRITTEN_EXTS else storage


def build_mirror_db(db: dict) -> dict:
    """复制主站清单，把会被主机改写的文件指向从站上的 .dat 存储名。"""
    mirror_db = json.loads(json.dumps(db))  # deep copy

    def walk(node: dict) -> None:
        for child in node.get("children") or []:
            if not isinstance(child, dict):
                continue
            if child.get("type") == "file" and isinstance(child.get("storage"), str):
                child["storage"] = mirror_storage_name(child["storage"])
            elif child.get("type") == "dir":
                walk(child)

    walk(mirror_db)
    return mirror_db


def dump_db(db: dict) -> bytes:
    # 与 PHP 的 JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT 风格一致
    return json.dumps(db, ensure_ascii=False, indent=4, separators=(",", ": ")).encode("utf-8")


def collect_referenced(node: dict, out: dict[str, int]) -> None:
    for child in node.get("children") or []:
        if not isinstance(child, dict):
            continue
        if child.get("type") == "file":
            storage = child.get("storage")
            if not isinstance(storage, str) or not storage:
                raise RuntimeError(f"db.json 中文件节点缺少 storage：{child.get('name')!r}")
            if "/" in storage or "\\" in storage:
                raise RuntimeError(f"storage 字段包含路径，拒绝同步：{storage!r}")
            size = child.get("size")
            out[storage] = int(size) if isinstance(size, (int, float)) else -1
        elif child.get("type") == "dir":
            collect_referenced(child, out)


def sha256(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def human(n: int) -> str:
    for unit in ("B", "KB", "MB", "GB"):
        if abs(n) < 1024 or unit == "GB":
            return f"{n:.0f} {unit}" if unit == "B" else f"{n:.1f} {unit}"
        n /= 1024
    return str(n)


def build_sites() -> tuple[Site, Site]:
    master = Site(
        "主站",
        required_env("MASTER_HOST"),
        required_env("MASTER_USER"),
        required_env("MASTER_PASS"),
        os.environ.get("MASTER_ROOT") or DEFAULT_MASTER_ROOT,
    )
    mirror = Site(
        "从站",
        required_env("MIRROR_HOST"),
        required_env("MIRROR_USER"),
        required_env("MIRROR_PASS"),
        os.environ.get("MIRROR_ROOT") or DEFAULT_MIRROR_ROOT,
    )
    return master, mirror


def run(args: argparse.Namespace) -> None:
    master, mirror = build_sites()

    log(f"连接主站 {master.host}{master.root} ...")
    master.connect()
    log(f"连接从站 {mirror.host}{mirror.root} ...")
    mirror.connect()

    try:
        db_bytes = master.download(DB_PATH)
        try:
            db = json.loads(db_bytes.decode("utf-8"))
        except Exception as exc:  # noqa: BLE001
            raise RuntimeError(f"主站 db.json 解析失败，已中止：{exc}") from exc
        if not isinstance(db, dict) or db.get("type") != "dir":
            raise RuntimeError("主站 db.json 结构异常（根节点不是 dir），已中止")

        referenced: dict[str, int] = {}
        collect_referenced(db, referenced)
        total = sum(max(size, 0) for size in referenced.values())
        log(
            f"主站清单：{len(referenced)} 个文件，共 {human(total)}；"
            f"笔记 {len(db.get('notes') or [])} 条，链接 {len(db.get('links') or [])} 条"
        )
        if not referenced:
            log("警告：主站没有任何文件。为防止误清空从站，已中止（如确需清空请加 --allow-empty）。")
            if not args.allow_empty:
                raise SystemExit(2)

        # 从站上的实际存储名（图片类加 .dat，避免被 InfinityFree 重压缩）
        mirror_referenced = {mirror_storage_name(k): v for k, v in referenced.items()}
        mirror_db_bytes = dump_db(build_mirror_db(db))

        mirror_files = mirror.list_sizes(FILES_DIR)

        to_upload: list[tuple[str, str]] = []
        for storage, expected in sorted(referenced.items()):
            target = mirror_storage_name(storage)
            m_size = mirror_files.get(target)
            if m_size is not None and (expected < 0 or m_size == expected):
                log(f"  跳过 {target}（从站已有，{human(m_size)}）")
                continue
            if m_size is None:
                log(f"  待上传 {storage} -> {target}（从站缺失）")
            else:
                log(f"  待上传 {storage} -> {target}（大小不同：主站 {human(expected)} / 从站 {human(m_size)}）")
            to_upload.append((storage, target))

        db_changed = True
        try:
            mirror_db = mirror.download(DB_PATH)
            db_changed = mirror_db != mirror_db_bytes
        except all_errors:
            mirror_db = b""

        orphans = []
        if not args.no_delete:
            keep = set(mirror_referenced) | {".htaccess"}
            for name, size in sorted(mirror_files.items()):
                if name in keep:
                    continue
                if name == ".htaccess":
                    continue
                if STORAGE_RE.match(name):
                    orphans.append((name, size))
                else:
                    log(f"  保留未知文件 {name}（不符合存储文件命名，不动）")

        if db_changed:
            log("从站 db.json 需要更新")
        else:
            log("从站 db.json 已与主站一致")

        if not to_upload and not db_changed and not orphans:
            log("没有需要同步的内容，结束。")
            return

        if args.dry_run:
            if orphans:
                log("将删除的从站旧文件：")
                for name, size in orphans:
                    log(f"  - {name}（{human(size)}）")
            log("干跑模式：未做任何修改。")
            return

        # 1) 先传文件
        uploaded: list[tuple[str, str]] = []
        for storage, target in to_upload:
            data = master.download(f"{FILES_DIR}/{storage}")
            expected = referenced[storage]
            if expected >= 0 and len(data) != expected:
                raise RuntimeError(
                    f"主站文件 {storage} 实际大小 {len(data)} 与 db.json 记录 {expected} 不一致"
                )
            mirror.upload(f"{FILES_DIR}/{target}", data)
            remote_size = mirror.size(f"{FILES_DIR}/{target}")
            if remote_size != len(data):
                raise RuntimeError(
                    f"从站 {target} 上传后大小异常：本地 {len(data)} / 远端 {remote_size}"
                    f"（若为 InfinityFree 的文件改写，请检查内容）"
                )
            digest = sha256(data)
            log(f"  已上传 {target}（{human(len(data))}，sha256 {digest[:12]}…）")
            uploaded.append((target, digest))

        # 2) 备份旧 db.json，再原子替换
        if db_changed:
            if mirror_db:
                mirror.upload(DB_BAK, mirror_db)
                log("  已备份从站旧清单到 data/db.json.bak")
            mirror.upload(DB_TMP, mirror_db_bytes)
            mirror.rename(DB_TMP, DB_PATH)
            log("  已更新从站 data/db.json")

        # 3) 清理不再被引用的旧文件
        for name, size in orphans:
            if mirror.exists(f"{FILES_DIR}/{name}"):
                mirror.delete(f"{FILES_DIR}/{name}")
                log(f"  已删除从站旧文件 {name}（{human(size)}）")

        # 4) 校验
        remote_db = mirror.download(DB_PATH)
        if remote_db != mirror_db_bytes:
            raise RuntimeError("校验失败：从站 db.json 与预期内容不一致")
        log("校验通过：从站 db.json 与预期清单逐字节一致")

        if args.verify:
            for target, digest in uploaded:
                again = sha256(mirror.download(f"{FILES_DIR}/{target}"))
                if again != digest:
                    raise RuntimeError(
                        f"校验失败：从站 {target} 内容与主站不同"
                        f"（本地 {digest[:12]}… / 从站 {again[:12]}…），可能被主机改写"
                    )
                log(f"  校验通过 {target}")
            if uploaded:
                log("校验通过：本次上传文件内容与主站一致")
    finally:
        master.close()
        mirror.close()


def main() -> None:
    parser = argparse.ArgumentParser(description="eve.yzz.me -> eyeoko.free.nf 主从镜像同步")
    parser.add_argument("--dry-run", action="store_true", help="只比对，不做任何修改")
    parser.add_argument("--verify", action="store_true", help="上传后回读文件比对 sha256（较慢）")
    parser.add_argument("--no-delete", action="store_true", help="不删除从站多余的旧文件")
    parser.add_argument("--allow-empty", action="store_true", help="允许主站清单为空（会清空从站）")
    parser.add_argument("--env-file", default=".env.local", help="本地凭据文件，默认 .env.local")
    parser.add_argument("--verbose", action="store_true")
    args = parser.parse_args()

    load_env_file(args.env_file)
    if not args.verbose:
        # 默认也会输出摘要；--verbose 预留给后续更细的日志
        pass

    # 整体失败时重试一次（FTP 偶发断连）
    for attempt in (1, 2):
        try:
            run(args)
            return
        except SystemExit:
            raise
        except Exception as exc:  # noqa: BLE001
            log(f"同步失败（第 {attempt} 次）：{exc}")
            if attempt == 2:
                raise
            log("5 秒后重试一次 ...")
            time.sleep(5)


if __name__ == "__main__":
    main()
