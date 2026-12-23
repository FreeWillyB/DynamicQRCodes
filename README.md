# Dynamic QR Codes — 1.2.2

A self-hosted WordPress plugin for dynamic branded QR codes and redirects. It is designed for standard WordPress/shared hosting: no Composer, Node.js, external QR services, cron, API subscription or additional PHP QR/GD extension is required by the plugin. The browser renders and exports QR codes.

## Install

1. Back up or use a staging copy of your WordPress site. WordPress 6.2+ and PHP 7.4+ are required; a currently supported PHP version is recommended.
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**. Upload the ZIP as supplied and activate **Dynamic QR Codes**. Multisite users should activate per site, not network-wide.
3. Visit **Settings → Permalinks**. Pretty permalinks (such as Post name) produce short links like `https://example.com/go/my-link/`; plain permalinks use `https://example.com/?kqr=my-link`. If the /go/ links return 404, save the Permalinks page once and check rewriting on your web server.
4. Verify that the reserved `/go/<slug>/` namespace doesn't conflict with existing WordPress pages, routes or redirect plugins. Exclude `/go/*`, all configured prefix aliases, and requests containing `kqr` from WordPress, server, host and CDN page caching (including Cloudflare). Caches that respond before WordPress can bypass analytics and dynamic redirects.
5. Select **Dynamic QR Codes** in the WordPress sidebar.

## Upgrade from 1.0.0 or 1.1.0

Back up the site and database first. Upload the updated ZIP via **Plugins → Add New Plugin → Upload Plugin** and choose **Replace current with uploaded** (or replace the existing plugin directory files). Do not delete/recreate campaigns. Open **Dynamic QR Codes** as an administrator once to run the additive schema upgrade; existing links, slugs, destinations, and analytics are retained. Existing fallback URLs, logo layouts, saved appearance defaults, prefix aliases, and analytics are retained. Links from 1.0 default to blank fallback URLs and 18% centered logos; the new centered logo format defaults to Adaptive QR. Previously printed codes and their short URL are not changed.

## Quick start

- Click **Create link**, enter a campaign name (e.g. Example campaign), short slug (e.g. my-link), and full destination URL.
- Stick with **302 Temporary** for printed campaigns. 307 is also available. 301/308 permanent redirects may be cached outside this plugin.
- Customize foreground, background, and module style. Select a logo from the Media Library if desired. PNG, JPEG and WebP images stored in local uploads are accepted (up to 5 MB for the image served; the medium derivative is preferred).
- Select **Use this appearance as the default for new codes** to reuse the colors, style, logo, size and position.
- Adjust **Logo size** (8–22% of matrix width, approximately) and horizontal and vertical offsets (−25% to +25%). **Center logo** sets both offsets to exactly zero. **Reset size & position** also restores the 18% size and adaptive format. The backing area snaps to odd whole modules and the image preserves its aspect ratio.
- Choose **Adaptive QR (clear centered logo)**, the default. The generator automatically chooses a standard QR version with a clear center when an alignment pattern would otherwise overlap a centered logo. A dense code may require fitting the logo to a smaller size, or integrating fixed patterns when no clear center is available. The image never shifts off-center.
- **Compact QR (integrated patterns)** preserves a smaller matrix when possible, repainting required light and dark functional modules over the centered image. These patterns may cover part of the artwork. Very small logos may use the adaptive version instead. Only unsafe custom offsets can block export; use **Find safe position** or **Center logo** to resolve them. Both formats are standard QR codes, not a proprietary format.
- **Save link**, then download your PNG (512, 1024 or 2048 square pixels) or SVG. The SVG has vector QR modules and embeds a PNG for an optional logo. Preview/style changes after saving are immediately reflected in downloads; save again to persist the design.
- Scan the downloaded artwork on several devices before printing, particularly when using a logo or dots. For maximum scan reliability use square modules, no logo, black on white, and a sufficiently large printed size. Do not crop the quiet zone.
- Change the destination at any time in **Manage** without changing the encoded URL. The slug is immutable. Pause or expire a campaign when needed; expiration is inclusive of the selected date in the site's timezone.

## Custom short-link prefix

Open **Dynamic QR Codes → Settings → Short link prefix**. Enter a single unused path segment such as `qr`, then click **Save prefix**. The current prefix is used for all displayed URLs and newly exported QR codes. Every previously used prefix, including the original `go`, remains a valid alias to the same immutable slug and visit history. For example:

- Original: `https://example.com/go/my-link/`
- After changing the prefix to `qr`: `https://example.com/qr/my-link/`
- Both routes resolve to the same link and destination.

The prefix can contain 1–30 lowercase letters, digits and hyphens, starting with a letter. Reserved WordPress paths, existing WordPress pages/posts, known rewrite bases and conflicting saved landing destinations are rejected. Plugin routes can reserve paths not discoverable by these checks; verify the new prefix on staging before using it. For safety, this release retains up to 32 prefixes, including `go`, and does not allow deleting aliases. Update caching exceptions to include every retained prefix. Plain permalinks continue to use the stable `?kqr=slug` form.

