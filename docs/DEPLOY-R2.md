# Deploying wawoo-cms to Cloudflare R2

wawoo-cms can be served as a **static site** from a Cloudflare R2 bucket, with a
Cloudflare Worker in front for clean URLs. Content stays git-as-source-of-truth
(`posts/`, `pages/`); rendering happens at **build time** instead of per request.

```
browser ──▶ Cloudflare (Worker + DNS) ──▶ R2 bucket (dist/**)
                                          └─ /404.html fallback
          dynamic features (admin, contact, comments, publish) ──▶ backend API
```

R2 is object storage: it does **not** serve `index.html` for a directory, add
`.html`, or fall back on an unknown path. The Worker
(`deploy/cloudflare-worker.js`) provides those behaviours — a raw bucket with no
Worker will 404 on `/post/<slug>` and `/about`.

## 1. Build the static tree

```bash
php bin/wawoo build:static --base-url https://example.com/
# or: php bin/build-static.php --base-url https://example.com/ --out dist
```

`--base-url` pins the canonical origin used for `canonical`, OpenGraph and asset
URLs. Omit it to use whatever `BASE_URL` the local config defines (fine for a
local check). Output:

```
dist/
├── index.html  page/2/index.html
├── post/<slug>/index.html   <page>/index.html
├── cat/<x>/index.html  tag/<x>/index.html
├── ja/post/<slug>/index.html          # translations, only when index.ja.md exists
├── sitemap.xml  robots.txt  rss.xml  404.html  search-index.json
├── themes/<theme>/assets/**
└── posts/<slug>/**  pages/<slug>/**  uploads/**
```

Preview locally:

```bash
php -S 127.0.0.1:8801 router.php     # the dynamic app (source of truth for a rebuild)
# or serve the exported tree to sanity-check links:
php -S 127.0.0.1:8088 -t dist/
```

## 2. Create the bucket and upload

Create an R2 bucket and an S3 API token (Account → R2 → Manage API tokens →
Object Read & Write). Then:

```bash
export R2_ACCOUNT_ID=...
export R2_ACCESS_KEY_ID=...
export R2_SECRET_ACCESS_KEY=...
export R2_BUCKET=wawoo-cms
export R2_PUBLIC_BASE=https://example.com

python3 bin/deploy_r2.py            # dry-run: lists every PUT
python3 bin/deploy_r2.py --yes      # uploads
```

- Dry-run by default; `index.html` is uploaded **last** so a partial run cannot
  leave a broken root pointer.
- Env prefixes `R2_*` and `NW_R2_*` are both accepted (matches existing tooling).
- `pip install boto3` is required only for a real upload.

## 3. Front the bucket with the Worker

```bash
cd deploy
cp wrangler.toml.example wrangler.toml   # edit name/domain/bucket
npx wrangler deploy
```

The Worker resolves, in order: exact object → `<path>/index.html` →
`<path>.html`, and falls back to `404.html`. It preserves the `Content-Type` and
`Cache-Control` set at upload time.

## 4. Dynamic features (backend)

Interactive features are **not** in the static tree; they live behind the backend
API and are out of scope of the static export:

| Feature | Where |
|---|---|
| admin console, TOTP, CSRF | backend `/admin` |
| contact form, comments | backend `/api/*` |
| scheduled publish | backend cron/Worker cron → rebuild + redeploy |
| media upload | backend → R2 (s3 plugin) |

Publishing flow: edit content → `php bin/wawoo build:static` →
`python3 bin/deploy_r2.py --yes` (wire this into cron/CI for scheduled posts).

## Notes / gotchas

- R2 has no SPA fallback and no directory-index: keep the Worker in front.
- Keep uploaded HTML `no-cache` (the deployer sets this) so content updates
  appear immediately; hash asset filenames at build time later to allow long
  `immutable` caching for assets.
- The build hits the real `router.php` over HTTP, so plugin-rendered pages
  (`sitemap.xml`, `robots.txt`, `rss`) are captured only when those plugins are
  enabled.
