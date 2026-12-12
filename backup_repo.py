#!/usr/bin/env python3
"""把主站（eve.yzz.me）的 data/db.json + files/ 完整备份到私有 GitHub 仓库。

主机商不提供备份、且可无预警删除数据，所以这里每轮同步后额外留一份站外副本。
只依赖 Python 标准库 + 本机 git。

环境变量：
  MASTER_HOST / MASTER_USER / MASTER_PASS / MASTER_ROOT   主站 FTP
  BACKUP_TOKEN                                             GitHub token（需 repo 权限）
  BACKUP_REPO                                              形如 owner/repo
  BACKUP_BRANCH                                            默认 main
"""
from __future__ import annotations

import argparse
import base64
import os
import shutil
import subprocess
import tempfile

from sync_disk import Site, load_env_file, required_env, log


def git(args: list[str], cwd: str | None = None, token: str | None = None) -> str:
    env = dict(os.environ)
    if token:
        # 用 token 走 https 认证；token 只进环境变量，不进命令行参数
        basic = base64.b64encode(b"x-access-token:" + token.encode()).decode()
        env["GIT_CONFIG_COUNT"] = "1"
        env["GIT_CONFIG_KEY_0"] = "http.extraheader"
        env["GIT_CONFIG_VALUE_0"] = f"Authorization: Basic {basic}"
    proc = subprocess.run(
        ["git", "-c", "core.quotepath=false"] + args,
        cwd=cwd, env=env, capture_output=True, text=True,
    )
    if proc.returncode != 0:
        raise RuntimeError(f"git {' '.join(args)} 失败：{proc.stderr.strip()}")
    return proc.stdout


def download_master(site: Site, stage: str) -> int:
    """把主站 data/db.json 与 files/ 下载到 stage 目录，返回文件数。"""
    os.makedirs(os.path.join(stage, "data"), exist_ok=True)
    os.makedirs(os.path.join(stage, "files"), exist_ok=True)

    db = site.download("data/db.json")
    with open(os.path.join(stage, "data", "db.json"), "wb") as fh:
        fh.write(db)

    count = 0
    for name in sorted(site.list_sizes("files")):
        if name == ".htaccess":
            continue
        data = site.download(f"files/{name}")
        with open(os.path.join(stage, "files", name), "wb") as fh:
            fh.write(data)
        count += 1
    return count


def _remote_has_branch(workdir: str, branch: str, token: str) -> bool:
    out = subprocess.run(
        ["git", "ls-remote", "--heads", "origin", branch],
        cwd=workdir, env=_git_env(token), capture_output=True, text=True,
    )
    return bool(out.stdout.strip())


def _git_env(token: str | None) -> dict:
    env = dict(os.environ)
    if token:
        basic = base64.b64encode(b"x-access-token:" + token.encode()).decode()
        env["GIT_CONFIG_COUNT"] = "1"
        env["GIT_CONFIG_KEY_0"] = "http.extraheader"
        env["GIT_CONFIG_VALUE_0"] = f"Authorization: Basic {basic}"
    return env


def update_repo(stage: str, token: str, repo: str, branch: str, workdir: str) -> str:
    url = f"https://github.com/{repo}.git"
    if os.path.isdir(os.path.join(workdir, ".git")):
        git(["remote", "set-url", "origin", url], cwd=workdir, token=token)
        if _remote_has_branch(workdir, branch, token):
            git(["fetch", "--depth", "1", "origin", branch], cwd=workdir, token=token)
            git(["checkout", "-B", branch, f"origin/{branch}"], cwd=workdir, token=token)
            git(["reset", "--hard", f"origin/{branch}"], cwd=workdir, token=token)
        # 远端还没有该分支（空仓库/首次）：保留本地分支，稍后直接推
    else:
        os.makedirs(workdir, exist_ok=True)
        try:
            git(["clone", "--depth", "1", "--branch", branch, url, workdir], token=token)
        except RuntimeError:
            # 仓库为空：本地初始化后推上去
            shutil.rmtree(workdir, ignore_errors=True)
            os.makedirs(workdir, exist_ok=True)
            git(["init", "-q", "-b", branch, workdir], token=token)
            git(["remote", "add", "origin", url], cwd=workdir, token=token)

    # 覆盖 data/db.json 与 files/
    dst_data = os.path.join(workdir, "data")
    dst_files = os.path.join(workdir, "files")
    os.makedirs(dst_data, exist_ok=True)
    os.makedirs(dst_files, exist_ok=True)
    shutil.copyfile(os.path.join(stage, "data", "db.json"), os.path.join(dst_data, "db.json"))
    # 清空旧 files 再拷，保证与主站一致（主站删掉的文件这里也会清掉）
    for f in os.listdir(dst_files):
        p = os.path.join(dst_files, f)
        if os.path.isfile(p):
            os.remove(p)
    for f in os.listdir(os.path.join(stage, "files")):
        shutil.copyfile(os.path.join(stage, "files", f), os.path.join(dst_files, f))

    git(["add", "-A"], cwd=workdir, token=token)
    changed = bool(git(["status", "--porcelain"], cwd=workdir, token=token).strip())
    if changed:
        git(["-c", "user.name=yzz-sync-backup",
             "-c", "user.email=yzz-sync-backup@users.noreply.github.com",
             "commit", "-q", "-m", "backup: 同步主站数据"], cwd=workdir, token=token)
    # 无论是否有新提交都推一次（无变化时 git 会报 up-to-date，属正常）
    git(["push", "origin", branch], cwd=workdir, token=token)
    return "pushed" if changed else "no-change"


def main() -> None:
    parser = argparse.ArgumentParser(description="备份主站数据到私有 GitHub 仓库")
    parser.add_argument("--env-file", default=".env.local")
    parser.add_argument("--workdir", default=os.path.join(tempfile.gettempdir(), "yzz-sync-backup-repo"))
    args = parser.parse_args()

    load_env_file(args.env_file)
    token = os.environ.get("BACKUP_TOKEN", "").strip()
    if not token:
        # 本机回退：读取统一存放的 GitHub token 文件
        tf = os.path.expanduser("~/.config/yzz-sync/github_token")
        if os.path.isfile(tf):
            token = open(tf).read().strip()
    if not token:
        raise SystemExit("缺少 BACKUP_TOKEN（环境变量或 ~/.config/yzz-sync/github_token）")
    repo = required_env("BACKUP_REPO")
    branch = os.environ.get("BACKUP_BRANCH") or "main"

    site = Site(
        "主站",
        required_env("MASTER_HOST"),
        required_env("MASTER_USER"),
        required_env("MASTER_PASS"),
        os.environ.get("MASTER_ROOT") or "/htdocs",
    )
    site.connect()
    stage = os.path.join(tempfile.gettempdir(), "yzz-sync-backup-stage")
    shutil.rmtree(stage, ignore_errors=True)
    try:
        n = download_master(site, stage)
        log(f"已从主站下载 {n} 个文件 + db.json")
        result = update_repo(stage, token, repo, branch, args.workdir)
        log("备份结果：" + ("无变化，跳过推送" if result == "no-change" else "已推送到私有仓库"))
    finally:
        site.close()
        shutil.rmtree(stage, ignore_errors=True)


if __name__ == "__main__":
    main()
