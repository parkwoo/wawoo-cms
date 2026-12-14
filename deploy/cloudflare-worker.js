/**
 * Cloudflare Worker in front of an R2 bucket that holds the static `dist/` tree.
 *
 * Why: R2 is object storage. It does not append `index.html` for a directory,
 * add `.html`, or provide a last-resort fallback — so `/post/hello` and
 * `/about` would 404 even though `post/hello/index.html` exists, and an unknown
 * path would return R2's raw error instead of the site's 404 page.
 *
 * Deploy (see docs/DEPLOY-R2.md):
 *   - bind your bucket as `BUCKET` (wrangler: [[r2_buckets]] binding = "BUCKET")
 *   - route the domain (e.g. example.com/*) to this Worker.
 *
 * No build step; plain ES module.
 */

const NO_CACHE_FILES = new Set(["index.html", "404.html", "sitemap.xml", "robots.txt"]);

function cacheControlFor(key) {
  const name = key.split("/").pop() || "";
  if (NO_CACHE_FILES.has(name) || key.endsWith(".html") || key.endsWith(".xml")) {
    return "no-cache";
  }
  return "public, max-age=3600";
}

async function respondWith(object, key, status = 200) {
  const headers = new Headers();
  // Preserve the Content-Type/CacheControl stored on the object by the uploader.
  object.writeHttpMetadata(headers);
  headers.set("ETag", object.httpEtag);
  headers.set("Cache-Control", headers.get("Cache-Control") || cacheControlFor(key));
  return new Response(object.body, { status, headers });
}

export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    let path = decodeURIComponent(url.pathname);
    if (path === "") path = "/";

    // Candidate object keys, most specific first.
    const candidates = [];
    if (path.endsWith("/")) {
      candidates.push(path + "index.html");
    } else {
      candidates.push(path); // exact object (assets, sitemap.xml, ...)
      candidates.push(path + "/index.html"); // clean URL -> directory index
      candidates.push(path + ".html"); // extensionless -> .html
    }

    for (const candidate of candidates) {
      const key = candidate.replace(/^\/+/, "");
      if (key === "") continue;
      const object = await env.BUCKET.get(key);
      if (object !== null) {
        return respondWith(object, key, 200);
      }
    }

    // Last-resort fallback: the site's own 404 document.
    const notFound = await env.BUCKET.get("404.html");
    if (notFound !== null) {
      const res = await respondWith(notFound, "404.html", 404);
      return res;
    }
    return new Response("Not found", { status: 404 });
  },
};
