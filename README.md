# Dynamic QR Codes

A self-hosted WordPress plugin for dynamic branded QR codes and redirects. It is designed for standard WordPress/shared hosting: no Composer, Node.js, external QR services, cron, API subscription or additional PHP QR/GD extension is required by the plugin. The browser renders and exports QR codes.

## Install

1. Back up or use a staging copy of your WordPress site. WordPress 6.2+ and PHP 7.4+ are required; a currently supported PHP version is recommended.
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**. Upload the ZIP as supplied and activate **Dynamic QR Codes**. Multisite users should activate per site, not network-wide.
3. Visit **Settings → Permalinks**. Pretty permalinks (such as Post name) produce short links like `https://example.com/go/christmas/`; plain permalinks use `https://example.com/?kqr=christmas`. If the /go/ links return 404, save the Permalinks page once and check rewriting on your web server.
4. Verify that the reserved `/go/<slug>/` namespace doesn't conflict with existing WordPress pages, routes or redirect plugins. Exclude `/go/*` and requests containing `kqr` from WordPress, server, host and CDN page caching (including Cloudflare). Caches that respond before WordPress can bypass analytics and dynamic redirects.
5. Select **Dynamic QR Codes** in the WordPress sidebar.

## Quick start

- Click **Create link**, enter a campaign name (e.g. Christmas Outreach), short slug (e.g. christmas), and full destination URL.
- Stick with **302 Temporary** for printed campaigns. 307 is also available. 301/308 permanent redirects may be cached outside this plugin.
- Customize foreground, background, and module style. Select a logo from the Media Library if desired. PNG, JPEG and WebP images stored in local uploads are accepted (up to 5 MB for the image served; the medium derivative is preferred).
- Select **Use this appearance as the default for new codes** to reuse the colors, style and logo.
- **Save link**, then download your PNG (512, 1024 or 2048 square pixels) or SVG. The SVG has vector QR modules and embeds a PNG for an optional logo. Preview/style changes after saving are immediately reflected in downloads; save again to persist the design.
- Scan the downloaded artwork on several devices before printing, particularly when using a logo or dots. For maximum scan reliability use square modules, no logo, black on white, and a sufficiently large printed size. Do not crop the quiet zone.
- Change the destination at any time in **Manage** without changing the encoded URL. The slug is immutable. Pause or expire a campaign when needed; expiration is inclusive of the selected date in the site's timezone.

The site domain and permalink structure are part of the encoded URL. Preserve the original domain/route (or configure an equivalent redirect) if the site moves or its permalink structure changes. Deleting a link permanently breaks printed codes and deletes its statistics; pause instead for reversibility. Avoid reusing deleted slugs.

## Visit analytics and privacy

The plugin counts successful GET redirects by link and date; HEAD requests aren't counted. A visit can be a camera scan, direct click, bot, QR preview fetch, or repeat visit. It cannot distinguish among them or estimate unique people. The dashboard shows all-time and trailing 30-day counts, a daily chart and per-link CSV export. Dates use the WordPress site timezone. The plugin stores aggregate daily counts only; no IP address, user agent, cookies, device fingerprint, or referrer is collected by this plugin. Web server/CDN logs and other WordPress plugins may still log requests. Data stays in two tables in the site's WordPress database; it is retained on plugin deactivation/removal to protect existing campaigns. Back up the database and Media Library.

### Redirect and security behavior

- Only authenticated users with WordPress's `manage_options` capability can configure links, use the designer, export stats or call the REST routes.
- Admin forms are nonce-protected; database queries are parameterized; input is validated and output escaped.
- Destinations are HTTP(S) only, no embedded credentials or control characters. Direct same-site short-link chains are blocked. External destinations are deliberately allowed for administrators; review them before publication and monitor them for phishing or compromise.
- The router only accepts GET/HEAD requests. Paused/expired links return 410 and unknown links return 404.
- The optional UTM forwarding feature adds standard `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `utm_id` query values from the inbound link when the destination doesn't already define them. It does not forward arbitrary query parameters. Do not forward sensitive data in UTMs.
- QR rendering is local: the browser never sends the encoded URL or logo to an external QR service. The local logo read endpoint checks the administrator's permissions, nonce and image file type/path.
- Choose dark-on-light colors with at least 4.5:1 contrast. The designer uses QR error correction level H, a four-module quiet zone, and small logo placement that avoids functional modules. If a central alignment pattern exists, the logo can shift slightly.

## REST API

Use WordPress's HTTPS [Application Passwords](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/#basic-authentication-with-application-passwords) or browser cookie authentication plus a REST nonce. Application Passwords inherit their user's WordPress permissions; revoke unused credentials and do not embed them in public JavaScript.

Base endpoint: `https://example.com/wp-json/dynamic-qr-codes/v1/` (plain permalinks: `https://example.com/?rest_route=/dynamic-qr-codes/v1/links`).

