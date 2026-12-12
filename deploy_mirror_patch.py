#!/usr/bin/env python3
"""把本仓库 mirror/ 下的只读镜像补丁上传到从站（eyeoko.free.nf）。

用法：
  export MIRROR_HOST=ftp.infinityfree.com MIRROR_USER=... MIRROR_PASS=...
  python3 deploy_mirror_patch.py --dry-run
  python3 deploy_mirror_patch.py

上传前会把从站现有文件下载到 backup/eyeoko-<时间戳>/，方便回滚。
"""
from __future__ import annotations

import argparse
import os
import shutil
import time

from sync_disk import Site, load_env_file, required_env

FILES = ["config.php", "lib.php", "index.php", "action.php"]


def main() -> None:
    parser = argparse.ArgumentParser(description="部署只读镜像补丁到从站")
    parser.add_argument("--dry-run", action="store_true")
    parser.add_argument("--env-file", default=".env.local")
    args = parser.parse_args()

    load_env_file(args.env_file)
    site = Site(
        "从站",
        required_env("MIRROR_HOST"),
        required_env("MIRROR_USER"),
        required_env("MIRROR_PASS"),
        os.environ.get("MIRROR_ROOT") or "/htdocs",
    )
    site.connect()
    stamp = time.strftime("%Y%m%d-%H%M%S")
    backup_dir = os.path.join("backup", f"eyeoko-{stamp}")

    try:
        for name in FILES:
            local = os.path.join("mirror", name)
            if not os.path.isfile(local):
                raise SystemExit(f"缺少本地文件 {local}")
            if args.dry_run:
                print(f"[干跑] 将上传 {name}（{os.path.getsize(local)} 字节）")
                continue
            os.makedirs(backup_dir, exist_ok=True)
            try:
                remote_old = site.download(name)
                with open(os.path.join(backup_dir, name), "wb") as fh:
                    fh.write(remote_old)
                print(f"已备份从站 {name} -> {backup_dir}/{name}")
            except Exception as exc:  # noqa: BLE001
                print(f"跳过备份 {name}（读取失败：{exc}）")
            with open(local, "rb") as fh:
                data = fh.read()
            site.upload(name, data)
            size = site.size(name)
            if size != len(data):
                raise SystemExit(f"上传 {name} 后大小异常：{size} != {len(data)}")
            print(f"已上传 {name}（{len(data)} 字节）")
        if args.dry_run:
            print("干跑模式：未做任何修改。")
        else:
            print(f"完成。备份目录：{backup_dir}")
    finally:
        site.close()


if __name__ == "__main__":
    main()
