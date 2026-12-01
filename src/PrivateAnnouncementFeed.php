<?php

namespace Webilia\WP;

use InvalidArgumentException;

/** Site-local, opt-in cache for private Connect announcements. */
final class PrivateAnnouncementFeed
{
    private const DISPLAY_LIMIT = 50;
    private const PAGES_PER_REFRESH = 3;
    private const RETRY_SECONDS = 60;

    private string $family;
    private string $option;
    private string $capability;
    /** @var callable(): (?array<string, mixed>) */
    private $connectionProvider;

    /** @param callable(): (?array<string, mixed>) $connectionProvider Current local Connect payload, or null. */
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

    /** @return array{items: array<int, array<string, mixed>>, available: bool, lease_until: int, refresh_at: int} */
    public function snapshot(bool $forceRefresh = false): array
    {
        if (!current_user_can($this->capability)) return $this->visible([]);
        global $wpdb;
        $table = $wpdb->options;
        $connection = $this->connection();
        $raw = $this->read($table);
        if ($connection === null) {
            $this->deleteIfCurrent($table, $raw);
            return $this->visible([]);
        }

        $state = $this->state($raw, $connection['binding']);
        $now = time();
        if (($state['busy_until'] ?? 0) > $now
            || (!$forceRefresh && (($state['retry_at'] ?? 0) > $now
                || (!isset($state['next_cursor']) && ($state['refresh_at'] ?? 0) > $now)))) {
            return $this->visible($state);
        }

        // A compare-and-swap claim fences competing refreshes and an explicit
        // invalidation. HTTP calls never run while holding a database lock.
        unset($state['request'], $state['busy_until']);
        $claim = wp_json_encode($state + ['binding' => $connection['binding'],
            'request' => bin2hex(random_bytes(16)), 'busy_until' => $now + 30,
        ]);
        if (!is_string($claim) || !$this->replace($table, $raw, $claim)) {
            return $this->currentSnapshot($table);
        }

        $replacement = $this->refresh($connection['credential'], $state);
        $current = $this->connection();
        if ($current === null || $table !== $wpdb->options || !hash_equals($connection['binding'], $current['binding'])) {
            $this->deleteIfCurrent($table, $claim);
            return $this->visible([]);
        }

        $encoded = wp_json_encode($replacement + ['binding' => $current['binding']]);
        if (!is_string($encoded) || !$this->replace($table, $claim, $encoded)) {
            $this->deleteIfCurrent($table, $claim);
            return $this->visible([]);
        }
        return $this->currentSnapshot($table);
    }

    /** Clear this family's site-local cache on disconnect, account change or a local preference change. */
    public function invalidate(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", $this->option));
    }

    /** @param array<string, mixed> $state @return array<string, mixed> */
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
            if ($page['status'] !== 'success' || ($page['lease_until'] ?? 0) <= time()) {
                return ['retry_at' => time() + self::RETRY_SECONDS];
            }

            $items = array_filter(($aggregate['items'] ?? []) + ($page['items'] ?? []), static function (array $item): bool {
                return $item['expires_at'] > time();
            });
            $cursor = count($items) >= self::DISPLAY_LIMIT ? null : ($page['next_cursor'] ?? null);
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

    /** @return array{binding: string, credential: string}|null */
    private function connection(): ?array
    {
        try {
            $payload = ($this->connectionProvider)();
        } catch (\RuntimeException $exception) {
            return null;
        }
        if (!is_array($payload) || ($payload['status'] ?? null) !== 'active') return null;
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
        ];
    }

    private static function siteKey(string $url): ?string
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return null;
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        return in_array($scheme, ['https', 'http'], true)
            ? $scheme . '://' . strtolower($parts['host']) . ':' . $port . rtrim($parts['path'] ?? '', '/') : null;
    }

    /** @return array{items: array<int, array<string, mixed>>, available: bool, lease_until: int, refresh_at: int} */
    private function currentSnapshot(string $table): array
    {
        global $wpdb;
        $raw = $this->read($table);
        $connection = $this->connection();
        return $this->visible($connection !== null && $table === $wpdb->options ? $this->state($raw, $connection['binding']) : []);
    }

    /** @return array<string, mixed> */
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
    private function read(string $table): ?string
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$table} WHERE option_name = %s", $this->option));
    }

    private function replace(string $table, ?string $expected, string $value): bool
    {
        global $wpdb;
        $sql = $expected === null
            ? $wpdb->prepare("INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $this->option, $value)
            : $wpdb->prepare("UPDATE {$table} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s", $value, $this->option, $expected);
        return $wpdb->query($sql) === 1;
    }

    private function deleteIfCurrent(string $table, ?string $raw): void
    {
        if ($raw === null) return;
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE option_name = %s AND BINARY option_value = %s", $this->option, $raw));
    }
}