| Method | Path | Description |
| --- | --- | --- |
| GET | /links?page=1&per_page=25&search=christmas | List; paging headers X-WP-Total and X-WP-TotalPages |
| POST | /links | Create with JSON request; 201 on success |
| GET | /links/{id} | Read one link |
| PATCH / PUT | /links/{id} | Update fields; slug can't be changed |
| DELETE | /links/{id} | Permanently delete link and its daily stats |
| GET | /links/{id}/stats?days=30 | Daily rows with visits, most recent 1–365 days (days with no visits omitted) |

### Example: create a QR link

Set `WP_USER` and `WP_APP_PASSWORD` in your local environment first. Avoid saving them in source code or shell history.

```bash
curl --fail-with-body --user "$WP_USER:$WP_APP_PASSWORD" \
  -H "Content-Type: application/json" \
  -X POST https://example.com/wp-json/dynamic-qr-codes/v1/links \
  -d '{
    "title": "Christmas Outreach",
    "slug": "christmas",
    "destination": "https://example.com/contact/",
    "status_code": 302,
    "enabled": 1,
    "forward_utm": 0,
    "expires_on": "",
    "foreground": "#12334b",
    "background": "#ffffff",
    "style": "rounded",
    "logo_id": 0
  }'
```

All fields except title, slug and destination are optional on creation. The site-wide brand defaults apply if appearance fields are omitted. `style` is square, rounded or dots; `logo_id` is a WordPress local image attachment ID or 0; `expires_on` is YYYY-MM-DD or an empty string. Fields not supplied on update are preserved. The response includes the immutable `short_url` and derived `state`. The REST API manages configuration and analytics; QR graphics are exported from the browser designer, not an image-generation API endpoint.

```bash
curl --fail-with-body --user "$WP_USER:$WP_APP_PASSWORD" \
  -H "Content-Type: application/json" \
  -X PATCH https://example.com/wp-json/dynamic-qr-codes/v1/links/123 \
  -d '{"destination":"https://example.com/new-page/"}'
```

## Verification on staging

1. Activate and verify **Dynamic QR Codes** appears in the admin menu.
2. Create a test link using the default 302 redirect. Open the short URL, then change the destination and open it again. Confirm the same URL routes to the new target.
3. Use `curl -I https://example.com/go/test/` to see redirect headers without incrementing the visit counter. Use a normal GET (not HEAD) to verify counts increment; disable caching during testing.
4. Try a destination containing query parameters and an inbound UTM with forwarding enabled. Confirm destination-defined UTMs win.
5. Pause and expire the link to verify 410; open an unknown slug for 404. Verify an unauthenticated REST request is denied.
6. Upload a logo, set colors and module style, save, and download PNG/SVG. Test both files with phone cameras.
7. Check the dashboard and export daily visits as CSV. Pause/delete the test link after verification.

Optional WordPress CLI smoke test (creates a temporary link and cleans up afterward; run only on staging):
```bash
wp --user=ADMIN_USERNAME eval-file wp-content/plugins/dynamic-qr-codes/tests/wp-smoke.php
```

For developers, the standalone JavaScript tests require Node 18+:
```bash
node --test tests/designer.test.cjs
```

Generation-time validation: the JS unit tests passed, and 18 rendered SVG QR samples (three URL lengths/formats × three styles × logo/no logo) were rasterized and successfully decoded by an independent ZBar scanner. A full WordPress installation/PHP CLI and a live browser runtime were unavailable during generation; activation, actual browser download behavior, database integration, and routing still require staging verification. The plugin has not been installed on any live site.

## Files

- `dynamic-qr-codes.php`: WordPress lifecycle, admin screens, redirect routing, database tables, REST API.
- `assets/qr-encoder.js`: bundled QR matrix generator (Kazuhiko Arase's MIT-licensed QRCode for JavaScript, as adapted in qrcode-terminal).
- `assets/designer.js`, `assets/admin.css`: local designer, exports and responsive admin styling.
- `tests/`: standalone JS tests and optional WP-CLI smoke test.
- `THIRD-PARTY-NOTICES.txt`: bundled component licenses.
