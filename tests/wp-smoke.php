<?php
/**
 * Staging only: wp --user=<admin> eval-file wp-content/plugins/dynamic-qr-codes/tests/wp-smoke.php
 * Exercises authenticated REST CRUD, permission checks and validation. The temporary
 * link is deleted at the end. Does not make network requests or modify existing links.
 */
if (!defined('WP_CLI') || !WP_CLI || !defined('ABSPATH')) {
    exit;
}
if (!class_exists('Dynamic_QR_Codes') || !current_user_can('manage_options')) {
    WP_CLI::error('Activate the plugin and run as a WordPress Administrator on staging.');
}
function kqr_smoke_request($method, $path, $body = null) {
    $request = new WP_REST_Request($method, '/dynamic-qr-codes/v1' . $path);
    if ($body !== null) {
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($body));
    }
    return rest_do_request($request);
}
function kqr_smoke_assert($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
    WP_CLI::log('PASS: ' . $message);
}
$admin_id = get_current_user_id();
$id = 0;
$slug = 'smoke-' . strtolower(wp_generate_password(14, false, false));
$error = null;
try {
    wp_set_current_user(0);
    $response = kqr_smoke_request('GET', '/links');
    kqr_smoke_assert(in_array($response->get_status(), [401,403], true), 'Unauthenticated listing is rejected');
    $response = kqr_smoke_request('GET', '/settings/expiration');
    kqr_smoke_assert(in_array($response->get_status(), [401,403], true), 'Unauthenticated global settings are rejected');
    $response = kqr_smoke_request('GET', '/settings/prefix');
    kqr_smoke_assert(in_array($response->get_status(), [401,403], true), 'Unauthenticated prefix settings are rejected');
    wp_set_current_user($admin_id);
    Dynamic_QR_Codes::upgrade();
    $response = kqr_smoke_request('GET', '/settings/expiration');
    kqr_smoke_assert($response->get_status() === 200 && array_key_exists('override', $response->get_data()), 'Read global expiration settings');
    $response = kqr_smoke_request('GET', '/settings/prefix');
    kqr_smoke_assert($response->get_status() === 200 && in_array('go', $response->get_data()['aliases'], true), 'Read prefix and legacy aliases');
    $response = kqr_smoke_request('PATCH', '/settings/prefix', ['prefix'=>'not/a/prefix']);
    kqr_smoke_assert($response->get_status() === 400, 'Invalid prefix is rejected');
    $rule = new ReflectionMethod('Dynamic_QR_Codes','rewrite_rule');
    $rule->setAccessible(true);
    $pattern = '~' . $rule->invoke(null, ['go','qr','r-links']) . '~D';
    foreach (['go','qr','r-links'] as $alias) {
        kqr_smoke_assert(preg_match($pattern, $alias . '/test-campaign/', $matches) === 1 && $matches[1] === 'test-campaign', 'Alias routes preserve the same campaign slug: ' . $alias);
    }
    kqr_smoke_assert(preg_match($pattern, 'unregistered/test-campaign/', $matches) === 0, 'Unregistered paths are not matched');
    // Deliberately invalid settings requests to check validation without changing site settings.
    $response = kqr_smoke_request('PATCH', '/settings/expiration', ['destination'=>'','override'=>1]);
    kqr_smoke_assert($response->get_status() === 400, 'Global override requires a valid destination');
    $response = kqr_smoke_request('PATCH', '/settings/expiration', ['destination'=>'javascript:alert(1)', 'override'=>0]);
    kqr_smoke_assert($response->get_status() === 400, 'Invalid global destination is rejected');
    $response = kqr_smoke_request('POST', '/links', [
        'slug' => $slug, 'title' => 'Temporary smoke test', 'destination' => 'https://example.com/',
        'foreground' => '#12334b', 'background' => '#ffffff', 'style' => 'rounded', 'logo_id' => 0,
        'logo_size' => 14, 'logo_x' => -10, 'logo_y' => 6, 'logo_mode' => 'compact',
        'fallback_destination' => 'https://example.org/expired/',
    ]);
    $created = $response->get_data();
    $id = isset($created['id']) ? (int)$created['id'] : 0;
    kqr_smoke_assert($response->get_status() === 201 && $id > 0, 'Create link via REST');
    $short_url = $created['short_url'];
    kqr_smoke_assert($created['logo_size'] === 14 && $created['logo_x'] === -10 && $created['logo_y'] === 6 && $created['logo_mode'] === 'compact', 'Logo layout persists');
    kqr_smoke_assert($created['expired_destination'] === 'https://example.org/expired/', 'Individual fallback landing page persists');
    $resolve = new ReflectionMethod('Dynamic_QR_Codes', 'expired_target');
    $resolve->setAccessible(true);
    $local = ['expired_destination'=>'https://example.org/expired/'];
    $default = ['destination'=>'https://example.com/global-expired/','override'=>0];
    kqr_smoke_assert($resolve->invoke(null, $local, $default) === $local['expired_destination'], 'Individual URL takes precedence over global default');
    kqr_smoke_assert($resolve->invoke(null, ['expired_destination'=>''], $default) === $default['destination'], 'Blank individual URL uses global default');
    $default['override'] = 1;
    kqr_smoke_assert($resolve->invoke(null, $local, $default) === $default['destination'], 'Global override takes precedence over individual URL');
    kqr_smoke_assert($resolve->invoke(null, [], ['destination'=>'','override'=>0]) === false, 'No expired destination falls back to 410');
    kqr_smoke_assert($created['fallback_destination'] === $created['expired_destination'], 'REST fallback alias resolves to original field');
    $route = new ReflectionMethod('Dynamic_QR_Codes', 'route_target');
    $route->setAccessible(true);
    $sample = ['enabled'=>1,'expires_on'=>'','destination'=>'https://example.org/current/','status_code'=>307,'expired_destination'=>$local['expired_destination']];
    $global = ['destination'=>'https://example.com/unavailable/','override'=>0];
    kqr_smoke_assert($route->invoke(null,$sample,$global) === ['destination'=>$sample['destination'],'code'=>307,'fallback'=>false], 'Active link retains its normal destination and status');
    foreach ([['enabled'=>0], ['expires_on'=>'2000-01-01'], ['enabled'=>0,'expires_on'=>'2000-01-01']] as $changes) {
        $row = array_merge($sample,$changes);
        kqr_smoke_assert($route->invoke(null,$row,$global) === ['destination'=>$local['expired_destination'],'code'=>302,'fallback'=>true], 'Inactive/expired route uses individual fallback');
        kqr_smoke_assert($route->invoke(null,array_merge($row,['expired_destination'=>'']),$global)['destination'] === $global['destination'], 'Inactive/expired route uses global default');
        kqr_smoke_assert($route->invoke(null,$row,array_merge($global,['override'=>1]))['destination'] === $global['destination'], 'Inactive/expired route uses global override');
        kqr_smoke_assert($route->invoke(null,array_merge($row,['expired_destination'=>'']),['destination'=>'','override'=>0])['code'] === 410, 'No fallback yields 410');
    }
    $response = kqr_smoke_request('POST', '/links', ['slug'=>$slug,'title'=>'Duplicate','destination'=>'https://example.com/']);
    kqr_smoke_assert($response->get_status() === 409, 'Duplicate slug is rejected');
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['destination'=>'https://example.org/test']);
    kqr_smoke_assert($response->get_status() === 200 && $response->get_data()['short_url'] === $short_url, 'Change destination while preserving short URL');
    kqr_smoke_assert($response->get_data()['logo_size'] === 14 && $response->get_data()['expired_destination'] === $local['expired_destination'], 'Unrelated edits preserve the logo and expired destination');
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['logo_mode'=>'nonstandard']);
    kqr_smoke_assert($response->get_status() === 400, 'Invalid logo format is rejected');
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['logo_size'=>23]);
    kqr_smoke_assert($response->get_status() === 400, 'Oversized logo is rejected');
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['logo_x'=>-26]);
    kqr_smoke_assert($response->get_status() === 400, 'Out-of-range logo position is rejected');
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['expired_destination'=>$short_url]);
    kqr_smoke_assert($response->get_status() === 400, 'Expired-link redirect loop is rejected');
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['expires_on'=>'2000-01-01']);
    kqr_smoke_assert($response->get_status() === 200 && $response->get_data()['state'] === 'Expired', 'Expired state is recognized');
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['slug'=>$slug . '-changed']);
    kqr_smoke_assert($response->get_status() === 400, 'Changing slug is rejected');
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['destination'=>'javascript:alert(1)']);
    kqr_smoke_assert($response->get_status() === 400, 'Non-HTTP destination is rejected');
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['destination'=>$short_url]);
    kqr_smoke_assert($response->get_status() === 400, 'Direct short-link loop is rejected');
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['foreground'=>'#eeeeee']);
    kqr_smoke_assert($response->get_status() === 400, 'Low contrast is rejected');
    $response = kqr_smoke_request('GET', '/links/' . $id);
    $saved = $response->get_data();
    kqr_smoke_assert(
        $response->get_status() === 200 && $saved['destination'] === 'https://example.org/test'
        && $saved['short_url'] === $short_url && $saved['foreground'] === '#12334b',
        'Valid edits persist and rejected edits leave the link unchanged'
    );
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['enabled'=>0]);
    kqr_smoke_assert($response->get_status() === 200 && $response->get_data()['state'] === 'Paused', 'Pause link');
    $response = kqr_smoke_request('GET', '/links/' . $id . '/stats');
    kqr_smoke_assert($response->get_status() === 200, 'Read aggregate stats');
} catch (Throwable $e) {
    $error = $e->getMessage();
} finally {
    wp_set_current_user($admin_id);
    if ($id) {
        $response = kqr_smoke_request('DELETE', '/links/' . $id);
        if ($response->get_status() !== 200) {
            $error = ($error ? $error . '; ' : '') . 'Could not delete temporary link ' . $slug;
        }
    }
}
if ($error) { WP_CLI::error($error); }
$response = kqr_smoke_request('GET', '/links/' . $id);
if ($response->get_status() !== 404) {
    WP_CLI::error('Expected a deleted link to return 404.');
}
WP_CLI::success('REST smoke test passed; temporary link removed.');
