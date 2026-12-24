# iMarketing

A PHP 8.2+ and SQLite marketing planner with a protected admin workspace and a public presentation. No Composer, npm installation, asset build, or external service is required. Node.js 22+ is optional for the automated tests.

## Public GitHub Pages presentation

The `docs/` folder is a static public presentation exported from the **published snapshots in SQLite**. It includes the complete public layout, animations, glass panels, campaign details, charts, goals, audiences, calendar, and reviews. Draft plans, admin accounts, passwords, session tokens, and the SQLite file are never exported. GitHub Pages serves this public snapshot; the PHP admin panel and persistent database run under XAMPP or another PHP host.

To refresh the GitHub Pages presentation after publishing changes in the admin dashboard:

```powershell
Set-Location D:\htdocs\iMarketing
php scripts/export-pages.php
git add docs public scripts/export-pages.php README.md package.json .gitignore
git commit -m 'Refresh published marketing presentation'
git push origin main
```

Configure GitHub Pages to deploy from branch `main`, folder `/docs`. The snapshot is updated when exported and pushed; the local public website reads the live published database immediately. Do not upload `.env`, `var/`, or an SQLite database to GitHub. A GitHub Pages link cannot provide server-side admin authentication or editable database persistence.

## XAMPP setup

The installed project belongs at `D:\htdocs\iMarketing`. XAMPP's Apache document root is `D:/htdocs`, with `mod_rewrite` and `AllowOverride All` enabled. Enable PHP `pdo_sqlite`, `sqlite3`, `fileinfo`, and `mbstring` (already available in this environment).

1. Copy `.env.example` to `.env`. For XAMPP use `APP_ORIGIN=http://localhost`, `APP_BASE_PATH=/iMarketing`, and `APP_ENV=development`. Keep the database path at `./var/imarketing.sqlite`. `.env` is private, excluded from Git, and denied by Apache.
2. Supply bootstrap credentials only through private server-side process environment variables, then run `php scripts/setup.php`. For example, in PowerShell:

   ```powershell
   Set-Location D:\htdocs\iMarketing
   $env:ADMIN_USERNAME = '<your-admin-username>'
   $securePassword = Read-Host 'Initial admin password' -AsSecureString
   $env:ADMIN_INITIAL_PASSWORD = [System.Net.NetworkCredential]::new('', $securePassword).Password
   php scripts/setup.php
   Remove-Item Env:ADMIN_USERNAME, Env:ADMIN_INITIAL_PASSWORD
   Remove-Variable securePassword
   ```

   Setup refuses to overwrite an existing account. Passwords use PHP's bcrypt password hashing at cost 12; plaintext is never saved to the database. Bootstrap values must be removed after setup. No username or password is included in source files or `.env.example`.