The site domain and permalink structure are part of the encoded URL. Preserve the original domain/route (or configure an equivalent redirect) if the site moves or its permalink structure changes. Deleting a link permanently breaks printed codes and deletes its statistics; pause instead for reversibility. Avoid reusing deleted slugs.

## Fallback landing pages (inactive or expired)

1. Edit a link and set an optional **Fallback landing page URL**. A link becomes inactive when **Link is active** is unchecked; a link expires after the selected date in your WordPress timezone.
2. Open **Dynamic QR Codes → Settings**. Set the **Global fallback landing page URL**. An inactive or expired link without a valid individual fallback uses this default.
3. To force every inactive or expired link to one page, enable **Override all individual fallback URLs**. The global destination is required while enabled. Disable the override to restore the saved individual destinations.

| State | Destination/response |
| --- | --- |
| Active | Normal destination/status |
| Inactive or expired, global override enabled | Global destination (302) |
| Inactive or expired, no override and individual URL set | Individual destination (302) |
| Inactive or expired, no override and no individual URL | Global default if set (302) |
| Inactive or expired with no valid fallback | 410 unavailable |
| Unknown slug | 404 not found |

Fallback redirects never modify the encoded short URL and do not forward inbound UTM values. Successful GET redirects to the fallback page count in visit analytics. Use 302 for active links that can change, become inactive or expire; earlier permanent redirects may be cached and cannot be recalled. Dynamic routing applies only when requests reach WordPress.

## Visit analytics and privacy

The plugin counts successful GET redirects by link and date; HEAD requests aren't counted. A visit can be a camera scan, direct click, bot, QR preview fetch, or repeat visit. It cannot distinguish among them or estimate unique people. The dashboard shows all-time and trailing 30-day counts, a daily chart and per-link CSV export. Dates use the WordPress site timezone. The plugin stores aggregate daily counts only; no IP address, user agent, cookies, device fingerprint, or referrer is collected by this plugin. Web server/CDN logs and other WordPress plugins may still log requests. Data stays in two tables in the site's WordPress database; it is retained on plugin deactivation/removal to protect existing campaigns. Back up the database and Media Library.

### Redirect and security behavior

- Only authenticated users with WordPress's `manage_options` capability can configure links, use the designer, export stats or call the REST routes.
- Admin forms are nonce-protected; database queries are parameterized; input is validated and output escaped.
- Destinations are HTTP(S) only, no embedded credentials or control characters. Direct same-site short-link chains are blocked. External destinations are deliberately allowed for administrators; review them before publication and monitor them for phishing or compromise.
- The router only accepts GET/HEAD requests. Inactive and expired links with no valid fallback return 410, both states with a valid fallback return 302, and unknown links return 404.
- The optional UTM forwarding feature adds standard `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `utm_id` query values from the inbound link when the destination doesn't already define them. It does not forward arbitrary query parameters. Do not forward sensitive data in UTMs.
- QR rendering is local: the browser never sends the encoded URL or logo to an external QR service. The local logo read endpoint checks the administrator's permissions, nonce and image file type/path.
- Choose dark-on-light colors with at least 4.5:1 contrast. The designer uses QR error correction level H, a four-module quiet zone, and small logos with functional QR patterns preserved. With both offsets zero, adaptive or compact formats keep the image exactly centered. Unsafe custom offsets are blocked.

## REST API

Use WordPress's HTTPS [Application Passwords](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/#basic-authentication-with-application-passwords) or browser cookie authentication plus a REST nonce. Application Passwords inherit their user's WordPress permissions; revoke unused credentials and do not embed them in public JavaScript.

Base endpoint: `https://example.com/wp-json/dynamic-qr-codes/v1/` (plain permalinks: `https://example.com/?rest_route=/dynamic-qr-codes/v1/links`).

| Method | Path | Description |
| --- | --- | --- |
| GET | /links?page=1&per_page=25&search=my-link | List; paging headers X-WP-Total and X-WP-TotalPages |
| POST | /links | Create with JSON request; 201 on success |
| GET | /links/{id} | Read one link |
| PATCH / PUT | /links/{id} | Update fields; slug can't be changed |
| DELETE | /links/{id} | Permanently delete link and its daily stats |
| GET | /links/{id}/stats?days=30 | Daily rows with visits, most recent 1–365 days (days with no visits omitted) |
| GET | /settings/expiration | Read global destination and override |
| PATCH / PUT | /settings/expiration | Update global fallback settings (legacy endpoint) |
| GET | /settings/prefix | Read canonical short-link prefix and retained aliases |
| PATCH / PUT | /settings/prefix | Change canonical prefix, retaining old aliases; JSON `{"prefix":"qr"}` |

### Example: create a QR link

Set `WP_USER` and `WP_APP_PASSWORD` in your local environment first. Avoid saving them in source code or shell history.

