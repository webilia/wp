<?php

// Use an installed, disposable WordPress site and the companion SDK checkout.
$bootstrap = getenv('WEBILIA_TEST_WORDPRESS_BOOTSTRAP');
if (!$bootstrap) {
    echo "Private announcement WordPress/MySQL integration skipped (no test WordPress configured).\n";
    return;
}
$sdk = getenv('WEBILIA_TEST_CONNECT_PATH');
if (!$sdk || !is_file($sdk . '/src/WordPress/WordPressStorage.php')) {
    throw new RuntimeException('Point WEBILIA_TEST_CONNECT_PATH to the companion SDK checkout.');
}
define('WEBILIA_CONNECT_KEY', 'disposable-private-announcement-test');
$_SERVER['HTTPS'] = 'on';
require $bootstrap;
spl_autoload_register(static function (string $class) use ($sdk): void {
    $prefix = 'Webilia\\Connect\\';
    if (strpos($class, $prefix) !== 0) return;
    $path = $sdk . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) require $path;
});
require __DIR__ . '/../src/PrivateAnnouncementClient.php';
require __DIR__ . '/../src/PrivateAnnouncementFeed.php';

use Webilia\Connect\WordPress\WordPressStorage;
use Webilia\WP\PrivateAnnouncementFeed;

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function fixtureConnection(string $revision): array
{
    $connectionIds = ['different_account' => 20, 'final_owner' => 30];
    return [
        'connection_id' => $connectionIds[$revision] ?? 10, 'credential' => 'wcx_' . $revision,
        'connection_revision' => $revision, 'status' => 'active', 'site_url' => 'https://example.test',
    ];
}

if (($argv[1] ?? '') === 'worker') {
    check(preg_match('/\A[a-zA-Z0-9_]*private_notice_probe_[a-f0-9]{12}\z/', $argv[2] ?? '') === 1, 'Use a temporary test options table.');
    $wpdb->options = $argv[2];
    $storage = new WordPressStorage();
    if ($argv[3] === 'disconnect') $storage->forgetConnection();
    else $storage->saveConnection(fixtureConnection($argv[3]));
    exit;
}

function otherRequest(string $table, string $revision): void
{
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', $table, $revision], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), 'Start an independent WordPress writer.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($process) === 0, "Independent WordPress writer failed: {$output}");
}

wp_set_current_user(1);
check(current_user_can('manage_options'), 'The disposable WordPress admin must be user 1.');
add_filter('pre_option_siteurl', static function () { return 'https://example.test'; });
$original = $wpdb->options;
$table = $wpdb->prefix . 'private_notice_probe_' . bin2hex(random_bytes(6));
check($wpdb->query("CREATE TABLE {$table} LIKE {$original}") !== false, 'Create an isolated copy of the real options table.');
$wpdb->options = $table;
$cacheKey = 'webilia_private_announcements_v1_listdom';
$storage = new WordPressStorage();
$feed = new PrivateAnnouncementFeed('listdom', [$storage, 'connectionSnapshot']);
$beforeQuery = $duringHttp = null;
$requests = 0;
$requestRevision = 'first';
add_filter('query', static function (string $sql) use (&$beforeQuery): string {
    if ($beforeQuery !== null) $beforeQuery($sql);
    return $sql;
});
add_filter('pre_http_request', static function ($pre, array $args, string $url) use (&$duringHttp, &$requests, &$requestRevision): array {
    check($url === 'https://api.webilia.com/v1/connect/communications/announcements?family=listdom', 'Only the private API request is intercepted.');
    check($args['headers']['Authorization'] === 'Bearer wcx_' . $requestRevision, 'The HTTP request uses the current persisted credential.');
    $requests++;
    if ($duringHttp !== null) {
        $callback = $duringHttp;
        $duringHttp = null;
        $callback();
    }
    return ['headers' => [], 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'body' => wp_json_encode(['data' => [
        'family' => 'listdom', 'server_time' => gmdate('c'), 'lease_seconds' => 1800, 'refresh_after_seconds' => 900,
        'notices' => [[
            'id' => '12345678-1234-4234-8234-000000000001', 'title' => 'Notice for ' . $requestRevision,
            'category' => 'educational', 'html' => '<p>Private body</p>', 'published_at' => gmdate('c', time() - 60), 'expires_at' => gmdate('c', time() + 900),
        ]],
        'next_cursor' => null,
    ]])];
}, 10, 3);

