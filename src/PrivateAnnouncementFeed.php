<?php

namespace Webilia\WP;

use InvalidArgumentException;

/** Site-local, opt-in cache for private Connect announcements. */
final class PrivateAnnouncementFeed
{
    private const DISPLAY_LIMIT = 50;
    private const PAGES_PER_REFRESH = 3;
    private const RETRY_SECONDS = 60;

    /** @var string */
    private string $family;
    /** @var string */
    private string $option;
    /** @var string */
    private string $capability;
    /** @var callable(): (array{connection: array<string, mixed>, option_name: string, fingerprint: string}|null) */
    private $connectionProvider;

    /**
     * @param string $family
     * @param callable(): (array{connection: array<string, mixed>, option_name: string, fingerprint: string}|null) $connectionProvider
     * @param string $capability
     */
    public function __construct(string $family, callable $connectionProvider, string $capability = 'manage_options')
    {
        if (!preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $family) || $capability === '') {
            throw new InvalidArgumentException('A valid announcement family and capability are required.');
        }

        $this->family = $family;
        $this->option = 'webilia_private_announcements_v1_' . $family;
        $this->capability = $capability;
        $this->connectionProvider = $connectionProvider;
    }

    /**
     * @param bool $forceRefresh
     * @return array{items: array<int, array<string, mixed>>, available: bool, lease_until: int, refresh_at: int}
     */
    public function snapshot(bool $forceRefresh = false): array
    {
        if (!current_user_can($this->capability)) return $this->visible([]);
        global $wpdb;
        $table = $wpdb->options;
        $raw = $this->read($table);
        $connection = $this->connection();
        if ($table !== $wpdb->options) return $this->visible([]);
        if ($connection === null) {
            $this->clearIfCurrent($table, $raw);
            return $this->visible([]);
        }

        $state = $this->state($raw, $connection['binding']);
        $now = time();
        if (($state['busy_until'] ?? 0) > $now
            || (!$forceRefresh && (($state['retry_at'] ?? 0) > $now
                || (!isset($state['next_cursor']) && ($state['refresh_at'] ?? 0) > $now)))) {
            return $this->currentSnapshot($table);
        }

        // A compare-and-swap claim fences competing refreshes and an explicit
        // invalidation. HTTP calls never run while holding a database lock.
        unset($state['request'], $state['busy_until']);
        $claim = wp_json_encode($state + ['binding' => $connection['binding'],
            'request' => bin2hex(random_bytes(16)), 'busy_until' => $now + 30,
        ]);
        if (!is_string($claim) || !$this->replace($table, $raw, $claim, $connection)) {
            return $this->currentSnapshot($table);
        }

        $replacement = $this->refresh($connection['credential'], $state);
        $current = $this->connection();
        if ($current === null || $table !== $wpdb->options || !hash_equals($connection['binding'], $current['binding'])) {
            $this->clearIfCurrent($table, $claim);
            return $this->visible([]);
        }

        $encoded = wp_json_encode($replacement + ['binding' => $current['binding']]);
        if (!is_string($encoded) || !$this->replace($table, $claim, $encoded, $current)) {
            $this->clearIfCurrent($table, $claim);
            return $this->visible([]);
        }

        return $this->currentSnapshot($table);
    }

    /**
     * Clear this family's cache when its connection or preferences change.
     * @return void
     */
    public function invalidate(): void
    {
        global $wpdb;
        // Keep a unique empty state so an invalidation also fences a refresh
        // that read an empty cache and has yet to claim it.
        $empty = $this->emptyState();
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
            ON DUPLICATE KEY UPDATE option_value = %s",
            $this->option, $empty, $empty
        ));
    }

    /**
     * @param string $credential
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function refresh(string $credential, array $state): array
    {
        $client = new PrivateAnnouncementClient();
        $aggregate = ($state['lease_until'] ?? 0) > time() && isset($state['next_cursor']) ? $state : [];
        $cursor = $aggregate['next_cursor'] ?? null;
        $visited = $cursor === null ? [] : [$cursor => true];
        for ($pageNumber = 0; $pageNumber < self::PAGES_PER_REFRESH; $pageNumber++) {
            $page = $client->fetch($this->family, $credential, $cursor);
            if ($page['status'] === 'transient') {
                $fallback = $aggregate ?: $state;
                $fallback = ($fallback['lease_until'] ?? 0) > time() ? $fallback : [];
                $fallback['retry_at'] = time() + self::RETRY_SECONDS;
                return $fallback;
            }

            if ($page['status'] !== 'success' || $page['lease_until'] <= time()) {
                return ['retry_at' => time() + self::RETRY_SECONDS];
            }

            $items = array_filter(($aggregate['items'] ?? []) + $page['items'], static function (array $item): bool {
                return $item['expires_at'] > time();
            });
            $cursor = count($items) >= self::DISPLAY_LIMIT ? null : $page['next_cursor'];
            if ($cursor !== null && isset($visited[$cursor])) return ['retry_at' => time() + self::RETRY_SECONDS];

            $aggregate = [
                'items' => array_slice($items, 0, self::DISPLAY_LIMIT, true),
                'lease_until' => min($aggregate['lease_until'] ?? PHP_INT_MAX, $page['lease_until']),
                'refresh_at' => min($aggregate['refresh_at'] ?? PHP_INT_MAX, $page['refresh_at']),
                'next_cursor' => $cursor,
            ];
            if ($aggregate['lease_until'] <= time()) return ['retry_at' => time() + self::RETRY_SECONDS];
            if ($cursor === null) break;
            $visited[$cursor] = true;
        }

        return $aggregate;
    }

    /** @return array{binding: string, credential: string, option_name: string, fingerprint: string}|null */
    private function connection(): ?array
    {
        try {
            $snapshot = ($this->connectionProvider)();
        } catch (\RuntimeException $exception) {
            return null;
        }

        if ($snapshot === null || ($snapshot['connection']['status'] ?? null) !== 'active'
            || $snapshot['option_name'] === '' || !preg_match('/\A[a-f0-9]{64}\z/', $snapshot['fingerprint'])) return null;
        $payload = $snapshot['connection'];
        $credential = $payload['credential'] ?? null;
        $revision = $payload['connection_revision'] ?? '';
        $id = $payload['connection_id'] ?? 0;
        $site = self::siteKey(get_site_url());
        if (!is_string($credential) || !preg_match('/\A[!-~]{1,255}\z/', $credential)
            || !is_string($revision) || !is_numeric($id) || (int) $id < 1 || $site === null
            || !is_string($payload['site_url'] ?? null) || self::siteKey($payload['site_url']) !== $site) return null;

        return [
            'binding' => hash_hmac('sha256', serialize([$site, $this->family, (int) $id, $revision, $credential]), wp_salt('auth')),
            'credential' => $credential,
            'option_name' => $snapshot['option_name'],
            'fingerprint' => $snapshot['fingerprint'],
        ];
    }

    /**
     * @param string $url
     * @return string|null
     */
    private static function siteKey(string $url): ?string
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return null;
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (!in_array($scheme, ['https', 'http'], true)) return null;
        return $scheme . '://' . strtolower($parts['host']) . ':' . $port . rtrim($parts['path'] ?? '', '/');
    }

    /**
     * @param string $table
     * @return array{items: array<int, array<string, mixed>>, available: bool, lease_until: int, refresh_at: int}
     */
    private function currentSnapshot(string $table): array
    {
        global $wpdb;
        $connection = $this->connection();
        if ($connection === null || $table !== $wpdb->options) return $this->visible([]);
        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT feed.option_value FROM {$table} AS feed JOIN {$table} AS connect_row
                ON connect_row.option_name = %s AND SHA2(connect_row.option_value, 256) = %s
            WHERE feed.option_name = %s",
            $connection['option_name'], $connection['fingerprint'], $this->option
        ));
        return $this->visible($this->state($raw, $connection['binding']));
    }

    /**
     * @param string|null $raw
     * @param string $binding
     * @return array<string, mixed>
     */
    private function state(?string $raw, string $binding): array
    {
        $state = $raw === null ? null : json_decode($raw, true);
        return is_array($state) && ($state['binding'] ?? null) === $binding ? $state : [];
    }

    /**
     * @param array<string, mixed> $state
     * @return array{items: array<int, array<string, mixed>>, available: bool, lease_until: int, refresh_at: int}
     */
    private function visible(array $state): array
    {
        $now = time();
        $lease = (int) ($state['lease_until'] ?? 0);
        $items = [];
        if ($lease > $now) {
            foreach ($state['items'] ?? [] as $item) {
                if ($item['expires_at'] <= $now) continue;
                $item['expires_at'] = min($item['expires_at'], $lease);
                $items[] = $item;
            }
        }

        $refresh = isset($state['next_cursor']) ? $now : (int) ($state['refresh_at'] ?? 0);
        return ['items' => $items, 'available' => $lease > $now, 'lease_until' => $lease,
            'refresh_at' => max($refresh, (int) ($state['retry_at'] ?? 0))];
    }

    // SQL reads and conditional writes bypass WordPress's request-local option
    // cache, which can otherwise miss another request's invalidation.
    /**
     * Read outside the request-local option cache to observe concurrent invalidation.
     * @param string $table
     * @return string|null
     */
    private function read(string $table): ?string
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$table} WHERE option_name = %s", $this->option));
    }

    /**
     * @param string $table
     * @param string|null $expected
     * @param string $value
     * @param array{option_name: string, fingerprint: string} $connection
     * @return bool
     */
    private function replace(string $table, ?string $expected, string $value, array $connection): bool
    {
        global $wpdb;
        $sql = $expected === null ? $wpdb->prepare(
                "INSERT IGNORE INTO {$table} (option_name, option_value, autoload)
                SELECT %s, %s, 'no' FROM {$table} WHERE option_name = %s AND SHA2(option_value, 256) = %s",
                $this->option, $value, $connection['option_name'], $connection['fingerprint']
            ) : $wpdb->prepare(
                "UPDATE {$table} AS feed JOIN {$table} AS connect_row
                    ON connect_row.option_name = %s AND SHA2(connect_row.option_value, 256) = %s
                SET feed.option_value = %s WHERE feed.option_name = %s AND BINARY feed.option_value = %s",
                $connection['option_name'], $connection['fingerprint'], $value, $this->option, $expected
            );
        return $wpdb->query($sql) === 1;
    }

    /**
     * @param string $table
     * @param string|null $raw
     * @return void
     */
    private function clearIfCurrent(string $table, ?string $raw): void
    {
        if ($raw === null) return;
        $state = json_decode($raw, true);
        if (is_array($state) && isset($state['invalidated'])) return;
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s",
            $this->emptyState(), $this->option, $raw
        ));
    }

    /**
     * @return string
     */
    private function emptyState(): string
    {
        return '{"invalidated":"' . bin2hex(random_bytes(16)) . '"}';
    }
}
