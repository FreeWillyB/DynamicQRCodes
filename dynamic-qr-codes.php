<?php
/**
 * Plugin Name: Dynamic QR Codes
 * Description: Dynamic branded QR codes, editable short links, and privacy-conscious redirect analytics.
 * Version: 1.2.0
 * Author: Will Blanton
 * License: GPL-2.0-or-later
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Text Domain: dynamic-qr-codes
 */

defined('ABSPATH') || exit;

final class Dynamic_QR_Codes {
    const VERSION = '1.2.0';
    const CAP = 'manage_options';
    const PAGE = 'dynamic-qr-codes';
    const RULE = '^go/([a-z0-9][a-z0-9-]{0,79})/?$';

    public static function init() {
        add_action('init', [__CLASS__, 'rewrite']);
        add_filter('query_vars', static function($vars) { $vars[] = 'kqr'; return $vars; });
        add_action('parse_request', [__CLASS__, 'protect_path']);
        add_action('template_redirect', [__CLASS__, 'redirect'], 0);
        add_action('admin_init', [__CLASS__, 'upgrade']);
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        add_action('admin_post_kqr_save', [__CLASS__, 'save_form']);
        add_action('admin_post_kqr_save_settings', [__CLASS__, 'save_settings_form']);
        add_action('admin_post_kqr_save_prefix', [__CLASS__, 'save_prefix_form']);
        add_action('admin_post_kqr_delete', [__CLASS__, 'delete_form']);
        add_action('admin_post_kqr_csv', [__CLASS__, 'csv']);
        add_action('wp_ajax_kqr_logo', [__CLASS__, 'logo']);
        add_action('rest_api_init', [__CLASS__, 'rest']);
    }

    private static function links_table() { global $wpdb; return $wpdb->prefix . 'kqr_links'; }
    private static function stats_table() { global $wpdb; return $wpdb->prefix . 'kqr_daily'; }

    public static function activate($network_wide = false) {
        if ($network_wide) {
            wp_die('Activate Dynamic QR Codes individually on each site, not network-wide.', 'Dynamic QR Codes', ['back_link' => true]);
        }
        self::install();
        self::rewrite();
        flush_rewrite_rules(false);
    }

    public static function deactivate() {
        global $wp_rewrite;
        unset($wp_rewrite->extra_rules_top[self::RULE], $wp_rewrite->extra_rules_top[self::rewrite_rule()]);
        flush_rewrite_rules(false);
    }

    public static function upgrade() {
        if (current_user_can(self::CAP) && get_option('kqr_schema_version') !== self::VERSION) {
            self::install();
        }
    }