3. Optionally run `php scripts/demo.php` in an empty planner. It creates example content as a **private draft**, without altering existing plans or publishing anything.
4. Start Apache in XAMPP. Open the [public page](http://localhost/iMarketing/) or [admin login](http://localhost/iMarketing/admin/login).

The admin dashboard is `/admin` relative to the configured application base path. To host it at the origin root (`https://your-domain/admin`), point the virtual host document root at this project and set `APP_BASE_PATH=`.

## Development server

```powershell
$env:APP_BASE_PATH = ''
$env:APP_ORIGIN = 'http://localhost:3000'
php -S 127.0.0.1:3000 router.php
```

Open `http://localhost:3000`. The development router exposes only the application and allowlisted public assets. It blocks direct access to database, scripts, configuration, tests, and migrations. Use Apache or a configured PHP web server for production.

## Publishing and editing

Choose a month in the admin header. Create and edit plans, goals, audiences, campaigns, calendar activities, budget items, and reviews in their sidebar sections. Search the current list and filter by status. The eye button shows all record details. Delete actions require confirmation. Closing an edited form asks whether to keep or discard edits, and leaving the page prompts for unsaved changes.

Monthly plans begin as drafts. **Preview & publish** renders the same public presentation from saved database records. Publishing requires a fresh preview of the current revision; any intervening edit invalidates that preview. The public API reads an atomic published snapshot in the same SQLite database. Further edits remain private until republished. Unpublishing immediately removes the public snapshot and preserves the draft records. Deleting a plan removes its child records and public snapshot. Deleting a campaign retains its calendar/budget records and clears their campaign link.

Brand name, description, tagline, validated image logo, and theme colors update globally and appear immediately on the public page. Use PNG, JPEG, or WebP logos up to 1 MB / 4096 × 4096 pixels. SVG uploads and external image URLs are intentionally not accepted. The public page has animated glass panels, campaign details, a monthly calendar, goals, budget charts, audiences, and reviews. Animations respect reduced-motion preferences.

All writes include the last known revision. Concurrent changes return HTTP 409 rather than overwriting somebody else's edits. Required fields, real calendar dates, start/end order, same-plan campaign relationships, amounts, currency, and month uniqueness are validated on the server. Campaign, activity, and review dates must fall within the selected month. Create a new plan to move records to a different month.

## Budget calculations

Money is stored as integer cents, including JPY, with a consistent two-decimal entry format. UI inputs convert exact decimal strings to cents before submission. Planned allocation and actual spending are sums of **budget items only**; campaign budgets are shown independently and are never added a second time. Remaining budget = total monthly budget − actual spending. Unallocated budget = total monthly budget − planned allocation. Negative amounts are rejected, but overspending is permitted and clearly shown. Charts clamp percentages to their visible ranges while totals retain the full values. KPI progress is measured from baseline to target and supports decreasing targets.

## Security and hosting

Authentication is entirely server-side. Opaque random session identifiers are SHA-256 hashed in the database. Cookies are HttpOnly and SameSite=Strict, scoped to the app, and expire after eight hours. All `/api/admin/*` endpoints authenticate requests; every mutation also checks the exact configured Origin, JSON content type, and session CSRF token. Login uses Origin + JSON checks and a persistent 15-minute rate limit (10 attempts per IP / 20 per username). Password-change attempts are also rate limited. Changing a password revokes all sessions and preview tokens. Login errors do not disclose whether an account exists. SQL values use prepared statements; dynamic table/column names come only from fixed server schemas. Text is escaped on rendering, logo content is validated, and security headers restrict executable content and framing.

For production set `APP_ENV=production`, `APP_ORIGIN=https://your-domain`, and the correct base path in the server environment. HTTPS is mandatory in production; Secure cookies and HSTS are automatic. Terminate TLS at Apache or a trusted reverse proxy and preserve the original Origin header. Forwarded IP headers are intentionally not trusted: behind a proxy, the default IP limit applies to the proxy address. Configure an additional proxy login limit for larger deployments. Do not expose PHP's development server or deploy under a server that ignores the supplied routing/access rules. Disable Apache directory listing. Do not commit `.env`, `var/`, databases, or logs. Give the PHP worker write permission to the database directory only. This SQLite deployment is designed for a single server with local durable storage; it is not a serverless or multi-host database.

## Migrations, backups, and verification

Migrations in `migrations/` run transactionally once and are recorded in `schema_migrations`. Run `php scripts/migrate.php` manually or let the app apply pending migrations on startup. The database uses foreign keys, WAL journaling, and a busy timeout. Data, sessions, and rate-limit counters survive PHP/Apache restarts. Back up with SQLite's online backup API or stop the application before copying the entire `var` directory, including WAL files. Never copy only the main database while writes are active.

Run the integration suite from this directory:

```powershell
node --test --test-concurrency=1 tests/*.test.mjs
```

Tests start an isolated PHP server and a temporary database. They cover setup hashing, login/logout, redirects and API authorization, CSRF/origin checks, Secure production cookies, CRUD for every content type, invalid inputs/dates/relationships, integer budget calculations, preview and publishing requirements, snapshot isolation, unpublishing, public updates, cascading deletion, revision conflicts, persistence across server restarts, password change/session revocation, and login rate limiting. Test databases never use the real admin credentials or production data.
