<?php

require __DIR__ . '/../src/PrivateAnnouncementClient.php';
require __DIR__ . '/../src/PrivateAnnouncementFeed.php';

use Webilia\WP\PrivateAnnouncementFeed;

final class WP_Error {}

final class PrivateAnnouncementTestDatabase
{
    public string $options = 'wp_options';
    public array $rows = [];
    public $beforeWrite = null;

    public function prepare(string $sql, ...$args): array { return [$sql, $args]; }

    public function get_var(array $query): ?string
    {
        [$sql, $args] = $query;
        $table = $this->table($sql);
        if (count($args) === 3) {
            [$option, $fingerprint, $name] = $args;
            if (!$this->matchesConnection($table, $option, $fingerprint)) return null;
        } else {
            [$name] = $args;
        }
        return $this->rows[$table][$name] ?? null;
    }

    public function query(array $query): int
    {
        [$sql, $args] = $query;
        $table = $this->table($sql);
        if ($this->beforeWrite !== null) {
            $hook = $this->beforeWrite;
            $this->beforeWrite = null;
            $hook();
        }
        if (strpos($sql, 'INSERT IGNORE') === 0) {
            [$name, $value, $option, $fingerprint] = $args;
            if (isset($this->rows[$table][$name]) || !$this->matchesConnection($table, $option, $fingerprint)) return 0;
            $this->rows[$table][$name] = $value;
            return 1;
        }
        if (strpos($sql, 'UPDATE') === 0) {
            if (count($args) === 5) {
                [$option, $fingerprint, $value, $name, $expected] = $args;
                if (!$this->matchesConnection($table, $option, $fingerprint)) return 0;
            } else {
                [$value, $name, $expected] = $args;
            }
            if (($this->rows[$table][$name] ?? null) !== $expected) return 0;
            $this->rows[$table][$name] = $value;
            return 1;
        }
        if (strpos($sql, 'INSERT INTO') === 0) {
            [$name, $value] = $args;
            $this->rows[$table][$name] = $value;
            return 1;
        }
        throw new RuntimeException('Unexpected SQL in private announcement test.');
    }

    private function matchesConnection(string $table, string $option, string $fingerprint): bool
    {
        $value = $this->rows[$table][$option] ?? null;
        return is_string($value) && hash('sha256', $value) === $fingerprint;
    }

    private function table(string $sql): string
    {
        if (!preg_match('/\b(wp(?:_\d+)?_options)\b/', $sql, $matches)) throw new RuntimeException('Expected a site-local option table.');
        return $matches[1];
    }
}

$wpdb = new PrivateAnnouncementTestDatabase();
$responses = $requests = [];
$siteUrl = 'https://example.test';
$authorized = true;
function wp_safe_remote_get($url, $args)
{
    $GLOBALS['requests'][] = [$url, $args];
    if (!$GLOBALS['responses']) throw new RuntimeException('Unexpected private announcement request.');
    $response = array_shift($GLOBALS['responses']);
    return is_callable($response) ? $response() : $response;
}
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_json_encode($value) { return json_encode($value); }
function get_site_url() { return $GLOBALS['siteUrl']; }
function current_user_can($capability) { return $capability === 'manage_options' && $GLOBALS['authorized']; }
function wp_salt($scheme) { return 'private-announcement-test-' . $scheme; }
function wp_parse_url($url) { return parse_url($url); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); }
function sanitize_text_field($value) { return strip_tags($value); }
function wp_kses_post($value) { return strip_tags($value, '<p>'); }
function esc_url_raw($value, $protocols) { return in_array(parse_url($value, PHP_URL_SCHEME), $protocols, true) ? $value : ''; }

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function page(array $items, int $lease = 1800, ?string $cursor = null, string $family = 'listdom'): array
{
    return ['code' => 200, 'body' => json_encode(['data' => [
        'family' => $family, 'server_time' => '2030-01-01T00:00:00+00:00', 'lease_seconds' => $lease,
        'refresh_after_seconds' => min(900, $lease), 'notices' => $items, 'next_cursor' => $cursor,
    ]])];
}

function notice(int $number, string $expiration = '2030-01-01T01:00:00+00:00'): array
{
    return [
        'id' => sprintf('12345678-1234-4234-8234-%012d', $number),
        'category' => 'educational', 'title' => '<b>Private update</b>', 'html' => '<p>Content</p><iframe></iframe>',
        'cta_url' => 'javascript:alert(1)', 'cta_label' => 'Read',
        'published_at' => '2029-12-30T00:00:00Z', 'expires_at' => $expiration,
    ];
}

$connection = ['connection_id' => 10, 'status' => 'active', 'site_url' => 'https://EXAMPLE.test:443/', 'credential' => 'wcx_first', 'connection_revision' => 'one'];
$provider = static function () use (&$connection, $wpdb): ?array {
    $option = 'webilia_connect_connection';
    if ($connection === null) {
        unset($wpdb->rows[$wpdb->options][$option]);
        return null;
    }
    $value = json_encode($connection);
    $wpdb->rows[$wpdb->options][$option] = $value;
    return ['connection' => $connection, 'option_name' => $option, 'fingerprint' => hash('sha256', $value)];
};
$feed = new PrivateAnnouncementFeed('listdom', $provider);
$time = time();
$responses[] = page([notice(1, '2030-01-01T00:01:00Z')], 3600);
$first = $feed->snapshot();
check($first['available'] && count($first['items']) === 1, 'The first authenticated refresh returns the notice.');
check($first['lease_until'] >= $time + 1800 && $first['lease_until'] <= time() + 1800, 'The lease is capped at 30 minutes on the local clock.');
check($first['items'][0]['expires_at'] <= time() + 60, 'Individual expiry is bounded by its server-relative deadline.');
check($first['items'][0]['id'] === notice(1)['id'] && $first['items'][0]['title'] === 'Private update'
    && $first['items'][0]['html'] === '<p>Content</p>' && $first['items'][0]['cta_url'] === '', 'IDs are preserved and display content is cleaned.');
