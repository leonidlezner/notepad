# 15. Link previews in feed entries

Status: accepted

## Context
Feed entries (ADR 0014) are Markdown, and the first link of an entry gets a preview card (site name, title, description). Browsers cannot read another site's title because of CORS, so the server has to fetch the page. This is the first outbound request of the app, made for a URL a user typed: a server-side request forgery (SSRF) risk.

## Decision
- **Route:** `POST /api/link-preview/` `{"url"}` answers `{title, description, site}` (empty strings when nothing could be fetched; a failed fetch is not an error). Check order as everywhere: 401, 403, 405, validation, then the work. 30 requests per user and minute (`link_preview_hits`, migration 008), 429 beyond that.
- **Fetch rules (`LinkPreview\PageFetcher`):** only `http` and `https`, port 80 or 443, no credentials in the URL. Every address the host resolves to must be public (`AddressPolicy`: no loopback, private, link-local, CGNAT, multicast, reserved, unique-local, mapped, 6to4 or NAT64 ranges). Every redirect (at most 3) is checked again. Host names must be plain ASCII labels (no percent escapes or Unicode), so PHP and curl read the same host. The connection is pinned to the checked address with `CURLOPT_CONNECT_TO` (whatever name curl derives from the URL), and `CURLOPT_PREREQFUNCTION` aborts unless curl connected to exactly that public address, so DNS cannot change between check and request. Proxies from the environment are switched off. About 4 s in total (one deadline over all hops; the host lookup before each hop is not part of it), 512 KB, HTML content types only, no cookies and no authorization header, a fixed user agent.
- **Parsing (`PageParser`):** `og:title` or `<title>`, `og:description` or `description`, `og:site_name` or the host. Tolerant regex parsing, output is plain text (tags removed, entities decoded, whitespace collapsed), cut to 200, 400 and 200 characters.
- **Stored in the entry:** `preview {url, title, description, site}`, written when the entry is posted or updated and never fetched again. The server does not look inside it. The browser builds the card with `textContent`, uses `url` only when it is `http(s)`, and opens it with `target="_blank" rel="noopener noreferrer"`.
- **Markdown:** entry text goes through the same pipeline as the Markdown preview (marked, DOMPurify with `<style>` forbidden, highlighting). Links open in a new tab. Images stay blocked by the CSP (`img-src 'self' data:`).
- **No images in cards:** showing a remote image would need an image proxy (another SSRF surface) or a looser CSP. Dropped for now.

## Considered options
Fetching in the browser fails on CORS. Fetching previews every time a feed opens would be slow, would change over time and would make the server call out on every view. A third-party preview service would send our users' links to someone else.

## Consequences
The server needs outbound HTTPS access and the PHP `curl` extension. A deployment behind a firewall that blocks outbound requests simply shows entries without cards. The fetch runs inside the web request (at most about 4 s plus redirects' share of the same budget).
