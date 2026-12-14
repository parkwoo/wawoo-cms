#!/usr/bin/env python3
"""Upload the static `dist/` tree to Cloudflare R2 (S3-compatible).

Dry-run by default; pass --yes to actually upload.

Env (either prefix works, to match existing wawoo/nextwave conventions):
  R2_ACCOUNT_ID / NW_R2_ACCOUNT_ID
  R2_ACCESS_KEY_ID / NW_R2_ACCESS_KEY_ID
  R2_SECRET_ACCESS_KEY / NW_R2_SECRET_ACCESS_KEY
  R2_BUCKET / NW_R2_BUCKET            (default: wawoo-cms)
  R2_PREFIX / NW_R2_PREFIX            (default: "")
  R2_PUBLIC_BASE                      (e.g. https://example.com) — for printing URLs

IMPORTANT — R2 is object storage and has NO SPA/extension fallback: an unknown
path returns 404, and /post/foo does NOT resolve to post/foo/index.html by
itself. Put a Cloudflare Worker (deploy/cloudflare-worker.js) in front of the
bucket. index.html is uploaded LAST so a partial run cannot leave a broken
pointer. See docs/DEPLOY-R2.md.
"""
from __future__ import annotations

import argparse
import mimetypes
import os
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
DIST = ROOT / "dist"

CACHE_NO_CACHE = "no-cache"
# TODO: hash asset filenames at build time -> "public, max-age=31536000, immutable"
CACHE_DEFAULT = "public, max-age=3600"
CACHE_BY_NAME = {
    "index.html": CACHE_NO_CACHE,
    "404.html": CACHE_NO_CACHE,
    "sitemap.xml": CACHE_NO_CACHE,
    "robots.txt": CACHE_NO_CACHE,
}


def env(*names: str, default: str | None = None) -> str | None:
    for name in names:
        value = os.environ.get(name)
        if value:
            return value
    return default


def content_type(path: Path) -> str:
    ctype = mimetypes.guess_type(str(path))[0] or "application/octet-stream"
    if ctype.startswith("text/") or ctype.endswith(("json", "xml", "javascript")):
        return f"{ctype}; charset=utf-8"
    return ctype


def cache_for(path: Path) -> str:
    return CACHE_BY_NAME.get(path.name, CACHE_DEFAULT)


def files_in_order() -> list[Path]:
    files = sorted(p for p in DIST.rglob("*") if p.is_file())
    # every index.html last (atomic-ish); the root index.html very last.
    files.sort(key=lambda p: (p.name == "index.html", str(p)))
    files.sort(key=lambda p: (p.parent == DIST and p.name == "index.html"))
    return files


def key_for(path: Path, prefix: str) -> str:
    rel = str(path.relative_to(DIST))
    return f"{prefix}/{rel}" if prefix else rel


def main() -> int:
    global DIST
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--yes", action="store_true", help="actually upload (default: dry-run)")
    parser.add_argument("--dist", default=str(DIST), help="static tree to upload (default: dist/)")
    parser.add_argument("--bucket", default=env("R2_BUCKET", "NW_R2_BUCKET", default="wawoo-cms"))
    parser.add_argument("--prefix", default=env("R2_PREFIX", "NW_R2_PREFIX", default=""))
    args = parser.parse_args()

    DIST = Path(args.dist).resolve()
    if not DIST.is_dir():
        print(f"dist dir not found: {DIST} (run: php bin/build-static.php)", file=sys.stderr)
        return 2

    files = files_in_order()
    print(f"target bucket={args.bucket} prefix='{args.prefix or ''}' files={len(files)} source={DIST}")
    for path in files:
        print(
            f"  PUT {key_for(path, args.prefix):42s} "
            f"type={content_type(path):34s} cache={cache_for(path)}"
        )

    if not args.yes:
        print("\n[dry-run] nothing uploaded. Re-run with --yes to upload.")
        return 0

    try:
        import boto3  # type: ignore
    except ImportError:
        print("boto3 is required for upload: pip install boto3", file=sys.stderr)
        return 2

    account = env("R2_ACCOUNT_ID", "NW_R2_ACCOUNT_ID")
    if not account:
        print("R2_ACCOUNT_ID / NW_R2_ACCOUNT_ID is required for upload", file=sys.stderr)
        return 2

    s3 = boto3.client(
        "s3",
        endpoint_url=f"https://{account}.r2.cloudflarestorage.com",
        aws_access_key_id=env("R2_ACCESS_KEY_ID", "NW_R2_ACCESS_KEY_ID"),
        aws_secret_access_key=env("R2_SECRET_ACCESS_KEY", "NW_R2_SECRET_ACCESS_KEY"),
        region_name="auto",
    )
    for path in files:
        key = key_for(path, args.prefix)
        s3.upload_file(
            str(path),
            args.bucket,
            key,
            ExtraArgs={"ContentType": content_type(path), "CacheControl": cache_for(path)},
        )
        print("uploaded", key)

    public_base = env("R2_PUBLIC_BASE")
    print("done." + (f" public base: {public_base}" if public_base else ""))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
