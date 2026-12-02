<?php

namespace Webilia\WP;

/** @internal Reads one page of the Connect-authenticated announcement feed. */
final class PrivateAnnouncementClient
{
    private const ENDPOINT = 'https://api.webilia.com/v1/connect/communications/announcements';

    /**
     * @param string $family
     * @param string $credential
     * @param string|null $cursor
     * @return array{status: 'transient'|'denied'}|array{status: 'success', items: array<string, array<string, mixed>>,
     *     lease_until: int, refresh_at: int, next_cursor: ?string}
     */
    public function fetch(string $family, string $credential, ?string $cursor): array
    {
        $query = ['family' => $family];
        if ($cursor !== null) $query['cursor'] = $cursor;

        $started = time();
        $url = self::ENDPOINT . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $response = wp_safe_remote_get($url, [
            'timeout' => 5,
            'redirection' => 0,
            'limit_response_size' => 6500000,
            'headers' => ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $credential],
        ]);
        if (is_wp_error($response)) return ['status' => 'transient'];
        $status = (int) wp_remote_retrieve_response_code($response);
        if (in_array($status, [408, 425, 429], true) || $status >= 500) return ['status' => 'transient'];
        if ($status !== 200) return ['status' => 'denied'];

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $data = is_array($body) ? ($body['data'] ?? null) : null;
        if (!is_array($data) || ($data['family'] ?? null) !== $family
            || !is_int($data['lease_seconds'] ?? null) || $data['lease_seconds'] < 0
            || !is_int($data['refresh_after_seconds'] ?? null) || $data['refresh_after_seconds'] < 0
            || !is_array($data['notices'] ?? null) || count($data['notices']) > 50
            || array_values($data['notices']) !== $data['notices'] || !array_key_exists('next_cursor', $data)) {
            return ['status' => 'denied'];
        }

        $serverTime = self::timestamp($data['server_time'] ?? null);
        $next = $data['next_cursor'];
        if ($serverTime === null || ($next !== null && (!is_string($next) || $next === '' || strlen($next) > 1024))) {
            return ['status' => 'denied'];
        }

        // Count network time against the lease without assuming the site and
        // API clocks agree. Keep the client's maximum even if the server drifts.
        $lease = min(1800, $data['lease_seconds']);
        $items = [];
        foreach ($data['notices'] as $notice) {
            if (!is_array($notice)) return ['status' => 'denied'];
            $item = self::notice($notice, $started, $serverTime);
            if ($item === null) return ['status' => 'denied'];
            if ($item['expires_at'] > time()) $items[$item['id']] = $item;
        }

        return [
            'status' => 'success',
            'items' => $items,
            'lease_until' => $started + $lease,
            'refresh_at' => $started + min(900, $lease, $data['refresh_after_seconds']),
            'next_cursor' => $next,
        ];
    }

    /**
     * @param array<string, mixed> $notice
     * @param int $started
     * @param int $serverTime
     * @return array<string, mixed>|null
     */
    private static function notice(array $notice, int $started, int $serverTime): ?array
    {
        $id = $notice['id'] ?? null;
        $expires = self::timestamp($notice['expires_at'] ?? null);
        $published = self::timestamp($notice['published_at'] ?? null);
        if (!is_string($id) || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $id)
            || $expires === null || $published === null || $published >= $expires
            || !is_string($notice['title'] ?? null) || !is_string($notice['html'] ?? null)
            || !is_string($notice['category'] ?? null)) return null;

        return [
            'id' => $id, 'category' => sanitize_key($notice['category']),
            'title' => sanitize_text_field($notice['title']), 'html' => wp_kses_post($notice['html']),
            'cta_url' => isset($notice['cta_url']) && is_string($notice['cta_url']) ? esc_url_raw($notice['cta_url'], ['https']) : '',
            'cta_label' => isset($notice['cta_label']) && is_string($notice['cta_label']) ? sanitize_text_field($notice['cta_label']) : '',
            'published_at' => gmdate('c', $published),
            'expires_at' => $started + max(0, $expires - $serverTime),
        ];
    }

    /**
     * @param mixed $value
     * @return int|null
     */
    private static function timestamp($value): ?int
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|\+00:00)\z/', $value)) return null;
        $parts = substr($value, 0, 19);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $parts, new \DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d\TH:i:s') === $parts ? $date->getTimestamp() : null;
    }
}
