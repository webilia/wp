<?php

namespace Webilia\WP;

use InvalidArgumentException;
use Webilia\UI\AnnouncementCenter;
use Webilia\UI\Html;
use Webilia\UI\WordPress\Assets;

/** Opt-in per-site announcement service. UI is required only when rendering/enqueuing. */
final class AnnouncementManager
{
    public const CRON_HOOK = 'webilia_announcements_refresh';
    private const REGISTRY = 'webilia_announcements_consumers_v1';
    private const DISMISSALS = 'webilia_announcements_dismissed_v1';
    /** @var array<string, array<string, mixed>> */
    private static $consumers = [];
    /** @var boolean */
    private static $initialized = false;
    /** @var array<string, bool> */
    private static $rendered = [];

    /**
     * @param string $consumer
     * @param array<string, mixed> $config
     * @return void
     */
    public static function register(string $consumer, array $config): void
    {
        if (!preg_match('/^[a-z][a-z0-9_-]*$/', $consumer) || empty($config['basenames'])) {
            throw new InvalidArgumentException('A consumer ID and actual product basenames are required.');
        }

        $basenames = array_values(array_unique(array_filter(array_map('sanitize_text_field', (array) $config['basenames']))));
        if (!$basenames) throw new InvalidArgumentException('Actual product basenames are required.');
        sort($basenames);
        self::$consumers[$consumer] = array_merge([
            'capability' => 'manage_options', 'screens' => [], 'local_items' => [], 'labels' => [],
            'server' => 'https://api.webilia.com/announcements', 'ui_url' => '', 'package_url' => '',
            'title' => 'Announcements',
        ], $config, ['basenames' => $basenames]);
        if (self::$initialized) return;
        self::$initialized = true;
        add_action('init', [self::class, 'schedule']);
        add_action(self::CRON_HOOK, [self::class, 'refreshAll']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_footer', [self::class, 'footer']);
        add_action('wp_ajax_webilia_announcements_read', [self::class, 'ajaxRead']);
        add_action('wp_ajax_webilia_announcements_dismiss', [self::class, 'ajaxDismiss']);
        add_action('added_option', [self::class, 'connectionChanged'], 10, 1);
        add_action('updated_option', [self::class, 'connectionChanged'], 10, 1);
        add_action('deleted_option', [self::class, 'connectionChanged'], 10, 1);
    }

    /**
     * Stop scheduled work when the final registered consumer is deactivated.
     *
     * @param string $consumer
     * @param bool $networkWide
     * @return void
     */
    public static function unregister(string $consumer, bool $networkWide = false): void
    {
        unset(self::$consumers[$consumer]);
        if (!$networkWide || !is_multisite()) {
            self::storeRegistry();
            if (!self::$consumers) wp_clear_scheduled_hook(self::CRON_HOOK);
            return;
        }

        $offset = 0;
        do {
            $sites = get_sites(['network_id' => get_current_network_id(), 'fields' => 'ids', 'number' => 100, 'offset' => $offset]);
            foreach ($sites as $site) {
                switch_to_blog((int) $site);
                try {
                    $registry = array_merge((array) get_option(self::REGISTRY, []), self::registry());
                    unset($registry[$consumer]);
                    $active = array_merge((array) get_option('active_plugins', []),
                        array_keys((array) get_site_option('active_sitewide_plugins', [])));
                    $remaining = [];
                    foreach ($registry as $id => $basenames) {
                        if (is_array($basenames) && array_intersect($basenames, $active)) $remaining[$id] = $basenames;
                    }

                    update_option(self::REGISTRY, $remaining, false);
                    if (!$remaining) wp_clear_scheduled_hook(self::CRON_HOOK);
                } finally {
                    restore_current_blog();
                }
            }

            $offset += count($sites);
        } while (count($sites) === 100);
    }

    /**
     * @return void
     */
    public static function schedule(): void
    {
        if (!self::$consumers) return;
        self::storeRegistry();
        if (!wp_next_scheduled(self::CRON_HOOK)) wp_schedule_event(time() + 86400, 'daily', self::CRON_HOOK);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private static function registry(): array
    {
        $registry = [];
        foreach (self::$consumers as $consumer => $config) $registry[$consumer] = $config['basenames'];
        return $registry;
    }

    /**
     * @return void
     */
    private static function storeRegistry(): void
    {
        update_option(self::REGISTRY, self::registry(), false);
    }

    /**
     * @return void
     */
    public static function refreshAll(): void
    {
        foreach (array_keys(self::$consumers) as $consumer) self::refresh($consumer);
    }

    /**
     * @param string $consumer
     * @return array<string, mixed>
     */
    private static function config(string $consumer): array
    {
        if (!isset(self::$consumers[$consumer])) throw new InvalidArgumentException('Unknown announcement consumer.');
        return self::$consumers[$consumer];
    }

    /**
     * @param string $consumer
     * @param array<string, mixed> $config
     * @param array<string, mixed> $params
     * @return string
     */
    private static function cacheKey(string $consumer, array $config, array $params): string
    {
        $identity = [get_site_url(), $config['server'], $config['basenames']];
        if ($params) $identity[] = $params;
        // These options change the normalized items stored in the public cache.
        $customItems = is_callable($config['remote_id'] ?? null) || is_callable($config['public_item'] ?? null)
            || !empty($config['preserve_description_newlines']);
        $scope = !empty($config['isolated_storage']) || $customItems ? $consumer . ':' : '';
        return 'webilia_announcements_v1_' . $scope . md5(wp_json_encode($identity));
    }

    /**
     * @param string $consumer
     * @return void
     */
    public static function refresh(string $consumer): void
    {
        $config = self::config($consumer);
        $params = self::params($config);
        self::refreshCache($config, $params, self::cacheKey($consumer, $config, $params));
    }

    private static function params(array $config): array
    {
        $params = $config['remote_params'] ?? [];
        return (array) (is_callable($params) ? call_user_func($params) : $params);
    }

    private static function refreshCache(array $config, array $params, string $key): void
    {
        $cache = (array) get_option($key, []);
        $now = time();
        $attempt = (int) ($cache['attempt'] ?? 0);
        $success = (int) ($cache['success'] ?? 0);
        $interval = $config['refresh_interval'] ?? 86400;
        if (is_callable($interval)) $interval = call_user_func($interval);
        $interval = max(60, (int) $interval);
        if ($attempt && $attempt + ($attempt > $success ? min(3600, $interval) : $interval) > $now) return;
        $cache['attempt'] = $now;
        update_option($key, $cache, false);
        $result = (new AnnouncementClient($config['basenames'], null, $config['server']))->fetch($params);
        if (!$result['success']) return;
        $items = [];
        foreach ($result['items'] as $raw) {
            $id = (string) $raw['id'];
            if (is_callable($config['remote_id'] ?? null)) $id = call_user_func($config['remote_id'], $id);
            if ($id === '') continue;
            $item = self::normalizePublic($config, $raw, 'remote:' . $id);
            if ($item) $items[$item['id']] = $item;
        }

        update_option($key, ['attempt' => $now, 'success' => $now, 'items' => array_values($items)], false);
    }

    /**
     * @param string $consumer
     * @param bool $includePrivate
     * @return array<string, mixed>
     */
    public static function snapshot(string $consumer, bool $includePrivate = true): array
    {
        $config = self::config($consumer);
        $params = self::params($config);
        $key = self::cacheKey($consumer, $config, $params);
        self::refreshCache($config, $params, $key);
        $cache = (array) get_option($key, []);
        $maxAge = (int) ($config['cache_max_age'] ?? 604800);
        $usable = !empty($cache['success']) && ($maxAge === 0 || (int) $cache['success'] + $maxAge > time());
        $items = $usable ? (array) ($cache['items'] ?? []) : [];
        if (empty($cache['success']) && is_callable($config['legacy_remote_items'] ?? null)) {
            foreach (call_user_func($config['legacy_remote_items']) as $raw) {
                $item = self::normalizePublic($config, $raw, 'remote:' . $raw['id']);
                if ($item) $items[] = $item;
            }
        }

        $items = array_column($items, null, 'id');
        $locals = is_callable($config['local_items']) ? call_user_func($config['local_items']) : $config['local_items'];
        foreach ((array) $locals as $raw) {
            if (!is_array($raw) || !isset($raw['id'])) continue;
            $prefix = !empty($raw['shared']) ? 'local:shared:' : 'local:consumer:' . $consumer . ':';
            // Keep the ID stable when an override outlives its corresponding remote item.
            if (!empty($config['local_overrides_remote'])) $prefix = 'remote:';
            $item = self::normalizePublic($config, $raw, $prefix . (string) $raw['id']);
            if ($item) {
                $item['state'] = $raw['state'] ?? 'active';
                $items[$item['id']] = $item;
            }
        }

        $private = $includePrivate ? self::privateFeed($consumer) : null;
        if ($private) {
            foreach ($private->snapshot()['items'] as $notice) {
                $item = self::normalize([
                    'title' => $notice['title'], 'description' => $notice['html'], 'url' => $notice['cta_url'],
                    'cta_label' => $notice['cta_label'], 'created_at' => $notice['published_at'], 'expires_at' => $notice['expires_at'],
                ], 'private:' . $consumer . ':' . $notice['id'], empty($config['preserve_description_newlines']));
                if ($item) $items[] = $item;
            }
        }

        $dismissals = (array) get_option(self::DISMISSALS, []);
        $visible = [];
        $now = time();
        $scope = !empty($config['isolated_storage']) ? $consumer : '';
        foreach ($items as $item) {
            // Keep the published service's existing IDs; custom servers have independent identities.
            if (strpos($item['id'], 'remote:') === 0 && $config['server'] !== 'https://api.webilia.com/announcements') {
                $item['id'] = 'remote:' . hash('sha256', $config['server']) . ':' . substr($item['id'], 7);
            }

            // The private API has already authorized publication. Keep its
            // timestamp for display and ordering, even if the site clock lags.
            $privateItem = strpos($item['id'], 'private:') === 0;
            $id = $item['id'];
            $dismissed = (!$scope && isset($dismissals[$id]))
                || get_option(self::dismissalKey($id, $scope), false) !== false
                || ($item['state'] ?? '') === 'dismissed'
                || (is_callable($config['legacy_dismissed'] ?? null) && call_user_func($config['legacy_dismissed'], $id));
            $expired = $item['ends'] > 0 && $item['ends'] <= $now;
            if (($expired || (!$privateItem && $item['starts'] > $now))
                && ($privateItem || !$dismissed || empty($config['keep_dismissed_history']))) continue;

            $item['state'] = $dismissed ? 'dismissed' : 'active';
            if (!empty($config['resolve_cta'])) {
                $relative = preg_match('~^/(?!/)[^\s\\\\]*$~', $item['url']) === 1;
                if ($relative) $item['url'] = home_url($item['url']);
                $item['new_tab'] = !$relative;
                if ($item['url'] && !$item['cta_label']) $item['cta_label'] = $config['labels']['learn_more'] ?? 'Learn More';
            }
            $item['date_label'] = $item['starts'] ? self::dateLabel($config, $item['starts']) : '';
            $visible[$item['id']] = $item;
        }

        $visible = array_values($visible);
        usort($visible, static function ($a, $b): int {
            return ($b['priority'] <=> $a['priority']) ?: (($b['starts'] <=> $a['starts']) ?: strcmp($a['id'], $b['id']));
        });
        return ['items' => $visible, 'unavailable' => !$usable,
            'active_count' => count(array_filter($visible, static function ($item): bool { return $item['state'] === 'active';
}))];
    }

    /**
     * @param string $consumer
     * @return PrivateAnnouncementFeed|null
     */
    private static function privateFeed(string $consumer): ?PrivateAnnouncementFeed
    {
        $config = self::config($consumer);
        if (!is_callable($config['private_connection'] ?? null)) return null;
        return new PrivateAnnouncementFeed($consumer, $config['private_connection'], $config['private_capability'] ?? 'manage_options');
    }

    /**
     * @param string $option
     * @return void
     */
    public static function connectionChanged(string $option): void
    {
        if ($option !== 'webilia_connect_connection') return;
        foreach (array_keys(self::$consumers) as $consumer) {
            $feed = self::privateFeed($consumer);
            if ($feed) $feed->invalidate();
        }
    }

    /**
     * @param mixed $value
     * @return int
     */
    private static function timestamp($value): int
    {
        if (is_numeric($value)) return max(0, (int) $value);
        return is_string($value) && $value !== '' ? max(0, (int) strtotime($value)) : 0;
    }

    private static function dateLabel(array $config, int $timestamp): string
    {
        if (is_callable($config['date_label'] ?? null)) return call_user_func($config['date_label'], $timestamp);

        $format = get_option('date_format');
        if (function_exists('wp_date')) return wp_date($format, $timestamp);

        $localDate = get_date_from_gmt(gmdate('Y-m-d H:i:s', $timestamp));
        return date_i18n($format, strtotime($localDate . ' UTC'));
    }

    private static function normalizePublic(array $config, array $raw, string $id): array
    {
        if (is_callable($config['public_item'] ?? null)) $raw = call_user_func($config['public_item'], $raw);
        return self::normalize($raw, $id, empty($config['preserve_description_newlines']));
    }

    /**
     * @param array<string, mixed> $raw
     * @param string $id
     * @param bool $lineBreaks
     * @return array<string, mixed>
     */
    private static function normalize(array $raw, string $id, bool $lineBreaks): array
    {
        if (!preg_match('/^[a-zA-Z0-9_:.-]{1,200}$/', $id) || empty($raw['title']) || !is_scalar($raw['title'])) return [];
        $start = self::timestamp($raw['start_at'] ?? ($raw['created_at'] ?? 0));
        $end = self::timestamp($raw['end_at'] ?? ($raw['expires_at'] ?? 0));
        $severity = $raw['severity'] ?? 'info';
        if (!in_array($severity, ['info', 'success', 'warning', 'danger', 'error'], true)) $severity = 'info';
        $cta = isset($raw['cta']) && is_array($raw['cta']) ? $raw['cta'] : [];
        $description = $raw['description'] ?? ($raw['body'] ?? '');
        $description = wp_kses_post(is_scalar($description) ? (string) $description : '');
        $url = $raw['url'] ?? ($cta['url'] ?? '');
        $label = $raw['cta_label'] ?? ($cta['label'] ?? '');
        return ['id' => $id, 'title' => sanitize_text_field((string) $raw['title']),
            'description_html' => $lineBreaks ? nl2br($description, false) : $description,
            'url' => esc_url_raw(is_scalar($url) ? (string) $url : '', ['http', 'https']),
            'cta_label' => sanitize_text_field(is_scalar($label) ? (string) $label : ''),
            'severity' => $severity, 'priority' => is_numeric($raw['priority'] ?? null) ? (int) $raw['priority'] : 0,
            'starts' => $start, 'ends' => $end, 'date' => $start ? gmdate('c', $start) : ''];
    }

    /**
     * @param string $consumer
     * @param string $id
     * @return bool
     */
    public static function dismiss(string $consumer, string $id): bool
    {
        $config = self::config($consumer);
        $scope = !empty($config['isolated_storage']) ? $consumer : '';
        $snapshot = self::snapshot($consumer);
        foreach ($snapshot['items'] as $item) {
            if ($item['id'] !== $id) continue;
            // One option per stable ID avoids read-modify-write losses between different dismissals.
            $key = self::dismissalKey($id, $scope);
            return add_option($key, time(), '', false) || $item['state'] === 'dismissed'
                || get_option($key, false) !== false;
        }

        return false;
    }

    /**
     * @param string $id
     * @param string $scope
     * @return string
     */
    private static function dismissalKey(string $id, string $scope = ''): string
    {
        return self::DISMISSALS . '_' . ($scope === '' ? '' : $scope . ':') . hash('sha256', $id);
    }

    /** Delete consumer-owned data on uninstall. Shared caches and dismissals are retained. */
    public static function purge(string $consumer): void
    {
        global $wpdb;
        foreach (['webilia_announcements_v1_', self::DISMISSALS . '_'] as $prefix) {
            $keys = $wpdb->get_col($wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix . $consumer . ':') . '%'
            ));
            foreach ($keys as $key) delete_option($key);
        }
        delete_option('webilia_private_announcements_v1_' . $consumer);
    }