    private static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $links = self::links_table();
        $stats = self::stats_table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $links (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            slug varchar(80) NOT NULL,
            title varchar(190) NOT NULL,
            destination text NOT NULL,
            status_code smallint(5) unsigned NOT NULL DEFAULT 302,
            enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
            expires_on varchar(10) NOT NULL DEFAULT '',
            expired_destination text NULL,
            forward_utm tinyint(1) unsigned NOT NULL DEFAULT 0,
            foreground varchar(7) NOT NULL DEFAULT '#000000',
            background varchar(7) NOT NULL DEFAULT '#ffffff',
            style varchar(12) NOT NULL DEFAULT 'square',
            logo_id bigint(20) unsigned NOT NULL DEFAULT 0,
            logo_size smallint(5) unsigned NOT NULL DEFAULT 18,
            logo_x smallint(5) NOT NULL DEFAULT 0,
            logo_y smallint(5) NOT NULL DEFAULT 0,
            logo_mode varchar(12) NOT NULL DEFAULT 'auto',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY slug (slug)
        ) $charset;");
        dbDelta("CREATE TABLE $stats (
            link_id bigint(20) unsigned NOT NULL,
            day date NOT NULL,
            visits bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (link_id,day),
            KEY day (day)
        ) $charset;");
        $a = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($links)));
        $b = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($stats)));
        // Verify the additive migration actually completed before recording its version.
        if ($a === $links && $b === $stats) {
            $columns = $wpdb->get_col("SHOW COLUMNS FROM $links", 0);
            $required = ['expired_destination','logo_size','logo_x','logo_y','logo_mode'];
            if (is_array($columns) && !array_diff($required, $columns)) {
                update_option('kqr_schema_version', self::VERSION, false);
            }
        }
    }

    private static function prefix_valid($prefix) {
        return is_string($prefix) && preg_match('/^[a-z][a-z0-9-]{0,29}$/D', $prefix);
    }

    private static function prefix_settings() {
        $stored = get_option('kqr_prefix_settings', []);
        $stored = is_array($stored) ? $stored : [];
        $prefix = self::prefix_valid($stored['prefix'] ?? null) ? $stored['prefix'] : 'go';
        $history = is_array($stored['aliases'] ?? null) ? $stored['aliases'] : [];
        $aliases = array_values(array_unique(array_merge(['go'], array_filter($history, [__CLASS__, 'prefix_valid']), [$prefix])));
        return ['prefix'=>$prefix,'aliases'=>$aliases];
    }

    private static function rewrite_rule($aliases = null) {
        $aliases = $aliases ?? self::prefix_settings()['aliases'];
        if ($aliases === ['go']) { return self::RULE; }
        $parts = array_map(static function($p) { return preg_quote($p, '~'); }, $aliases);
        return '^(?:' . implode('|', $parts) . ')/([a-z0-9][a-z0-9-]{0,79})/?$';
    }

    public static function rewrite() {
        add_rewrite_rule(self::rewrite_rule(), 'index.php?kqr=$matches[1]', 'top');
    }

    public static function protect_path($wp) {
        if (preg_match('~' . self::rewrite_rule() . '~D', preg_replace('~^index\.php/~', '', $wp->request), $m)) {
            $wp->query_vars['kqr'] = $m[1];
        }
    }

    private static function path_uses_prefix($path, $base, $aliases) {
        foreach ($aliases as $prefix) {
            if (strpos($path, $base . '/' . $prefix . '/') === 0 ||
                strpos($path, $base . '/index.php/' . $prefix . '/') === 0) { return true; }
        }
        return false;
    }

    private static function destination_conflicts_prefix($url, $prefix) {
        if (!is_string($url) || $url === '') { return false; }
        $parts = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        return !empty($parts['host']) && strtolower($parts['host']) === strtolower($home['host']) &&
            self::path_uses_prefix(rawurldecode($parts['path'] ?? '/'), rtrim($home['path'] ?? '', '/'), [$prefix]);
    }

    private static function save_prefix($input) {
        if (!is_string($input)) { return self::fail('Enter a short link prefix.'); }
        $prefix = strtolower(trim($input, " /\t\r\n"));
        if (!self::prefix_valid($prefix)) { return self::fail('Use 1–30 lowercase letters, digits and hyphens, starting with a letter.'); }
        $old = self::prefix_settings();
        if ($old['prefix'] === $prefix) { return $old; }
        if (!in_array($prefix, $old['aliases'], true)) {
            $reserved = ['wp-admin','wp-content','wp-includes','wp-json','wp-login','wp-signup','wp-activate','feed','comments','author','category','tag','search','page','attachment','embed','trackback','robots','sitemap','wp-sitemap','xmlrpc'];
            if (in_array($prefix, $reserved, true) || get_page_by_path($prefix, OBJECT, ['page','post'])) {
                return self::fail('That prefix is reserved or already used by a WordPress page or post. Choose an unused path.');
            }
            global $wp_rewrite, $wpdb;
            // Check known static permalink/rewrite bases, including registered taxonomies and post types.
            $structures = array_merge([$wp_rewrite->front, get_option('permalink_structure')], array_map(static function($item) { return $item['struct'] ?? ''; }, $wp_rewrite->extra_permastructs));
            foreach ($structures as $structure) {
                $structure = preg_replace('~^/?index\.php/~', '', (string)$structure);
                $first = explode('/', trim($structure, '/'))[0];
                if ($first === $prefix) { return self::fail('That prefix is already used by a WordPress permalink or rewrite base.'); }
            }
            if (count($old['aliases']) >= 32) { return self::fail('The maximum number of retained prefixes has been reached. Choose an existing alias.'); }
            if (get_option('kqr_schema_version') !== self::VERSION) { self::upgrade(); }
            if (get_option('kqr_schema_version') !== self::VERSION) { return self::fail('Open Dynamic QR Codes to finish the database upgrade first.', 500); }
            $links = self::links_table();
            $rows = $wpdb->get_results("SELECT destination,expired_destination FROM $links", ARRAY_A);
            if (!is_array($rows) || $wpdb->last_error) { return self::fail('Could not verify existing destinations.', 500); }
            foreach ($rows as $row) {
                if (self::destination_conflicts_prefix($row['destination'], $prefix) || self::destination_conflicts_prefix($row['expired_destination'], $prefix)) {
                    return self::fail('An existing link uses that path as a destination. Choose a different prefix.');
                }
            }
            if (self::destination_conflicts_prefix(self::expiry_settings()['destination'], $prefix)) {
                return self::fail('The global fallback landing page uses that path. Choose a different prefix.');
            }
        }
        $new = ['prefix'=>$prefix,'aliases'=>array_values(array_unique(array_merge($old['aliases'], [$prefix])))];
        if (!update_option('kqr_prefix_settings', $new, false) && self::prefix_settings() !== $new) {
            return self::fail('Could not save the short link prefix.', 500);
        }
        // Rebuild the combined alias rule once, preserving every previously generated path.
        global $wp_rewrite;
        unset($wp_rewrite->extra_rules_top[self::rewrite_rule($old['aliases'])]);
        self::rewrite();
        flush_rewrite_rules(false);
        return $new;
    }

    private static function pretty() { return (bool) get_option('permalink_structure'); }
    private static function short_url($slug) {
        // Support PATHINFO-based permalink structures.
        if (!self::pretty()) { return add_query_arg('kqr', $slug, home_url('/')); }
        $prefix = self::prefix_settings()['prefix'];
        $path = strpos(get_option('permalink_structure'), '/index.php/') === 0 ? '/index.php/' : '/';
        return home_url($path . $prefix . '/' . $slug . '/');
    }

    private static function get($id) {
        global $wpdb;
        $table = self::links_table();
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id), ARRAY_A);
    }

    private static function by_slug($slug) {
        global $wpdb;
        $table = self::links_table();
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE slug = %s", $slug), ARRAY_A);
    }

    private static function defaults() {
        $appearance = get_option('kqr_brand_defaults', []);
        return array_merge([
            'id' => 0, 'slug' => '', 'title' => '', 'destination' => '', 'status_code' => 302,
            'enabled' => 1, 'expires_on' => '', 'expired_destination' => '', 'forward_utm' => 0,
            'foreground' => '#000000', 'background' => '#ffffff', 'style' => 'square', 'logo_id' => 0,
            'logo_size' => 18, 'logo_x' => 0, 'logo_y' => 0, 'logo_mode' => 'auto',
        ], array_intersect_key(is_array($appearance) ? $appearance : [], array_flip(['foreground','background','style','logo_id','logo_size','logo_x','logo_y','logo_mode'])));
    }

    private static function state($row) {
        if (!(int) $row['enabled']) { return 'Paused'; }
        if ($row['expires_on'] !== '' && $row['expires_on'] < wp_date('Y-m-d')) { return 'Expired'; }
        return 'Active';
    }

    private static function valid_url($value) {
        if (!is_string($value) || strlen($value) > 4000 || preg_match('/[\x00-\x20\x7f\\\\]|%0[ad]/i', $value)) {
            return false;
        }
        $parts = wp_parse_url($value);
        if (!$parts || empty($parts['host']) || empty($parts['scheme']) ||
            !in_array(strtolower($parts['scheme']), ['http', 'https'], true) ||
            isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        // Block direct loops and chains on this site's short-link namespace.
        $home = wp_parse_url(home_url('/'));
        if (strtolower($parts['host']) === strtolower($home['host'])) {
            $base = rtrim($home['path'] ?? '', '/');
            $path = rawurldecode($parts['path'] ?? '/');
            $query = [];
            if (isset($parts['query'])) { parse_str($parts['query'], $query); }
            if (isset($query['kqr']) || self::path_uses_prefix($path, $base, self::prefix_settings()['aliases'])) {
                return false;
            }
        }
        return esc_url_raw($value, ['http', 'https']) ?: false;
    }

    private static function expiry_settings() {
        $stored = get_option('kqr_expiry_settings', []);
        $stored = is_array($stored) ? $stored : [];
        return [
            'destination' => is_string($stored['destination'] ?? null) ? $stored['destination'] : '',
            'override' => !empty($stored['override']) ? 1 : 0,
        ];
    }

    private static function expired_target($row, $global = null) {
        $global = $global ?? self::expiry_settings();
        $fallback = self::valid_url($global['destination'] ?? '');
        // A global override deliberately ignores every per-link destination.
        if (!empty($global['override'])) { return $fallback; }
        $local = self::valid_url($row['expired_destination'] ?? '');
        return $local ?: $fallback;
    }

    private static function save_expiry_settings($input) {
        if (!is_array($input)) { return self::fail('A settings object is required.'); }
        $data = self::expiry_settings();
        foreach (['destination','override'] as $field) {
            if (array_key_exists($field, $input)) {
                if (!is_scalar($input[$field])) { return self::fail('Invalid value for ' . $field . '.'); }
                $data[$field] = $input[$field];
            }
        }
        $destination = trim((string)$data['destination']);
        if ($destination !== '' && !($destination = self::valid_url($destination))) {
            return self::fail('Enter a full HTTP or HTTPS fallback destination, not a managed short link on this site.');
        }
        if (!in_array($data['override'], [0,1,'0','1',true,false], true)) { return self::fail('Invalid global override.'); }
        $override = (int)$data['override'];
        if ($override && $destination === '') { return self::fail('Enter a global destination before enabling the override.'); }
        $result = ['destination'=>$destination, 'override'=>$override];
        if (!update_option('kqr_expiry_settings', $result, false) && self::expiry_settings() !== $result) {
            return self::fail('Unable to save global expiration settings.', 500);
        }
        return $result;
    }

    private static function lum($hex) {
        $rgb = [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
        $rgb = array_map(static function($v) { $v /= 255; return $v <= 0.04045 ? $v / 12.92 : pow(($v + .055) / 1.055, 2.4); }, $rgb);
        return .2126 * $rgb[0] + .7152 * $rgb[1] + .0722 * $rgb[2];
    }

    private static function fail($message, $status = 400) {
        return new WP_Error('kqr_invalid', $message, ['status' => $status]);
    }

    private static function validate($input, $old = null) {
        if (!is_array($input)) { return self::fail('A link object is required.'); }
        // Old rows may have been fetched just before an additive schema upgrade.
        $row = $old ? array_merge(['expired_destination'=>'','logo_size'=>18,'logo_x'=>0,'logo_y'=>0,'logo_mode'=>'auto'], $old) : self::defaults();
        // Keep the original API field for compatibility and accept a clearer alias.
        if (array_key_exists('fallback_destination', $input)) {
            if (array_key_exists('expired_destination', $input) && $input['expired_destination'] !== $input['fallback_destination']) {
                return self::fail('Provide only one fallback destination or matching values.');
            }
            $input['expired_destination'] = $input['fallback_destination'];
        }
        $fields = ['slug','title','destination','status_code','enabled','expires_on','expired_destination','forward_utm','foreground','background','style','logo_id','logo_size','logo_x','logo_y','logo_mode'];
        foreach ($fields as $key) {
            if (array_key_exists($key, $input)) {
                if (!is_scalar($input[$key])) { return self::fail('Invalid value for ' . $key . '.'); }
                $row[$key] = $input[$key];
            }
        }
        $slug = strtolower(trim((string) $row['slug']));
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D', $slug)) {
            return self::fail('Enter a slug of 1–80 lowercase letters, digits, and hyphens; start with a letter or digit.');
        }
        if ($old && $old['slug'] !== $slug) { return self::fail('The slug is permanent to protect previously printed codes.'); }
        if (!$old && self::by_slug($slug)) { return self::fail('That short link already exists.', 409); }
        $title = sanitize_text_field((string) $row['title']);
        if ($title === '' || strlen($title) > 190) { return self::fail('Enter a campaign name of up to 190 bytes.'); }
        $dest = self::valid_url(trim((string) $row['destination']));
        if (!$dest) { return self::fail('Enter a complete HTTP or HTTPS destination, not another managed short link on this site.'); }
        if (!in_array((string) $row['status_code'], ['301','302','307','308'], true)) { return self::fail('Invalid redirect type.'); }
        $expiry = (string) $row['expires_on'];
        if ($expiry !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $expiry, $m) ||
            !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) { return self::fail('Invalid expiration date.'); }
        $expired_destination = trim((string)($row['expired_destination'] ?? ''));
        if ($expired_destination !== '' && !($expired_destination = self::valid_url($expired_destination))) {
            return self::fail('Enter a full HTTP or HTTPS fallback destination, not a managed short link on this site.');
        }
        $fg = strtolower((string) $row['foreground']);
        $bg = strtolower((string) $row['background']);
        if (!preg_match('/^#[0-9a-f]{6}$/D', $fg) || !preg_match('/^#[0-9a-f]{6}$/D', $bg) ||
            (self::lum($bg) + .05) / (self::lum($fg) + .05) < 4.5) {
            return self::fail('Use a dark foreground and a light background with at least 4.5:1 contrast.');
        }
        if (!in_array($row['style'], ['square','rounded','dots'], true)) { return self::fail('Invalid QR style.'); }
        $logo = filter_var($row['logo_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($logo === false || ($logo && !self::logo_data($logo))) { return self::fail('Choose a local PNG, JPEG or WebP image from the Media Library (maximum 5 MB).'); }
        $layout = [];
        foreach (['logo_size'=>[8,22], 'logo_x'=>[-25,25], 'logo_y'=>[-25,25]] as $field=>$limits) {
            $value = $row[$field];
            if (is_bool($value) || !preg_match('/^-?\d+$/D', (string)$value)) { return self::fail('Invalid ' . $field . '.'); }
            $number = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>$limits[0],'max_range'=>$limits[1]]]);
            if ($number === false) { return self::fail('Logo size must be 8–22%; horizontal and vertical offsets must be −25% to +25%.'); }
            $layout[$field] = $number;
        }
        if (!in_array($row['logo_mode'], ['auto','compact'], true)) { return self::fail('Invalid centered logo format.'); }
        foreach (['enabled','forward_utm'] as $flag) {
            if (!in_array($row[$flag], [0,1,'0','1',true,false], true)) { return self::fail('Invalid value for ' . $flag . '.'); }
        }
        return [
            'slug' => $slug, 'title' => $title, 'destination' => $dest,
            'status_code' => (int) $row['status_code'], 'enabled' => (int) $row['enabled'],
            'expires_on' => $expiry, 'expired_destination' => $expired_destination, 'forward_utm' => (int) $row['forward_utm'],
            'foreground' => $fg, 'background' => $bg, 'style' => $row['style'], 'logo_id' => $logo,
            'logo_size' => $layout['logo_size'], 'logo_x' => $layout['logo_x'], 'logo_y' => $layout['logo_y'], 'logo_mode' => $row['logo_mode'],
        ];
    }

    private static function persist($input, $old = null) {
        global $wpdb;
        if (get_option('kqr_schema_version') !== self::VERSION) { self::upgrade(); }
        if (get_option('kqr_schema_version') !== self::VERSION) {
            return self::fail('Database upgrade required. Open Dynamic QR Codes in wp-admin and check the database permissions.', 500);
        }
        $data = self::validate($input, $old);
        if (is_wp_error($data)) { return $data; }
        $data['updated_at'] = current_time('mysql', true);
        $table = self::links_table();
        if ($old) {
            $ok = $wpdb->update($table, $data, ['id' => (int) $old['id']]);
            $id = (int) $old['id'];
        } else {
            $data['created_at'] = $data['updated_at'];
            $ok = $wpdb->insert($table, $data);
            $id = (int) $wpdb->insert_id;
        }
        if ($ok === false) {
            if (!$old && self::by_slug($data['slug'])) { return self::fail('That short link already exists.', 409); }
            return self::fail('Unable to save the link. Check the WordPress database or server logs.', 500);
        }
        return self::get($id);
    }

    // Resolve routing independently of HTTP output for staging verification.
    private static function route_target($row, $global = null) {
        $fallback = self::state($row) !== 'Active';
        $destination = $fallback ? self::expired_target($row, $global) : self::valid_url($row['destination']);
        $code = $fallback ? 302 : (int) $row['status_code'];
        if (!in_array($code, [301,302,307,308], true)) { $code = 302; }
        return ['destination'=>$destination, 'code'=>$destination ? $code : 410, 'fallback'=>$fallback];
    }

    public static function redirect() {
        $slug = get_query_var('kqr', '');
        if ($slug === '' || !is_string($slug)) { return; }
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow', true);
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!in_array($method, ['GET','HEAD'], true)) {
            header('Allow: GET, HEAD');
            wp_die('This link accepts GET and HEAD requests only.', 'Method not allowed', ['response' => 405]);
        }
        $row = preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D', $slug) ? self::by_slug($slug) : null;
        if (!$row) { wp_die('This short link does not exist.', 'Link not found', ['response' => 404]); }
        // Inactive (legacy API state "Paused") and expired links share fallback routing.
        $route = self::route_target($row);
        $fallback = $route['fallback'];
        $dest = $route['destination'];
        if (!$dest) { wp_die('The link destination is unavailable.', 'Link unavailable', ['response' => 410]); }
        // Never transmit campaign tracking parameters to a replacement expiration page.
        if (!$fallback && (int) $row['forward_utm']) {
            $query = [];
            parse_str((string) wp_parse_url($dest, PHP_URL_QUERY), $query);
            foreach (['utm_source','utm_medium','utm_campaign','utm_term','utm_content','utm_id'] as $key) {
                if (!array_key_exists($key, $query) && isset($_GET[$key]) && is_string($_GET[$key])) {
                    $dest = add_query_arg($key, rawurlencode(substr(sanitize_text_field(wp_unslash($_GET[$key])), 0, 250)), $dest);
                }
            }
        }
        // Fallback landing pages are always temporary and can be changed later.
        $code = $route['code'];
        // Destination is explicitly configured by an authenticated administrator; external redirects are intentional.
        if (wp_redirect($dest, $code, 'Dynamic QR Codes')) {
            if ($method === 'GET') {
                global $wpdb;
                $table = self::stats_table();
                $wpdb->query($wpdb->prepare("INSERT INTO $table (link_id,day,visits) VALUES (%d,%s,1) ON DUPLICATE KEY UPDATE visits = visits + 1", $row['id'], wp_date('Y-m-d')));
            }
            exit;
        }
        wp_die('Redirect was blocked.', 'Link unavailable', ['response' => 410]);
    }

    private static function admin_url($args = []) { return add_query_arg(array_merge(['page' => self::PAGE], $args), admin_url('admin.php')); }
    public static function menu() {
        add_menu_page('Dynamic QR Codes', 'Dynamic QR Codes', self::CAP, self::PAGE, [__CLASS__, 'screen'], 'dashicons-admin-links', 58);
    }
    public static function assets($hook) {
        if ($hook !== 'toplevel_page_' . self::PAGE) { return; }
        wp_enqueue_style('kqr-admin', plugin_dir_url(__FILE__) . 'assets/admin.css', [], self::VERSION);
        wp_enqueue_media();
        wp_enqueue_script('kqr-encoder', plugin_dir_url(__FILE__) . 'assets/qr-encoder.js', [], self::VERSION, true);
        wp_enqueue_script('kqr-designer', plugin_dir_url(__FILE__) . 'assets/designer.js', ['kqr-encoder'], self::VERSION, true);
        wp_localize_script('kqr-designer', 'KQR_CONFIG', [
            'urlTemplate' => self::short_url('KQRPLACEHOLDER'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'logoNonce' => wp_create_nonce('kqr_logo'),
        ]);
    }
    private static function require_admin($nonce) {
        if (!current_user_can(self::CAP)) { wp_die('Forbidden.', 'Forbidden', ['response' => 403]); }
        check_admin_referer($nonce);
    }
    private static function post_id() { return isset($_POST['id']) && is_scalar($_POST['id']) ? absint($_POST['id']) : 0; }
    public static function save_form() {
        self::require_admin('kqr_save');
        $id = self::post_id();
        $old = $id ? self::get($id) : null;
        if ($id && !$old) { wp_die('Link not found.', 'Not found', ['response' => 404]); }
        $input = wp_unslash($_POST);
        $input['enabled'] = isset($input['enabled']) ? 1 : 0;
        $input['forward_utm'] = isset($input['forward_utm']) ? 1 : 0;
        $row = self::persist($input, $old);
        if (is_wp_error($row)) { wp_die(esc_html($row->get_error_message()), 'Could not save', ['back_link' => true, 'response' => 400]); }
        if (isset($input['brand_default'])) {
            update_option('kqr_brand_defaults', array_intersect_key($row, array_flip(['foreground','background','style','logo_id','logo_size','logo_x','logo_y','logo_mode'])), false);
        }
        wp_safe_redirect(self::admin_url(['edit' => $row['id'], 'saved' => 1])); exit;
    }
    public static function save_settings_form() {
        self::require_admin('kqr_save_settings');
        $input = wp_unslash($_POST);
        $input['override'] = isset($input['override']) ? 1 : 0;
        $result = self::save_expiry_settings($input);
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), 'Could not save settings', ['back_link'=>true, 'response'=>400]);
        }
        wp_safe_redirect(self::admin_url(['settings'=>1,'settings_saved'=>1])); exit;
    }
    public static function save_prefix_form() {
        self::require_admin('kqr_save_prefix');
        $input = isset($_POST['prefix']) && is_string($_POST['prefix']) ? wp_unslash($_POST['prefix']) : null;
        $result = self::save_prefix($input);
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), 'Could not save prefix', ['back_link'=>true,'response'=>400]);
        }
        wp_safe_redirect(self::admin_url(['settings'=>1,'prefix_saved'=>1])); exit;
    }
    private static function remove($id) {
        global $wpdb;
        $deleted = $wpdb->delete(self::links_table(), ['id' => $id], ['%d']);
        if ($deleted !== 1) { return false; }
        $wpdb->delete(self::stats_table(), ['link_id' => $id], ['%d']);
        return true;
    }
    public static function delete_form() {
        self::require_admin('kqr_delete');
        if (!self::remove(self::post_id())) { wp_die('Could not delete the link.', 'Delete failed', ['response' => 400]); }
        wp_safe_redirect(self::admin_url(['deleted' => 1])); exit;
    }
    private static function logo_data($id) {
        if (get_post_type($id) !== 'attachment' || !in_array(get_post_mime_type($id), ['image/png','image/jpeg','image/webp'], true)) { return false; }
        $file = get_attached_file($id);
        if (!$file || !is_string($file)) { return false; }
        $meta = wp_get_attachment_metadata($id);
        $options = [];
        if (is_array($meta) && !empty($meta['sizes']['medium']['file'])) {
            $options[] = dirname($file) . '/' . basename($meta['sizes']['medium']['file']);
        }
        $options[] = $file;
        $uploads = wp_get_upload_dir();
        if (empty($uploads['basedir']) || !empty($uploads['error'])) { return false; }
        $root = realpath($uploads['basedir']);
        if (!$root) { return false; }
        $limit = 5 * 1024 * 1024;
        foreach ($options as $p) {
            $resolved = realpath($p);
            $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (!$resolved || strpos($resolved, $prefix) !== 0) { continue; }
            $relative = substr($resolved, strlen($prefix));
            if (validate_file($relative) !== 0) { continue; }
            $path = $root;
            foreach (explode(DIRECTORY_SEPARATOR, $relative) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..' ||
                    strpbrk($segment, '/\\:') !== false) { continue 2; }
                $path .= DIRECTORY_SEPARATOR . basename($segment);
            }
            if ($path !== $resolved || !is_file($path) || !is_readable($path)) { continue; }

            // Check the opened file against the uploads tree before reading any bytes.
            $stream = fopen($path, 'rb');
            if (!$stream) { continue; }
            try {
                clearstatcache(true);
                if (realpath($path) !== $path) { continue; }
                $opened = fstat($stream);
                $current = stat($path);
                if (!$opened || !$current || $opened['dev'] !== $current['dev'] ||
                    $opened['ino'] !== $current['ino'] || $opened['size'] > $limit) { continue; }
                $bytes = stream_get_contents($stream, $limit + 1);
            } finally {
                fclose($stream);
            }
            if (!$bytes || strlen($bytes) > $limit) { continue; }
            // Validate the exact bytes sent to the browser, without reopening the path.
            $image = @getimagesizefromstring($bytes);
            if (in_array($image['mime'] ?? '', ['image/png','image/jpeg','image/webp'], true)) {
                return ['mime' => $image['mime'], 'bytes' => $bytes];
            }
        }
        return false;
    }
    public static function logo() {
        if (!current_user_can(self::CAP)) { wp_die('Forbidden.', '', ['response' => 403]); }
        check_ajax_referer('kqr_logo');
        $id = isset($_GET['id']) && is_scalar($_GET['id']) ? absint($_GET['id']) : 0;
        $logo = self::logo_data($id);
        if (!$logo) { wp_die('Logo unavailable.', '', ['response' => 404]); }
        nocache_headers();
        header('Content-Type: ' . $logo['mime']);
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . strlen($logo['bytes']));
        echo $logo['bytes']; exit;
    }
    private static function list_rows($limit, $offset, $search = '') {
        global $wpdb;
        $links = self::links_table();
        $stats = self::stats_table();
        $like = '%' . $wpdb->esc_like($search) . '%';
        return $wpdb->get_results($wpdb->prepare("SELECT l.*, COALESCE((SELECT SUM(d.visits) FROM $stats d WHERE d.link_id=l.id),0) AS visits
            FROM $links l WHERE l.title LIKE %s OR l.slug LIKE %s ORDER BY l.id DESC LIMIT %d OFFSET %d", $like, $like, $limit, $offset), ARRAY_A);
    }
    private static function count_rows($search = '') {
        global $wpdb;
        $table = self::links_table();
        $like = '%' . $wpdb->esc_like($search) . '%';
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE title LIKE %s OR slug LIKE %s", $like, $like));
    }
    private static function daily($id, $days = 30) {
        global $wpdb;
        $table = self::stats_table();
        $start = (new DateTimeImmutable('today', wp_timezone()))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        return $wpdb->get_results($wpdb->prepare("SELECT day,visits FROM $table WHERE link_id=%d AND day >= %s ORDER BY day", $id, $start), ARRAY_A);
    }
    public static function csv() {
        self::require_admin('kqr_csv');
        $id = self::post_id();
        $row = self::get($id);
        if (!$row) { wp_die('Link not found.', '', ['response' => 404]); }
        global $wpdb;
        $table = self::stats_table();
        $daily = $wpdb->get_results($wpdb->prepare("SELECT day,visits FROM $table WHERE link_id=%d ORDER BY day", $id), ARRAY_A);
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="kqr-' . $row['slug'] . '-visits.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['date','visits'], ',', '"', '');
        foreach ($daily as $day) { fputcsv($out, [$day['day'], (int)$day['visits']], ',', '"', ''); }
        fclose($out); exit;
    }
    private static function serialize($row) {
        $row['short_url'] = self::short_url($row['slug']);
        $row['state'] = self::state($row);
        $row['expired_destination'] = (string)($row['expired_destination'] ?? '');
        $row['effective_expired_destination'] = self::expired_target($row) ?: '';
        $row['fallback_destination'] = $row['expired_destination'];
        $row['effective_fallback_destination'] = $row['effective_expired_destination'];
        $row += ['logo_size'=>18,'logo_x'=>0,'logo_y'=>0,'logo_mode'=>'auto'];
        foreach (['id','enabled','forward_utm','logo_id','logo_size','logo_x','logo_y','status_code','visits'] as $key) {
            if (isset($row[$key])) { $row[$key] = (int) $row[$key]; }
        }
        return $row;
    }
    public static function rest() {
        $perm = static function() { return current_user_can(self::CAP); };
        $ns = 'dynamic-qr-codes/v1';
        register_rest_route($ns, '/settings/prefix', [
            ['methods'=>'GET','permission_callback'=>$perm,'callback'=>static function() {
                return rest_ensure_response(self::prefix_settings());
            }],
            ['methods'=>'PUT,PATCH','permission_callback'=>$perm,'callback'=>static function($req) {
                $input = $req->get_json_params();
                $result = self::save_prefix(is_array($input) ? ($input['prefix'] ?? null) : null);
                return is_wp_error($result) ? $result : rest_ensure_response($result);
            }]
        ]);
        register_rest_route($ns, '/settings/expiration', [
            ['methods'=>'GET','permission_callback'=>$perm,'callback'=>static function() {
                return rest_ensure_response(self::expiry_settings());
            }],
            ['methods'=>'PUT,PATCH','permission_callback'=>$perm,'callback'=>static function($req) {
                $result = self::save_expiry_settings($req->get_json_params());
                return is_wp_error($result) ? $result : rest_ensure_response($result);
            }]
        ]);
        register_rest_route($ns, '/links', [
            ['methods'=>'GET','permission_callback'=>$perm,'callback'=>static function($req) {
                $limit = min(100,max(1,(int)($req['per_page'] ?? 25)));
                $page = min(1000000,max(1,(int)($req['page'] ?? 1)));
                $s = is_string($req['search']) ? sanitize_text_field($req['search']) : '';
                $response = rest_ensure_response(array_map([__CLASS__, 'serialize'], self::list_rows($limit, ($page-1)*$limit, $s)));
                $total = self::count_rows($s);
                $response->header('X-WP-Total', $total);
                $response->header('X-WP-TotalPages', (int)ceil($total/$limit));
                return $response;
            }],
            ['methods'=>'POST','permission_callback'=>$perm,'callback'=>static function($req) {
                $row = self::persist($req->get_json_params());
                return is_wp_error($row) ? $row : new WP_REST_Response(self::serialize($row), 201);
            }]
        ]);
        register_rest_route($ns, '/links/(?P<id>\d+)', [
            ['methods'=>'GET','permission_callback'=>$perm,'callback'=>static function($req) {
                $row = self::get((int)$req['id']);
                return $row ? rest_ensure_response(self::serialize($row)) : self::fail('Link not found.',404);
            }],
            ['methods'=>'PUT,PATCH','permission_callback'=>$perm,'callback'=>static function($req) {
                $row = self::get((int)$req['id']);
                if (!$row) { return self::fail('Link not found.',404); }
                $row = self::persist($req->get_json_params(), $row);
                return is_wp_error($row) ? $row : rest_ensure_response(self::serialize($row));
            }],
            ['methods'=>'DELETE','permission_callback'=>$perm,'callback'=>static function($req) {
                return self::remove((int)$req['id']) ? rest_ensure_response(['deleted'=>true]) : self::fail('Link not found or could not be deleted.',404);
            }]
        ]);
        register_rest_route($ns, '/links/(?P<id>\d+)/stats', [
            'methods'=>'GET','permission_callback'=>$perm,'callback'=>static function($req) {
                if (!self::get((int)$req['id'])) { return self::fail('Link not found.',404); }
                return rest_ensure_response(self::daily((int)$req['id'], min(365,max(1,(int)($req['days'] ?? 30)))));
            }
        ]);
    }

    public static function screen() {
        if (!current_user_can(self::CAP)) { return; }
        if (get_option('kqr_schema_version') !== self::VERSION) {
            echo '<div class="notice notice-error"><p>Dynamic QR Codes could not initialize its database. Check your database privileges and server logs.</p></div>';
            return;
        }
        $edit = isset($_GET['edit']) && is_scalar($_GET['edit']) ? absint($_GET['edit']) : 0;
        $is_new = isset($_GET['new']);
        $settings = isset($_GET['settings']);
        $row = !$settings ? ($edit ? self::get($edit) : ($is_new ? self::defaults() : null)) : null;
        ?>
        <div class="wrap kqr">
            <div class="kqr-head">
                <div><div class="kqr-brand"><span class="dashicons dashicons-admin-links"></span> <?php echo esc_html(get_bloginfo('name') ?: 'WordPress'); ?></div><h1>Dynamic QR Codes</h1><p>Branded QR codes and editable redirects on your own domain.</p></div>
                <div class="kqr-head-actions">
                    <?php if (!$settings): ?><a class="button" href="<?php echo esc_url(self::admin_url(['settings'=>1])); ?>">Settings</a><?php endif; ?>
                    <?php if ($row || $settings): ?><a class="button" href="<?php echo esc_url(self::admin_url()); ?>">All links</a><?php else: ?><a class="button button-primary kqr-primary" href="<?php echo esc_url(self::admin_url(['new'=>1])); ?>">+ Create link</a><?php endif; ?>
                </div>
            </div>
            <?php if (isset($_GET['saved'])): ?><div class="notice notice-success is-dismissible"><p>Link saved.</p></div><?php endif; ?>
            <?php if (isset($_GET['deleted'])): ?><div class="notice notice-success is-dismissible"><p>Link deleted.</p></div><?php endif; ?>
            <?php if ($edit && !$row): ?><div class="notice notice-error"><p>Link not found.</p></div><?php endif; ?>
            <?php if ($settings) { self::settings_screen(); } elseif ($row) { self::editor($row); } else { self::dashboard(); } ?>
        </div>
        <?php
    }

    private static function settings_screen() {
        $settings = self::expiry_settings();
        $prefix = self::prefix_settings();
        ?>
        <?php if (isset($_GET['prefix_saved'])): ?><div class="notice notice-success is-dismissible"><p>Short link prefix saved. Previous prefixes remain valid.</p></div><?php endif; ?>
        <?php if (isset($_GET['settings_saved'])): ?><div class="notice notice-success is-dismissible"><p>Fallback settings saved.</p></div><?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="kqr-panel kqr-settings kqr-prefix-settings">
            <input type="hidden" name="action" value="kqr_save_prefix">
            <?php wp_nonce_field('kqr_save_prefix'); ?>
            <h2>Short link prefix</h2>
            <label for="kqr-prefix">Current prefix</label>
            <input id="kqr-prefix" name="prefix" maxlength="30" value="<?php echo esc_attr($prefix['prefix']); ?>" pattern="[A-Za-z][A-Za-z0-9\-]{0,29}" required>
            <p class="description">Example: <code><?php echo esc_html(self::short_url('example')); ?></code>. Choose one unused path segment (such as qr or r). </p>
            <p class="description">All displayed URLs and newly generated QR codes use this prefix. Previously printed codes continue working through retained aliases. The short link slug and visit counts do not change.</p>
            <label>Retained valid prefixes</label>
            <div class="kqr-aliases"><?php foreach ($prefix['aliases'] as $alias): ?><code>/<?php echo esc_html($alias); ?>/</code><?php endforeach; ?></div>
            <?php if (!self::pretty()): ?><p class="kqr-expiry-note">Plain permalinks use ?kqr=slug instead of a prefix. The prefix is used when pretty permalinks are enabled.</p><?php endif; ?>
            <div class="kqr-actions"><button type="submit" class="button button-primary kqr-primary">Save prefix</button></div>
        </form>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="kqr-panel kqr-settings">
            <input type="hidden" name="action" value="kqr_save_settings">
            <?php wp_nonce_field('kqr_save_settings'); ?>
            <h2>Fallback landing pages</h2>
            <label for="kqr-global-expired">Global fallback landing page URL</label>
            <input type="url" id="kqr-global-expired" name="destination" maxlength="4000" value="<?php echo esc_attr($settings['destination']); ?>" placeholder="https://example.com/link-unavailable/">
            <p class="description">Used for inactive or expired links that have no individual fallback URL. Leave blank for the standard 410 unavailable response when no per-link fallback exists.</p>
            <label class="kqr-check"><input type="checkbox" id="kqr-global-override" name="override" value="1" <?php checked($settings['override'],1); ?>> Override all individual fallback URLs</label>
            <p class="description">When enabled, every inactive or expired link uses the global URL (which is required). Active links are unaffected. Fallback redirects always use HTTP 302.</p>
            <div class="kqr-actions"><button type="submit" class="button button-primary kqr-primary">Save settings</button><a class="button" href="<?php echo esc_url(self::admin_url()); ?>">Back to links</a></div>
        </form>
        <?php
    }

    private static function dashboard() {
        global $wpdb;
        $links = self::links_table(); $stats = self::stats_table();
        $search = isset($_GET['s']) && is_string($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $page = isset($_GET['pg']) && is_scalar($_GET['pg']) ? max(1, min(1000000, absint($_GET['pg']))) : 1;
        $total = self::count_rows($search);
        $rows = self::list_rows(25, ($page-1)*25, $search);
        $all = self::count_rows();
        $today = wp_date('Y-m-d');
        $active = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $links WHERE enabled=1 AND (expires_on='' OR expires_on >= %s)", $today));
        $visits = (int) $wpdb->get_var("SELECT COALESCE(SUM(visits),0) FROM $stats");
        $recent = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(visits),0) FROM $stats WHERE day >= %s", (new DateTimeImmutable('today', wp_timezone()))->modify('-29 days')->format('Y-m-d')));
        ?>
        <div class="kqr-metrics">
            <?php foreach (['Total links'=>$all,'Active links'=>$active,'Total visits'=>$visits,'Visits · last 30 days'=>$recent] as $label=>$value): ?>
            <div class="kqr-panel kqr-metric"><span><?php echo esc_html($label); ?></span><strong><?php echo esc_html(number_format_i18n($value)); ?></strong></div>
            <?php endforeach; ?>
        </div>
        <?php foreach (self::prefix_settings()['aliases'] as $alias): if (get_page_by_path($alias)): ?><div class="notice notice-warning"><p>A page already uses the <?php echo esc_html($alias); ?> slug; check that its child URLs do not overlap this plugin’s short links.</p></div><?php endif; endforeach; ?>
        <?php if (!self::pretty()): ?><div class="notice notice-warning"><p>Plain permalinks are enabled. Codes will use query-string short links. For path-based short links, configure pretty permalinks first. Keep old permalink URLs working after printing.</p></div><?php endif; ?>
        <section class="kqr-panel kqr-list">
            <div class="kqr-section-head"><h2>All links</h2>
                <form method="get"><input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>"><label class="screen-reader-text" for="kqr-search">Search links</label><input id="kqr-search" type="search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="Search campaigns"><button class="button">Search</button></form>
            </div>
            <div class="kqr-table-scroll"><table class="kqr-table"><thead><tr><th>Campaign / short link</th><th>Destination</th><th>Status</th><th>Visits</th><th></th></tr></thead><tbody>
            <?php foreach ($rows as $item): $state = self::state($item); ?>
                <tr><td><strong><a href="<?php echo esc_url(self::admin_url(['edit'=>$item['id']])); ?>"><?php echo esc_html($item['title']); ?></a></strong><span class="kqr-muted kqr-url"><?php echo esc_html(self::short_url($item['slug'])); ?></span></td><td><span class="kqr-url"><?php echo esc_html($item['destination']); ?></span></td><td><span class="kqr-status <?php echo esc_attr(strtolower($state)); ?>"><?php echo esc_html($state === 'Paused' ? 'Inactive' : $state); ?></span></td><td><?php echo esc_html(number_format_i18n((int)$item['visits'])); ?></td><td><a class="button" href="<?php echo esc_url(self::admin_url(['edit'=>$item['id']])); ?>">Manage</a></td></tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="5" class="kqr-empty"><?php echo $search ? 'No matching links.' : 'No QR codes yet. Create your first campaign to get started.'; ?></td></tr><?php endif; ?>
            </tbody></table></div>
            <?php if ($total > 25): ?><div class="kqr-pagination"><?php echo wp_kses_post(paginate_links(['base'=>str_replace(999999999,'%#%',self::admin_url(['s'=>$search,'pg'=>999999999])), 'format'=>'','current'=>$page,'total'=>(int)ceil($total/25)])); ?></div><?php endif; ?>
        </section><p class="kqr-muted">Visits count successful GET redirects, including direct clicks, repeat visitors and automated requests. They are not unique or confirmed camera scans.</p>
        <?php
    }

    private static function editor($r) {
        $id = (int)$r['id'];
        $expiration = self::expiry_settings();
        ?>
        <form id="kqr-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="kqr_save"><input type="hidden" name="id" value="<?php echo esc_attr($id); ?>">
            <?php wp_nonce_field('kqr_save'); ?>
            <div class="kqr-editor">
                <div class="kqr-fields">
                    <section class="kqr-panel"><h2><?php echo $id ? 'Edit campaign' : 'New campaign'; ?></h2>
                        <label for="kqr-title">Campaign name</label><input id="kqr-title" name="title" required maxlength="190" value="<?php echo esc_attr($r['title']); ?>" placeholder="Example campaign">
                        <label for="kqr-slug">Short link slug</label><input id="kqr-slug" name="slug" required maxlength="80" pattern="[a-z0-9][a-z0-9\-]{0,79}" <?php wp_readonly($id > 0); ?> value="<?php echo esc_attr($r['slug']); ?>" placeholder="my-link">
                        <div class="kqr-short"><code id="kqr-short-url"><?php echo esc_html($id ? self::short_url($r['slug']) : 'Enter a slug'); ?></code><button type="button" class="button" id="kqr-copy">Copy</button></div>
                        <p class="description">The slug is locked after saving so printed codes keep working.</p>
                        <label for="kqr-dest">Destination URL</label><input id="kqr-dest" name="destination" type="url" maxlength="4000" required value="<?php echo esc_attr($r['destination']); ?>" placeholder="https://example.com/landing-page/">
                        <div class="kqr-pair"><div><label for="kqr-code">Redirect</label><select id="kqr-code" name="status_code"><?php foreach ([302=>'302 · Temporary (recommended)',307=>'307 · Temporary',301=>'301 · Permanent',308=>'308 · Permanent'] as $code=>$label): ?><option value="<?php echo esc_attr($code); ?>" <?php selected($r['status_code'],$code); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></div><div><label for="kqr-expiry">Expires after (optional)</label><input id="kqr-expiry" type="date" name="expires_on" value="<?php echo esc_attr($r['expires_on']); ?>"></div></div>
                        <p class="description">Expiration uses your WordPress timezone. Permanent redirects can be cached and should not be used for editable campaigns.</p>
                        <label for="kqr-expired-destination">Fallback landing page URL (optional)</label>
                        <input id="kqr-expired-destination" name="expired_destination" type="url" maxlength="4000" value="<?php echo esc_attr($r['expired_destination'] ?? ''); ?>" placeholder="Use global default">
                        <p class="description">Redirects here with HTTP 302 when this link is inactive or expired. Leave blank to use the global default. <a href="<?php echo esc_url(self::admin_url(['settings'=>1])); ?>">Global fallback settings</a>.</p>
                        <?php if ($expiration['override']): ?><p class="kqr-expiry-note">Global override is enabled: inactive or expired links use <?php echo esc_html($expiration['destination']); ?> regardless of the individual URL.</p>
                        <?php elseif ($expiration['destination'] !== ''): ?><p class="kqr-muted kqr-break">Global default: <?php echo esc_html($expiration['destination']); ?></p>
                        <?php endif; ?>
                        <label class="kqr-check"><input type="checkbox" name="enabled" value="1" <?php checked($r['enabled'],1); ?>> Link is active</label>
                        <label class="kqr-check"><input type="checkbox" name="forward_utm" value="1" <?php checked($r['forward_utm'],1); ?>> Forward standard UTM parameters not already present at destination</label>
                    </section>
                    <section class="kqr-panel"><h2>QR appearance</h2><p class="kqr-muted">Choose a brand palette or customize the colors. Every code uses high error correction and a four-module quiet zone.</p>
                        <div class="kqr-palettes"><button type="button" data-fg="#000000" data-bg="#ffffff" title="Classic"><span style="background:#000000"></span>Classic</button><button type="button" data-fg="#12334b" data-bg="#ffffff"><span style="background:#12334b"></span>Navy</button><button type="button" data-fg="#164b3b" data-bg="#f5f8ed"><span style="background:#164b3b"></span>Forest</button><button type="button" data-fg="#4b2942" data-bg="#fff8ee"><span style="background:#4b2942"></span>Plum</button></div>
                        <div class="kqr-pair"><div><label for="kqr-fg">Foreground</label><div class="kqr-color"><input type="color" id="kqr-fg" name="foreground" value="<?php echo esc_attr($r['foreground']); ?>"><span id="kqr-fg-hex"></span></div></div><div><label for="kqr-bg">Background</label><div class="kqr-color"><input type="color" id="kqr-bg" name="background" value="<?php echo esc_attr($r['background']); ?>"><span id="kqr-bg-hex"></span></div></div></div>
                        <label for="kqr-style">Module style</label><select id="kqr-style" name="style"><?php foreach (['square'=>'Square (most reliable)','rounded'=>'Rounded','dots'=>'Dots'] as $value=>$label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected($r['style'],$value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select>
                        <label>Logo (optional)</label><input type="hidden" id="kqr-logo" name="logo_id" value="<?php echo esc_attr($r['logo_id']); ?>">
                        <div class="kqr-logo-controls"><button class="button" id="kqr-pick-logo" type="button">Choose media</button><button class="button" id="kqr-remove-logo" type="button">Remove logo</button><span id="kqr-logo-label" class="kqr-muted"></span></div>
                        <p class="description">Use a local PNG, JPEG or WebP logo. High contrast and a simple logo work best.</p>
                        <div class="kqr-logo-layout">
                            <label for="kqr-logo-mode">Centered logo format</label>
                            <select id="kqr-logo-mode" name="logo_mode"><option value="auto" <?php selected($r['logo_mode'] ?? 'auto','auto'); ?>>Adaptive QR (clear centered logo)</option><option value="compact" <?php selected($r['logo_mode'] ?? 'auto','compact'); ?>>Compact QR (integrated patterns)</option></select>
                            <p class="description">Adaptive QR selects a standard matrix size for a clear, exactly centered logo. Compact QR keeps the smaller matrix where possible and integrates necessary alignment patterns into the logo. Both preserve centering; custom offsets use clear regions.</p>
                            <label for="kqr-logo-size">Logo size <output id="kqr-logo-size-value" for="kqr-logo-size"><?php echo esc_html($r['logo_size'] ?? 18); ?>%</output></label>
                            <input type="range" id="kqr-logo-size" name="logo_size" min="8" max="22" step="1" value="<?php echo esc_attr($r['logo_size'] ?? 18); ?>">
                            <div class="kqr-pair">
                                <div><label for="kqr-logo-x">Horizontal offset <output id="kqr-logo-x-value" for="kqr-logo-x"><?php echo esc_html($r['logo_x'] ?? 0); ?>%</output></label><input type="range" id="kqr-logo-x" name="logo_x" min="-25" max="25" step="1" value="<?php echo esc_attr($r['logo_x'] ?? 0); ?>"><div class="kqr-range-ends"><span>Left</span><span>Right</span></div></div>
                                <div><label for="kqr-logo-y">Vertical offset <output id="kqr-logo-y-value" for="kqr-logo-y"><?php echo esc_html($r['logo_y'] ?? 0); ?>%</output></label><input type="range" id="kqr-logo-y" name="logo_y" min="-25" max="25" step="1" value="<?php echo esc_attr($r['logo_y'] ?? 0); ?>"><div class="kqr-range-ends"><span>Up</span><span>Down</span></div></div>
                            </div>
                            <div class="kqr-logo-controls"><button type="button" id="kqr-logo-center" class="button">Center logo</button><button type="button" id="kqr-logo-safe" class="button">Find safe position</button><button type="button" id="kqr-logo-reset" class="button">Reset size &amp; position</button></div>
                            <p class="description">Size is approximately a percentage of the QR matrix width. Zero offsets center the logo exactly. The adaptive format fits the logo at the center if needed. Only unsafe custom offsets are blocked.</p>
                        </div>
                        <label class="kqr-check"><input type="checkbox" name="brand_default" value="1"> Use this appearance as the default for new codes</label>
                    </section>
                    <div class="kqr-actions"><button type="submit" class="button button-primary kqr-primary">Save link</button><a href="<?php echo esc_url(self::admin_url()); ?>" class="button">Back to links</a></div>
                </div>
                <aside class="kqr-panel kqr-preview"><div class="kqr-section-head"><h2>QR preview</h2><span class="kqr-tag">Live</span></div>
                    <div id="kqr-preview" class="kqr-qr-frame" aria-label="QR code preview"><span class="kqr-muted">Enter a slug to preview.</span></div>
                    <p id="kqr-message" role="status" class="kqr-description">Preview encodes the short URL, not the destination.</p>
                    <label for="kqr-size">PNG resolution</label><select id="kqr-size"><option value="512">512 × 512 px</option><option value="1024" selected>1024 × 1024 px</option><option value="2048">2048 × 2048 px</option></select>
                    <div class="kqr-download"><button type="button" class="button button-primary kqr-primary" id="kqr-png" disabled>PNG</button><button type="button" class="button" id="kqr-svg" disabled>SVG</button></div>
                    <p class="description">SVG is ideal for vector print artwork. Save before printing, and test the final code on several phones.</p>
                    <p class="kqr-muted" id="kqr-download-note"><?php echo $id ? 'Save appearance changes to keep the same design for future downloads.' : 'Download is enabled after the link is saved.'; ?></p>
                    <input type="hidden" id="kqr-saved-id" value="<?php echo esc_attr($id); ?>">
                </aside>
            </div>
        </form>
        <?php if ($id): self::analytics($r); ?>
        <section class="kqr-panel kqr-danger"><h2>Delete link</h2><p>Deleting permanently breaks previously published QR codes and removes this link's visit statistics. Pause it instead if you may need it later.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="kqr-delete-form"><input type="hidden" name="action" value="kqr_delete"><input type="hidden" name="id" value="<?php echo esc_attr($id); ?>"><?php wp_nonce_field('kqr_delete'); ?><button type="submit" class="button kqr-delete">Delete permanently</button></form>
        </section>
        <?php endif;
    }

    private static function analytics($row) {
        global $wpdb;
        $id = (int)$row['id'];
        $table = self::stats_table();
        $total = (int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(visits),0) FROM $table WHERE link_id=%d",$id));
        $days = self::daily($id);
        $lookup = [];
        foreach ($days as $day) { $lookup[$day['day']] = (int)$day['visits']; }
        $max = max(1, $lookup ? max($lookup) : 0);
        $start = new DateTimeImmutable('today', wp_timezone());
        ?>
        <section class="kqr-panel kqr-analytics">
            <div class="kqr-section-head"><div><h2>Visit analytics</h2><p class="kqr-muted">Successful redirects · WordPress site timezone · last 30 days</p></div>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="kqr_csv"><input type="hidden" name="id" value="<?php echo esc_attr($id); ?>"><?php wp_nonce_field('kqr_csv'); ?><button class="button">Export CSV</button></form>
            </div>
            <div class="kqr-analytics-numbers"><div><span>Total visits</span><strong><?php echo esc_html(number_format_i18n($total)); ?></strong></div><div><span>Last 30 days</span><strong><?php echo esc_html(number_format_i18n(array_sum($lookup))); ?></strong></div></div>
            <div class="kqr-chart" aria-hidden="true"><?php for ($i=29;$i>=0;$i--): $date=$start->modify('-'.$i.' days')->format('Y-m-d'); $n=$lookup[$date]??0; ?><div title="<?php echo esc_attr($date.': '.$n.' visits'); ?>"><span style="height:<?php echo esc_attr(max(2,100*$n/$max)); ?>%"></span></div><?php endfor; ?></div>
            <div class="kqr-chart-labels"><span><?php echo esc_html($start->modify('-29 days')->format('M j')); ?></span><span><?php echo esc_html($start->format('M j')); ?></span></div>
            <details><summary>Daily visit counts</summary><table class="kqr-table"><thead><tr><th>Date</th><th>Visits</th></tr></thead><tbody><?php for ($i=0;$i<30;$i++): $date=$start->modify('-'.$i.' days')->format('Y-m-d'); ?><tr><td><?php echo esc_html($date); ?></td><td><?php echo esc_html(number_format_i18n($lookup[$date]??0)); ?></td></tr><?php endfor; ?></tbody></table></details>
        </section>
        <?php
    }
}
register_activation_hook(__FILE__, ['Dynamic_QR_Codes','activate']);
register_deactivation_hook(__FILE__, ['Dynamic_QR_Codes','deactivate']);
Dynamic_QR_Codes::init();