```bash
curl --fail-with-body --user "$WP_USER:$WP_APP_PASSWORD" \
  -H "Content-Type: application/json" \
  -X POST https://example.com/wp-json/dynamic-qr-codes/v1/links \
  -d '{
    "title": "Example campaign",
    "slug": "my-link",
    "destination": "https://example.com/contact/",
    "status_code": 302,
    "enabled": 1,
    "forward_utm": 0,
    "expires_on": "2027-01-31",
    "fallback_destination": "https://example.com/link-unavailable/",
    "foreground": "#12334b",
    "background": "#ffffff",
    "style": "rounded",
    "logo_id": 0,
    "logo_size": 18,
    "logo_x": 0,
    "logo_y": 0,
    "logo_mode": "auto"
  }'
```

All fields except title, slug and destination are optional on creation. The site-wide brand defaults apply if appearance fields are omitted. `style` is square, rounded or dots; `logo_id` is a WordPress local image attachment ID or 0; `expires_on` is YYYY-MM-DD or an empty string. `fallback_destination` is a full HTTP/HTTPS URL or blank to use the global default (legacy `expired_destination` is still supported). `logo_mode` is `auto` (adaptive) or `compact` (integrated). `logo_size` is an integer from 8 to 22, and `logo_x` and `logo_y` are integer percentage offsets (−25 to +25). The server validates these ranges; actual placement is checked by the browser designer because QR graphics are generated client-side. Fields not supplied on update are preserved. The response includes the current canonical `short_url` (the slug and old prefix aliases remain valid), derived `state` (inactive is still returned as `Paused` for API compatibility), and `effective_fallback_destination` (the resolved fallback URL, or blank; legacy `effective_expired_destination` is retained). The REST API manages configuration and analytics; QR graphics are exported from the browser designer, not an image-generation API endpoint.

```bash
curl --fail-with-body --user "$WP_USER:$WP_APP_PASSWORD" \
  -H "Content-Type: application/json" \
  -X PATCH https://example.com/wp-json/dynamic-qr-codes/v1/links/123 \
  -d '{"destination":"https://example.com/new-page/"}'
```

Set a global fallback destination with override:

```bash
curl --fail-with-body --user "$WP_USER:$WP_APP_PASSWORD" \
  -H "Content-Type: application/json" \
  -X PATCH https://example.com/wp-json/dynamic-qr-codes/v1/settings/expiration \
  -d '{"destination":"https://example.com/link-unavailable/","override":1}'
```

## Verification on staging

1. Activate and verify **Dynamic QR Codes** appears in the admin menu.
2. Create a test link using the default 302 redirect. Open the short URL, then change the destination and open it again. Confirm the same URL routes to the new target. Change the prefix on staging, confirm the displayed URL changes and both the old and new paths work, then switch back if desired.
3. Use `curl -I https://example.com/go/test/` to see redirect headers without incrementing the visit counter. Use a normal GET (not HEAD) to verify counts increment; disable caching during testing.
4. Try a destination containing query parameters and an inbound UTM with forwarding enabled. Confirm destination-defined UTMs win.
5. Deactivate a link and expire a different link; configure their individual fallback URLs, then the global default and global override. Verify that both states use the same precedence and 302 responses using curl. With all fallback URLs blank, verify 410. An active link must continue to use its normal destination. Open an unknown slug for 404. Verify unauthenticated REST requests are denied.
6. Upload a logo, set colors and module style, adjust size and offsets, then center it. Try a long slug with a central alignment pattern and confirm adaptive mode keeps the logo centered; try compact mode with a larger logo to see the integrated pattern. Check that exports remain available on both formats. Save and download PNG/SVG. Test both files with phone cameras.
7. Check the dashboard and export daily visits as CSV. Pause/delete the test link after verification.

Optional WordPress CLI smoke test (creates a temporary link and cleans up afterward; run only on staging):
```bash
wp --user=ADMIN_USERNAME eval-file wp-content/plugins/dynamic-qr-codes/tests/wp-smoke.php
```

For developers, the standalone JavaScript tests require Node 18+:
```bash
node --test tests/designer.test.cjs
```

Generation-time validation: all nine standalone JavaScript tests passed. The local WebKit browser fixture with a mocked Media Library endpoint passed centered adaptive/compact rendering, offset handling, safe-position controls, and SVG and PNG exports. All 126 SVG samples spanning seven payload lengths, two rendering modes, three logo sizes, and three module styles were rasterized at 1024 pixels and independently decoded by ZBar. A full WordPress installation/PHP CLI was unavailable during generation; activation, database migration, routing and full WordPress integration still require staging verification. Test the final artwork with multiple phones before printing, especially compact and dense QR codes. The plugin has not been installed on any live site.

## Files

- `dynamic-qr-codes.php`: WordPress lifecycle, admin screens, redirect routing, database tables, REST API.
- `assets/qr-encoder.js`: bundled QR matrix generator (Kazuhiko Arase's MIT-licensed QRCode for JavaScript, as adapted in qrcode-terminal).
- `assets/designer.js`, `assets/admin.css`: local designer, exports and responsive admin styling.
- `tests/`: standalone JS tests and optional WP-CLI smoke test.
- `THIRD-PARTY-NOTICES.txt`: bundled component licenses.