    /**
     * @return string
     */
    private static function authorizedConsumer(): string
    {
        $consumer = isset($_POST['consumer']) && is_string($_POST['consumer']) ? sanitize_key(wp_unslash($_POST['consumer'])) : '';
        if (!isset(self::$consumers[$consumer]) || !current_user_can(self::$consumers[$consumer]['capability'])) {
            wp_send_json_error(['message' => 'Forbidden'], 403);
        }

        check_ajax_referer('webilia_announcements_' . $consumer, 'nonce');
        return $consumer;
    }

    /**
     * @return void
     */
    public static function ajaxRead(): void
    {
        wp_send_json_success(self::browserSnapshot(self::authorizedConsumer(), ($_POST['private_count_only'] ?? '') === '1'));
    }

    /**
     * @return void
     */
    public static function ajaxDismiss(): void
    {
        $consumer = self::authorizedConsumer();
        $id = isset($_POST['id']) && is_string($_POST['id']) ? wp_unslash($_POST['id']) : '';
        $dismissed = self::dismiss($consumer, $id);
        $snapshot = self::browserSnapshot($consumer);
        if (!$dismissed) wp_send_json_error(['message' => 'Unknown announcement'] + $snapshot, 400);
        wp_send_json_success($snapshot);
    }

    /**
     * @param string $consumer
     * @param bool $countOnly
     * @return array<string, mixed>
     */
    private static function browserSnapshot(string $consumer, bool $countOnly = false): array
    {
        $snapshot = self::snapshot($consumer);
        $now = microtime(true);
        $items = [];
        $privateDeadlines = [];
        foreach ($snapshot['items'] as $item) {
            if (strpos($item['id'], 'private:') === 0) {
                $remaining = (int) floor(($item['ends'] - $now) * 1000);
                if ($remaining <= 0) continue;
                if ($countOnly) {
                    if ($item['state'] === 'active') $privateDeadlines[] = $remaining;
                    continue;
                }

                $item['remaining_ms'] = $remaining;
            }

            $items[] = $item;
        }

        $snapshot['items'] = $items;
        if ($countOnly) $snapshot['private_active_remaining_ms'] = $privateDeadlines;
        return $snapshot;
    }

