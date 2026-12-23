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
    wp_set_current_user($admin_id);
    $response = kqr_smoke_request('POST', '/links', [
        'slug' => $slug, 'title' => 'Temporary smoke test', 'destination' => 'https://example.com/',
        'foreground' => '#12334b', 'background' => '#ffffff', 'style' => 'rounded', 'logo_id' => 0,
    ]);
    $created = $response->get_data();
    $id = isset($created['id']) ? (int)$created['id'] : 0;
    kqr_smoke_assert($response->get_status() === 201 && $id > 0, 'Create link via REST');
    $short_url = $created['short_url'];
    $response = kqr_smoke_request('POST', '/links', ['slug'=>$slug,'title'=>'Duplicate','destination'=>'https://example.com/']);
    kqr_smoke_assert($response->get_status() === 409, 'Duplicate slug is rejected');
    $response = kqr_smoke_request('PATCH', '/links/' . $id, ['destination'=>'https://example.org/test']);
    kqr_smoke_assert($response->get_status() === 200 && $response->get_data()['short_url'] === $short_url, 'Change destination while preserving short URL');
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
