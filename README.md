# Page Export for Grav

Export individual published Grav pages to PDF asynchronously using **Gotenberg 8/9**.
No theme changes are required. The plugin provides an API, but no frontend export button.
Child pages are not included automatically.

## Requirements

- Grav **2.0.0 or later** and the enabled **API plugin (1.0.0 or later)**.
  The installed API version must support `onApiCollectPublicRoutes` with
  method-specific entries and optional authentication.
- PHP with the cURL, DOM and Fileinfo extensions, for both web requests and CLI.
- A POSIX host with `nohup`, an executable PHP CLI binary and `exec()` enabled
  in the web process.
- A reachable, trusted Gotenberg 8 or 9 service. Some optional PDF settings require
  newer Gotenberg parameters; see [PDF layout](#pdf-layout).
- Write access to Grav's data and log directories. Web and CLI processes must run
  as the same UID and share the same local filesystem. Distributed/NFS queues are
  not supported.

The host or container must allow child processes to continue after the web request
ends. No persistent worker or Grav scheduler job is required.

## Installation and configuration

1. Install this directory as `user/plugins/page-export`.
2. Enable the API and Page Export plugins.
3. Run Gotenberg on a protected internal service and configure its connection under
   **Plugins → Page Export**, or in `user/config/plugins/page-export.yaml`.
4. Check the [security requirements](#security) before exposing the export API.
5. Run `bin/grav clear` after installation or changes to API routes to clear Grav's
   route cache.

The following configuration matches the bundled defaults:

```yaml
enabled: true
background:
  php_binary: '' # Auto-detect, or set an absolute PHP CLI path
gotenberg:
  url: 'http://gotenberg:3000'
  username: ''
  password: ''
  connect_timeout: 5
  timeout: 60
queue:
  ttl: 900
  max_jobs: 100
  max_jobs_per_user: 5
  max_html_bytes: 10485760
  max_pdf_bytes: 52428800
pdf:
  stylesheets: []
```

Timeouts and TTL are in seconds; size limits are in bytes. The effective TTL is
clamped to 60–3600 seconds, the connection timeout to 1–30 seconds, and the
conversion request timeout to 1–300 seconds. HTML size includes embedded images
and CSS. Queue limits count retained jobs, including completed and failed jobs,
not just pending conversions.

The service URL and credentials are operator configuration only, never API
parameters. HTTPS certificates are verified and redirects are not followed.
Use Basic Auth only over HTTPS or a protected internal network. Grav's normal
environment-specific configuration mechanisms are supported.

## How exports work

```text
POST export → 202 + job ID
                  ↓
    detached CLI process → Gotenberg → temporary PDF
                  ↓
GET status → ready → GET PDF → 200 application/pdf
```

The POST request checks page access and renders Markdown/shortcodes into a
sanitized HTML snapshot in the requesting user's context. This local preparation
still happens during the web request. The web API never contacts Gotenberg:
Chromium/PDF conversion runs only in a detached CLI process started immediately
for that job.

The web request waits up to five seconds for PHP/Grav startup acknowledgement,
**not** for conversion or a busy worker's job lock. Neither `onShutdown` nor
`fastcgi_finish_request()` is used.

### Retention, not a PDF cache

Every POST creates a new job, even for the same page. There is no PDF reuse and
no synchronous fallback. Input, status and output are stored as short-lived job
files in `user/data/page-export/`.

The TTL starts when the job is created, including any waiting time. Expired jobs
immediately become inaccessible through the API. Expired files are cleaned up
when new jobs are admitted or a worker runs, provided the job is not locked.
There is no timed cleanup without further activity. HTML input is normally
removed as soon as processing finishes.

The plugin's JSON and PDF responses set `Cache-Control: private, no-store, max-age=0`.
Repeated downloads of the same job are allowed within its TTL. A PDF is a snapshot,
not a live view of later page edits.

### Background process

Each successful POST dispatches the existing CLI command for its job from the
Grav root directory:

```sh
/usr/bin/php bin/plugin page-export worker --once --job=<job-id> --env=<grav-environment>
```

PHP CLI is detected using Symfony's `PhpExecutableFinder`. Set
`background.php_binary` to an absolute path if detection fails. It must point to
PHP CLI, not `php-fpm` or `php-cgi`. The current Grav environment is passed when
available so the worker uses the corresponding configuration.

Command arguments are shell-escaped, all standard streams are redirected, and
`nohup` protects the process from SIGHUP. A container restart or SIGKILL can still
interrupt an export. There is no automatic retry or scheduler fallback.

The worker acknowledges successful bootstrap through a file in the job directory.
If dispatch fails or no acknowledgement arrives within five seconds, the API
returns **503** and marks the job `failed`, unless a worker has already claimed
or completed it. Early PHP/Grav startup errors go to `logs/page-export-worker.log`.

A non-blocking per-job lock prevents duplicate processing. An orphaned `processing`
job is marked as failed on a subsequent status/download request or worker run,
rather than converted again. Status/download requests also detect a job whose
worker acknowledged startup but died before claiming it. Create a new export to retry.

No systemd/Supervisor worker is needed, and the plugin registers no Grav scheduler
job. The CLI still supports persistent polling when invoked without `--once` or
`--job`, but normal API exports do not require it.

## API

Paths below are relative to the configured API prefix, normally `/api/v1`.

### Authentication and page access

The export endpoints allow anonymous requests without a separate public-route
opt-in. A frontend login is sufficient for protected pages the user can access;
backend permissions such as `api.access` or `api.pages.read` are not required.
If an API key is supplied, its scopes must still allow `api.pages.read`.
The API plugin handles optional authentication and its normal rate limiting.

Only **published, routable pages** can be exported. Access follows frontend
`access:` rules in the page header, not backend editing rules under `permissions:`.
When available, the Login service's `isUserAuthorizedForPage()` is used, including
additional authorization hooks. Without that service, the plugin checks header
rules itself rather than allowing protected pages by default.

The fallback supports flat and nested rules and permission lists, with Grav's OR
semantics and explicit `true`/`false` values. It uses `user.authorize()`, including
group permissions. If `plugins.login.parent_acl` or the page's `login.parent_acl`
is enabled and the page has no rules, the nearest ancestor's rules are used.
Page publication, routability and access are checked again on **every** status
and download request.

Jobs belong to the authenticated, authorized user's username. Anonymous jobs
belong to a random export-only session cookie, `page_export_owner`, with
`HttpOnly`, `SameSite=Strict`, and `Secure` when the request uses HTTPS.
Anonymous status and download requests must send the same cookie. Knowing a job
ID is not enough, and anonymous retrieval does not work without cookies.

For guests, `queue.max_jobs_per_user` applies per export cookie; the global limit
still applies to everyone. Use additional IP-based rate limiting at the reverse
proxy to mitigate cookie rotation and deliberate overload.

### Create an export

```http
POST /api/v1/page-export
Content-Type: application/json

{"route":"/knowledge/example","lang":"en"}
```

`route` must be a local page route starting with a single `/`, without a query
string or fragment. `lang` is optional; a non-empty value must be a configured
Grav language with multilingual support enabled.

POST requires `Content-Type: application/json`. Browser requests with a foreign
`Origin` or `Sec-Fetch-Site: cross-site` are rejected as CSRF protection, even if
the API's CORS configuration would otherwise allow them.

Example response (the initial response reports the queued job even if processing
has already started):

```http
HTTP/1.1 202 Accepted
Retry-After: 2
Cache-Control: private, no-store, max-age=0

{"id":"0123456789abcdef0123456789abcdef","state":"queued","created_at":1795430000,"expires_at":1795430900}
```

`created_at` and `expires_at` are Unix timestamps in seconds.

| Status | Meaning |
| --- | --- |
| 400 | Invalid input or unsupported content type |
| 403 | Export disabled, page access denied, insufficient API-key scope, or cross-origin request |
| 404 | Page missing, unpublished or not routable |
| 413 | HTML, embedded images or CSS exceed the size limit |
| 429 | Queue busy, global limit reached or owner limit reached; includes `Retry-After: 5` |
| 503 | Invalid Gotenberg/PDF configuration or background worker startup failure |

Authentication failures may also be handled by the API plugin before the request
reaches the export controller. Conversion errors after startup are reported through
the job's `failed` state, not the initial POST response.

### Check status

```http
GET /api/v1/page-export/jobs/{id}
```

Returns HTTP 200 with `id`, `state`, `created_at`, `expires_at`, and `error` on
failure. States are `queued`, `processing`, `ready`, and `failed`.
The response includes `Retry-After: 2`. Polling **does not** start conversion.

Expired, unknown or foreign jobs return 404, as do anonymous requests without the
owning cookie. If the page is no longer available, the request returns 404;
if page access has been revoked, it returns 403.

### Download the PDF

```http
GET /api/v1/page-export/jobs/{id}/pdf
```

| Job condition | Response |
| --- | --- |
| `ready` | 200, `Content-Type: application/pdf`, `Content-Disposition: attachment` |
| Still queued/processing | 202 with job JSON and `Retry-After: 2` |
| `failed` | 409 with job JSON; create a new export |
| Expired, unknown or foreign | 404 |
| Ready job whose PDF file is missing | 410 |

The same ownership and page-access checks apply as for status requests.

## PDF layout

All `pdf` options are also configurable under **Plugins → Page Export**.
They are global operator settings, not per-request API parameters.

All layout fields are optional: omitted keys, `null`, empty strings and empty
option lists are not sent to Gotenberg. Boolean controls offer Gotenberg's default,
Yes and No; explicit `false` and zero margins **are** sent.
The bundled template imposes no `@page` size or margins.

Without overrides, the installed Gotenberg version's defaults apply. The current
Gotenberg 9 documentation specifies Letter, portrait, 0.39-inch margins, scale 1,
and no page background. Previously saved settings remain explicit overrides;
remove the YAML keys or clear the admin fields to return to service defaults.

The plugin uses Gotenberg's
[Chromium HTML route](https://gotenberg.dev/docs/chromium/convert-html), not its
Markdown route: Grav renders Markdown and shortcodes first, in the authorized
user's context. That documentation describes **Gotenberg 9**. In particular, use
`native_pages`, `native_bookmarks`, `native_tagged_pdf`, `emulated_media_features`,
`wait_for_selector`, `wait_for_window_status`, and `fail_on_console_message_types`
only with a service that supports their corresponding form parameter names.
The plugin does not detect the Gotenberg version or translate unsupported options.

### Supported options

- **Paper:** `format` accepts `A0`–`A5`, `B4`, `B5`, `Letter`, `Legal`, `Tabloid`,
  or `custom` (case-sensitive). Formats are sent as width/height for Gotenberg 8
  compatibility. `width` and `height` independently override dimensions;
  `custom` alone sets no dimensions. `landscape: true` enables landscape mode.
- **Lengths:** dimensions and margins accept `mm`, `cm`, `in`, `pt`, `px`, or `pc`,
  such as `210mm` or `8.5in`. **Unitless numbers mean millimetres in this plugin**,
  unlike direct Gotenberg calls. Values are converted to inches. The maximum
  length is 2000 mm; page dimensions must be positive.
- **Margins:** `margin_top`, `margin_right`, `margin_bottom`, and `margin_left`
  are independently optional and may be zero. Choose margins that fit the page.
- **Scale:** `scale` accepts 0.1–2; for example, `0.9` means 90%.
- **Backgrounds:** `print_background` prints the page background on `html`/`body`.
  `omit_background` removes the default white background. Gotenberg documents
  enabling both for transparent PDFs.
- **CSS page size:** `prefer_css_page_size: true` lets `@page` define the size.
  Otherwise Chromium uses the configured paper size and scales as needed.
  CSS page orientation can still affect the result, and `@page` margins can
  override form-field margins; review custom CSS if settings appear ineffective.
- **Page selection:** `single_page` produces one page as tall as the content;
  `native_pages` selects ranges such as `'1-5, 8, 11-13'`.
- **Media:** `emulated_media_type` accepts `print` or `screen`.
  `emulated_media_features` is a mapping such as `{prefers-color-scheme: dark}`.
- **Structure:** `native_bookmarks` generates bookmarks from headings and, according
  to Gotenberg, implies tags. `native_tagged_pdf` controls PDF structure tags for
  screen readers; tags alone do not guarantee accessibility conformance.
- **Wait conditions:** `wait_delay` (for example, `500ms` or `2s`),
  `wait_for_selector`, `wait_for_expression`, `wait_for_window_status`,
  `skip_network_idle_event`, and `skip_network_almost_idle_event`.
  Usually unnecessary for static snapshots. Waits count against Gotenberg's
  server-side API timeout; `wait_delay` must be shorter than that timeout.
  The plugin's `gotenberg.timeout` separately limits the HTTP request.
  These settings do **not** enable JavaScript.
- **Failure conditions:** `fail_on_http_status_codes`,
  `fail_on_resource_http_status_codes`, `ignore_resource_http_status_domains`,
  and `fail_on_console_message_types` are lists sent as JSON.
  Console types are `log`, `debug`, `info`, `warning`, `error`, and `assert`.
  Status codes must be 100–599; Gotenberg treats `499` as the whole 4xx range,
  for example. `fail_on_resource_loading_failed` and
  `fail_on_console_exceptions` are optional booleans.

Arbitrary form fields, browser cookies, page HTTP credentials, `downloadFrom`,
archives, and `stages` are not forwarded. The plugin accepts a successful response
only if its body starts with the PDF signature; it does not perform full PDF
validation. Separate `header.html`/`footer.html` uploads are not implemented.

### Additional stylesheets

```yaml
pdf:
  format: A4
  landscape: false
  margin_top: 20mm
  margin_bottom: 20mm
  stylesheets:
    - 'theme://css/pdf.css'
    - 'user://assets/pdf-overrides.css'
```

```css
/* user/assets/pdf-overrides.css */
h1, h2, h3 { color: #1d3557; }
table { font-size: 8pt; }
.new-page { break-before: page; }
```

Stylesheets are embedded after the base CSS, in list order; the Twig `styles`
block comes last. Only local `.css` files within permitted theme, plugin and
`user/assets` directories are allowed, using `theme://`, `plugin://`, or `user://`.
Missing or disallowed files cause 503; exceeding the HTML/CSS size limit causes 413.

There are **no HTTP downloads**, including for the website's normal stylesheets.
Relative `url(...)` references and `@import` are not fetched or automatically
embedded. Supply CSS images/fonts as appropriate data URLs if needed; external
resources remain blocked by the Content Security Policy.
Configured CSS is trusted operator code, not taken from page content.

## Templates and content

Override `templates/pdf/base.html.twig` and `templates/pdf/page.html.twig` at the
same paths in the active theme. They are independent of the website layout.

| Variable | Content |
| --- | --- |
| `page` | The exported Grav page |
| `export_content` | Sanitized page HTML; render with `|raw` |
| `export_landscape` | Configured orientation, or `false` when unset |
| `export_styles` | Embedded operator CSS; render with `|raw` inside `<style>` |
| `export_page_css` | Empty compatibility variable; size/margins use optional Gotenberg fields |

Use `export_content` rather than rendering `page.content` again.
Remove fixed `@page` rules from older overrides if they interfere with Gotenberg
settings. Templates are trusted operator code and must preserve the security
boundaries of the bundled template, including its restrictive Content Security Policy.

The default output contains the title, optional description and page content,
without navigation. Tabs with matching ARIA tab/panel markup retain their labels.
The bundled CSS expands `.doc-tab-panel` and `.doc-accordion-content`, and native
`details` elements are converted to fully visible content. Other shortcode markup
may require custom CSS. Child pages and their overviews are not automatically
included; any content rendered by the page itself remains part of the snapshot.

Colors, fonts and other layout details can be changed through additional CSS.
Repeated native PDF headers/footers and automatic page numbering are not provided;
theme overrides alone do not add Gotenberg's separate header/footer uploads.

Local PNG, JPEG, GIF and WebP images are embedded as data URLs, up to 5 MiB per
image and subject to the total HTML limit. Permitted locations are the page's own
directory (direct files only), `user/images`, `user/assets`, and Grav's image cache.
Paths are checked with `realpath()`; files in child-page directories are not
allowed merely because they are descendants of the exported page.

External images, source data-URL images, SVG and active embeds are not loaded.
Unavailable images are replaced with an alt-text or fallback notice.
Scripts, stylesheets, inline styles and event handlers in page content are removed,
as are video/iframe elements. Test representative pages with complex tables or
shortcodes before deployment.

## Security

- **Block web access to `user/data/`**, do not serve it through a CDN, and consider
  excluding the spool from backups: it contains confidential page snapshots/PDFs.
- Spool/job directories are created with mode `0700`; written job data and PDF files
  are set to `0600`. Lock files use the process umask, so do not rely on all files
  having mode `0600`. Existing directory permissions are not repaired automatically.
- Do not expose Gotenberg publicly. Disable Chromium JavaScript with
  `--chromium-disable-javascript=true` and block outbound network access at the
  infrastructure level. The bundled document requires no network access.
- No Grav session cookies or user credentials are forwarded to Gotenberg.
  The configured Gotenberg Basic Auth credentials authenticate the conversion
  request only.
- Preserve these restrictions in custom Twig templates and trusted CSS. The plugin's
  sanitization and CSP are not a substitute for service/network isolation.
- Apply reverse-proxy rate limits, especially when anonymous exports are enabled.

## Troubleshooting and logging

API and background processing use Grav's logger (`$grav['log']`, normally
`logs/grav.log`). Messages start with `Page Export`; job-specific messages include
the job ID.

- **Debug:** snapshot preparation, queueing, status reads, process dispatch/PID,
  startup acknowledgement, worker lifecycle, queue scans, skipped locks and
  conversion steps.
- **Info:** job processing start and completion, including final state.
- **Error:** configuration, queue, process startup, worker and conversion failures,
  and detected interruptions. Exceptions are attached as log context.

If your log handler filters debug messages, lower its minimum level to `debug`
for diagnosis. HTML, PDF contents and Gotenberg credentials are not intentionally
logged.

For a job stuck in `queued`, run this from the Grav root as the web process's UID:

```sh
bin/plugin page-export worker --once --job=<job-id> --env=<grav-environment>
```

Replace the placeholders with the job ID and active Grav environment; omit
`--env` when no explicit environment is needed. Without `--job`, `--once`
processes at most one available job.

Check logs by job ID. A `job queued` message without `job started` means the job
has not yet been claimed. For launch failures, also check
`logs/page-export-worker.log`, the PHP CLI path and extensions, `nohup`, `exec()`,
and data/log directory permissions.

## Tests

Run without a live Grav installation or additional Composer dependencies:

```sh
php tests/run.php
```

The tests use API contract stubs and a local Gotenberg mock. Before production use,
also run integration tests with the installed API version, protected pages and a
real Gotenberg service.