    /**
     * @param array<string, mixed> $config
     * @return bool
     */
    private static function onScreen(array $config): bool
    {
        $screen = get_current_screen();
        if (!$screen || !current_user_can($config['capability'])) return false;
        return is_callable($config['screens']) ? (bool) call_user_func($config['screens'], $screen)
            : in_array($screen->id, $config['screens'], true);
    }

    /**
     * @return void
     */
    public static function enqueue(): void
    {
        foreach (self::$consumers as $consumer => $config) {
            if (!self::onScreen($config)) continue;
            Assets::enqueue(['announcements'], $config['ui_url']);
            $handle = self::privateFeed($consumer) ? 'webilia-wp-v1-private-inbox' : 'webilia-wp-v1-announcements';
            wp_enqueue_script($handle, rtrim($config['package_url'], '/') . '/assets/js/announcements.js',
                ['webilia-ui-v1-announcements'], Version::VALUE, true);
        }
    }

    /**
     * @param string $consumer
     * @return array<string, mixed>
     */
    public static function action(string $consumer): array
    {
        $config = self::config($consumer);
        if (!current_user_can($config['capability'])) return [];
        $snapshot = self::snapshot($consumer);
        return ['type' => 'button', 'icon' => 'bell', 'label' => $config['button_label'] ?? $config['title'],
            'count_label' => $config['labels']['count']
                ?? null, 'target' => 'webilia-announcements-'
                . $consumer, 'count' => $snapshot['active_count']];
    }