check($requests[0][0] === 'https://api.webilia.com/v1/connect/communications/announcements?family=listdom'
    && $requests[0][1]['headers']['Authorization'] === 'Bearer wcx_first' && $requests[0][1]['redirection'] === 0, 'Authentication is sent only to the private HTTPS endpoint.');
check(strpos($wpdb->rows['wp_options']['webilia_private_announcements_v1_listdom'], $connection['credential']) === false, 'The feed option never stores the bearer credential.');
check($feed->snapshot() === $first && count($requests) === 1, 'An unexpired snapshot avoids an extra refresh.');

$authorized = false;
check($feed->snapshot()['items'] === [] && count($requests) === 1, 'An unauthorized WordPress user cannot read or fetch private items.');
$authorized = true;
$siteUrl = 'https://clone.example.test';
check($feed->snapshot()['items'] === [] && count($requests) === 1, 'A copied connection cannot be used from a different site URL.');
$siteUrl = 'https://example.test';
$responses[] = page([notice(1)]);
$feed->snapshot(true);

$daytidy = new PrivateAnnouncementFeed('daytidy', $provider);
$responses[] = page([notice(2)], 120, null, 'daytidy');
check($daytidy->snapshot()['items'][0]['id'] === notice(2)['id'], 'Product families use independent caches.');
check($feed->snapshot()['items'][0]['id'] === notice(1)['id'], 'A refresh for another family preserves this family.');
$wpdb->options = 'wp_2_options';
$responses[] = page([]);
check($feed->snapshot()['items'] === [], 'A different blog does not read the first blog cache.');
$wpdb->options = 'wp_options';
check(count($feed->snapshot()['items']) === 1, 'Returning to the first blog restores only its own data.');

$responses[] = new WP_Error();
check(count($feed->snapshot(true)['items']) === 1, 'A transient outage can use a valid lease.');
$key = 'webilia_private_announcements_v1_listdom';
$state = json_decode($wpdb->rows['wp_options'][$key], true);
$state['lease_until'] = time() - 1;
$wpdb->rows['wp_options'][$key] = json_encode($state);
check($feed->snapshot()['items'] === [], 'An expired lease fails closed during backoff.');
foreach ([401, 403, 404, 422] as $status) {
    $responses[] = page([notice(1)]);
    $feed->snapshot(true);
    $responses[] = ['code' => $status, 'body' => '{}'];
    check($feed->snapshot(true)['items'] === [], "HTTP {$status} clears a previously authorized snapshot.");
}

$responses[] = page([notice(1)]);
$feed->snapshot(true);
$responses[] = page([]);
check($feed->snapshot(true)['items'] === [], 'A complete empty refresh clears the previous contents.');

$responses[] = page([], 90, 'first+/=');
$responses[] = page([notice(3)], 120, 'second');
$responses[] = page([], 45, 'third');
$time = time();
$partial = $feed->snapshot(true);
check(count($partial['items']) === 1 && $partial['lease_until'] <= time() + 45, 'A bounded partial refresh uses the shortest lease, including from an empty page.');
check(strpos($requests[count($requests) - 2][0], 'cursor=first%2B%2F%3D') !== false, 'Continuation cursors are opaque and URL-encoded.');
$responses[] = page([notice(4)], 30);
$complete = $feed->snapshot();
check(array_column($complete['items'], 'id') === [notice(3)['id'], notice(4)['id']]
    && $complete['lease_until'] <= time() + 30 && $complete['lease_until'] > $time, 'Later requests continue from the cursor and preserve the earliest deadline.');

$staleSnapshot = $provider();
$responses[] = static function () use (&$connection, $feed): array {
    $connection['connection_revision'] = 'two';
    $connection['credential'] = 'wcx_second';
    $GLOBALS['responses'][] = page([notice(5)]);
    check($feed->snapshot(true)['items'][0]['id'] === notice(5)['id'], 'Reauthorization can publish a fresh snapshot during the old refresh.');
    return page([notice(6)]);
};
check($feed->snapshot(true)['items'] === [], 'The in-flight old credential response is discarded.');
check($feed->snapshot()['items'][0]['id'] === notice(5)['id'], 'The stale refresh cannot overwrite or delete the new credential snapshot.');
$stale = new PrivateAnnouncementFeed('listdom', static function () use ($staleSnapshot): array { return $staleSnapshot; });
check($stale->snapshot(true)['items'] === [] && $feed->snapshot()['items'][0]['id'] === notice(5)['id'], 'An old connection witness cannot claim newer cache data.');
$wpdb->beforeWrite = static function () use ($feed): void { $feed->invalidate(); };
check($feed->snapshot(true)['items'] === [], 'Invalidation before a claim prevents the HTTP request.');
$responses[] = page([notice(5)]);
$feed->snapshot(true);
$responses[] = static function () use ($feed): array {
    $feed->invalidate();
    return page([notice(7)]);
};
check($feed->snapshot(true)['items'] === [] && isset(json_decode($wpdb->rows['wp_options'][$key], true)['invalidated']), 'An explicit invalidation fences an in-flight refresh on the same credential.');

$responses[] = page([notice(8)]);
$feed->snapshot(true);
$connection = null;
check($feed->snapshot()['items'] === [] && isset(json_decode($wpdb->rows['wp_options'][$key], true)['invalidated']), 'A disconnected site discards its cached lease and notices.');
check($responses === [], 'All simulated requests were consumed.');

echo "Private announcement checks passed.\n";
