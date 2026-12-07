# 3. Security model

Status: accepted

## Context
The app is a private multi-user notebook. Users can only see their own data, accounts are created by an admin, and the page renders user-written Markdown. A security review of the PHP rewrite produced the rules below.

## Decision
- **Sessions** live in MySQL (`sessions` table), not in PHP's file sessions. The cookie holds 256 random bits; only its SHA-256 is stored. The id is regenerated at login. Logged-in sessions expire after 14 days idle and 30 days after login; sessions started with "Keep me logged in" (`sessions.remember`, migration 007) expire after 30 days idle and 90 days after login, and their cookie is persistent (`Max-Age` 90 days), while other cookies are browser-session cookies; anonymous ones (needed for the login form's CSRF token) after 60 minutes, capped at 10,000 rows. Password changes and user deletion delete the sessions. Logout also sends `Clear-Site-Data: "cache", "storage"`.
- **Cookie:** `HttpOnly`, `SameSite=Lax`. Over HTTPS it is named `__Host-session` (`Secure`, `Path=/`, no `Domain`) and only that name is accepted there.
- **CSRF:** a per-session token, sent in the `X-CSRF-Token` header or the `csrf_token` form field, compared with `hash_equals`. All methods except GET, HEAD and OPTIONS are covered. The order is login (401), CSRF (403), method (405).
- **Authorization:** every query is scoped to the owner. Another user's item looks exactly like a missing one (404).
- **Usernames** must be valid UTF-8, 1 to 150 characters, without control or invisible characters (`Username::normalize`). MySQL's collation ignores such characters, so lookalike names are refused everywhere.
- **Passwords** use Argon2id (bcrypt as a fallback). Unknown usernames are checked against a fixed dummy hash, so timing doesn't reveal which names exist.
- **Login throttling:** each attempt is recorded before the password is checked. More than 5 attempts per username and IP, or 20 per IP, in 15 minutes give 429. Names that break the username rule count under a hashed key.
- **Proxies:** `X-Forwarded-Proto` and `X-Forwarded-For` are only believed when `TRUST_PROXY=1`.
- **Output:** templates escape with `View::e()`. The Markdown preview goes through DOMPurify (with `<style>` forbidden). Tree labels use `textContent`.
- **Headers:** `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`, a CSP (`script-src 'self'`, inline styles allowed for CodeMirror, `connect-src` only `'self'` and `https://libraries.excalidraw.com` for adding an Excalidraw library, ADR 0013, `frame-src` only `https://www.youtube-nocookie.com` for the YouTube player in feed entries, ADR 0015), `Cache-Control: no-store`, and HSTS over HTTPS.
- **Errors:** PHP errors are never shown to clients. A failed startup answers a plain 500 with the security headers. Requests over 2 MiB get 413.
- **Outbound requests:** only the link preview fetch (`POST /api/link-preview/`, ADR 0015). It accepts public addresses only, checks every redirect, pins the connection to the checked address, and is limited in time, size and rate (30 per user and minute).
- **Accounts** are created on the command line only. There is no signup, web admin or password reset.

## Consequences
Passwords can't be changed from the UI yet, and the CSP still allows inline styles. Production hardening beyond the app (TLS, proxy rate limits, database users) is in `docs/deployment.md`.