    /**
     * @param string $consumer
     * @return string
     */
    public static function render(string $consumer): string
    {
        $config = self::config($consumer);
        if (!current_user_can($config['capability']) || isset(self::$rendered[$consumer])) return '';
        self::$rendered[$consumer] = true;
        $private = self::privateFeed($consumer) !== null;
        $snapshot = $private ? self::browserSnapshot($consumer, true) : self::snapshot($consumer, false);
        $props = ['id' => 'webilia-announcements-' . $consumer, 'title' => $config['title'],
            'labels' => $config['labels'], 'class' => $config['class'] ?? ''];
        if (!empty($config['group_heading'])) $props['group_heading'] = true;
        if (!empty($config['show_panel_count'])) $props['active_count'] = $snapshot['active_count'];
        if (!empty($config['close_icon_url'])) $props['close_icon_url'] = $config['close_icon_url'];
        foreach (['active', 'dismissed'] as $state) {
            $props[$state] = array_values(array_filter($snapshot['items'], static function ($item) use ($state): bool {
                return $item['state'] === $state;
            }));
        }

        $data = array_merge($snapshot, ['consumer' => $consumer, 'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('webilia_announcements_' . $consumer), 'labels' => $config['labels'],
            'scope' => 'site-' . get_current_blog_id(), 'serverDates' => is_callable($config['date_label'] ?? null)]);
        if (!empty($config['dismiss_duration'])) $data['dismissDuration'] = (int) $config['dismiss_duration'];
        if ($private && is_callable($config['connection_changed'] ?? null)) {
            $data['connectionChanged'] = (bool) call_user_func($config['connection_changed']);
        }
        $attribute = $private ? 'data-webilia-private-announcements' : 'data-webilia-announcements';
        return '<div ' . $attribute . '="' . Html::escape(wp_json_encode($data)) . '">' . AnnouncementCenter::render($props) . '</div>';
    }

    /**
     * @return void
     */
    public static function footer(): void
    {
        foreach (self::$consumers as $consumer => $config) {
            if (self::onScreen($config)) echo self::render($consumer);
        }
    }
}
