# Deployment checklist

The app is developed and tested locally only. Nothing here has been run in production. Use this as a checklist, not as a tested recipe.

## Web server
- The document root must be `public/`. Never serve the repository root: `.env`, `src/`, `migrations/` and `vendor/` would be exposed.
- Every request that is not an existing file under `public/` must go to `public/index.php`; static files live in `public/static/`. Without this, routes like `/accounts/login/` return the web server's own 404.
- **Apache:** `public/.htaccess` does it. It needs `mod_rewrite` enabled and `AllowOverride All` (at least FileInfo and Options) for the directory, for example:
  ```
  <Directory "/var/www/notebook/public">
    AllowOverride All
    Require all granted
  </Directory>
  ```
  The `.htaccess` also turns off directory listings. Its `php_flag` lines only apply under `mod_php`; with PHP-FPM set the PHP options in `php.ini` instead.
- **nginx** (with PHP-FPM; adjust the socket path):
  ```
  root /var/www/notebook/public;
  index index.php;
  location / { try_files $uri /index.php$is_args$args; }
  location ~ \.php$ {
    fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
  }
  ```
- `php -S` uses `public/router.php` instead; don't use it in production.
- Browser caching: the pages link CSS and JS with `?v=<file mtime>` (`View::asset`). ES module imports (`./tree.js`) can't carry a version, so static `.js` and `.css` files must be sent with `Cache-Control: no-cache` (the browser revalidates, 304 when unchanged). `public/.htaccess` does this on Apache (needs `mod_headers`); on nginx add `add_header Cache-Control no-cache;` for `/static/`. `public/router.php` does it for `php -S`.
- Static files served by the web server don't get the app's security headers. Add them there (at least `X-Content-Type-Options: nosniff`).
- The link preview needs the PHP `curl` and `gd` extensions (GD with JPEG, PNG, GIF and WebP support). GD decodes pictures from arbitrary linked pages, so keep the system image libraries (libpng, libjpeg, libwebp) patched; `memory_limit` should stay finite and outbound HTTP(S) access from the server (ADR 0015); without outbound access entries just have no card. Any logged-in user can make the server send GET requests to public hosts (30 per minute); the server's own IP is what those hosts see.
- PHP-FPM or similar: set `display_errors=Off`, `log_errors=On`, `expose_php=Off`, `zend.exception_ignore_args=On`, `post_max_size=2M` (see `php-dev.ini`). "Internal error" in a browser means the real error is in the PHP error log.
- To check a new server: run `php bin/migrate.php` (it prints connection errors directly) and `php -m` (needs `pdo_mysql` and `mbstring`; PHP 8.3 or newer).

## HTTPS and proxies
- Serve everything over HTTPS. Over HTTPS the app switches to the `__Host-session` cookie (`Secure`) and sends HSTS.
- Behind a reverse proxy that terminates TLS, set `TRUST_PROXY=1` **only if** the proxy sets `X-Forwarded-Proto` and `X-Forwarded-For` itself and strips them from client requests. The app uses the last value of each. Leave it at `0` otherwise: with `0` both headers are ignored and can't be spoofed.
- If clients arrive through a proxy and `TRUST_PROXY` is `0`, every client has the proxy's address, so the per-IP login limit is shared by everyone.

## Database
- Change the dev credentials (`notebook/notebook`, `root/root`) and don't publish the port.
- Use two MySQL users: one for migrations (DDL) and one for the running app with only `SELECT`, `INSERT`, `UPDATE`, `DELETE`.
- Run `php bin/migrate.php` on every deployment before switching traffic.
- Back up regularly with `php bin/backup.php [file]` (default `backups/notebook-<UTC time>.sql`, mode 0600, pure PHP, no `mysqldump` needed, consistent snapshot). The file holds password hashes and all notes: store it off the server and protect it. Restore into an empty database with `mysql <db> < file.sql` (it drops and recreates the tables). Notes are the only valuable data; `sessions` and `login_attempts` are in the dump too but can be dropped.
- InnoDB, `utf8mb4`. The app sets the connection time zone to UTC.

## Application
- `.env` holds the secrets and is not in version control.
- Run `php bin/migrate.php` on every deploy that adds a migration, before the new code serves requests (migration 004 adds `deleted_at`; the new code needs it).
- After the first deploy of the `no-cache` headers, browsers that cached JavaScript modules earlier need one hard reload.
- The only external host the browser may contact is `libraries.excalidraw.com`, and only to fetch a library file the user chose to add (CSP `connect-src`); remove it from `SecurityHeaders` if you do not want the Excalidraw library catalogue.
- Drawings load a 5 MB JavaScript bundle (`static/notes/vendor/excalidraw/`) the first time one is opened; enable gzip or brotli for `.js`, `.css` and `.woff2` in the web server. The fonts are served from the same folder; no CDN is used.
- Create users with `bin/create-user.php`; there is no signup. Enforce a password policy yourself (the script only refuses an empty password).
- Expired sessions and old login attempts are removed lazily while the app runs; no cron job is needed.
- Add rate limiting at the proxy too: the app limits login attempts, but not other requests, and every login attempt costs an Argon2id hash.

## Not done yet
HTTPS configuration, a production web server config, log rotation and monitoring, a CSP without `'unsafe-inline'` for styles (CodeMirror needs a nonce), and a password-change page.