try {
    $storage->saveConnection(fixtureConnection('first'));
    $stale = $storage->connectionSnapshot();
    check($feed->snapshot()['items'][0]['title'] === 'Notice for first', 'The first snapshot is published.');
    check($storage->connection()['credential'] === 'wcx_first', 'Prime the real WordPress option cache.');
    otherRequest($table, 'reconnected');
    check($storage->connection()['credential'] === 'wcx_first', 'The first request retains the stale cached option after a concurrent reconnect.');
    check($storage->connectionSnapshot()['connection']['credential'] === 'wcx_reconnected', 'The SDK bypasses the stale option cache.');
    $requestRevision = 'reconnected';
    check($feed->snapshot()['items'][0]['title'] === 'Notice for reconnected', 'A reconnect replaces the old account snapshot.');

    $staleFeed = new PrivateAnnouncementFeed('listdom', static function () use ($stale): array { return $stale; });
    check($staleFeed->snapshot(true)['items'] === [] && $requests === 2, 'A stale snapshot cannot claim or display the new feed.');
    check($feed->snapshot()['items'][0]['title'] === 'Notice for reconnected', 'The stale claim leaves the newer cache intact.');

    $wpdb->delete($table, ['option_name' => $cacheKey]);
    $beforeQuery = static function (string $sql) use (&$beforeQuery, $feed): void {
        if (strpos($sql, 'INSERT IGNORE') !== 0) return;
        $beforeQuery = null;
        $feed->invalidate();
    };
    check($feed->snapshot(true)['items'] === [] && $requests === 2, 'Invalidation of an empty cache prevents a pending first claim.');

    $duringHttp = static function () use ($feed, &$requests): void {
        $before = $requests;
        check($feed->snapshot(true)['items'] === [] && $requests === $before, 'A competing refresh cannot claim the active request.');
    };
    check($feed->snapshot(true)['items'][0]['title'] === 'Notice for reconnected', 'The owning request can finish.');
    $duringHttp = [$feed, 'invalidate'];
    check($feed->snapshot(true)['items'] === [], 'Invalidation during HTTP prevents the owning request from publishing.');
    $duringHttp = static function () use ($table): void { otherRequest($table, 'disconnect'); };
    check($feed->snapshot(true)['items'] === [], 'Disconnect during HTTP prevents publication of the response.');
    check($storage->connection() !== null && $storage->connectionSnapshot() === null, 'A cached credential cannot preserve authorization after disconnect.');

    otherRequest($table, 'different_account');
    $requestRevision = 'different_account';
    $beforeQuery = static function (string $sql) use (&$beforeQuery, $table): void {
        if (strpos($sql, 'UPDATE ' . $table . ' AS feed JOIN') !== 0 || strpos($sql, 'lease_until') === false) return;
        $beforeQuery = null;
        otherRequest($table, 'final_owner');
    };
    // Start from a tombstone so the claim itself contains no items.
    $feed->invalidate();
    check($feed->snapshot(true)['items'] === [] && $beforeQuery === null, 'A reconnect between the final connection read and cache write fences the write.');
    $requestRevision = 'final_owner';
    check($feed->snapshot()['items'][0]['title'] === 'Notice for final_owner', 'A new owner can publish its own snapshot.');

    $beforeQuery = static function (string $sql) use (&$beforeQuery, $table): void {
        if (strpos($sql, 'SELECT feed.option_value') !== 0) return;
        $beforeQuery = null;
        otherRequest($table, 'disconnect');
    };
    check($feed->snapshot()['items'] === [] && $beforeQuery === null, 'The final guarded read cannot serve a just-disconnected credential.');
    echo "Private announcement integration passed with WordPress " . get_bloginfo('version') . " and MySQL " . $wpdb->db_version() . ".\n";
} finally {
    $beforeQuery = null;
    $wpdb->options = $original;
    $wpdb->query("DROP TABLE {$table}");
}
