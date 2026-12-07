<?php
require_once __DIR__ . '/theme-tools-bootstrap.php';

class DemoImportDatabase extends ThemeToolsLockDatabase {
    public $posts = 'wp_posts';
    public function get_var($query) {
        [$sql, $args] = json_decode($query, true);
        if (strpos($sql, 'SELECT ID FROM ' . $this->posts . ' WHERE BINARY guid = %s') === 0) {
            $GLOBALS['guid_lookups'][] = $args[0];
            foreach (array_reverse($GLOBALS['imported_posts'] ?? [], true) as $id => $post)
                if ($post['guid'] === $args[0]) return (string) $id;
            return null;
        }
        return parent::get_var($query);
    }
}
$GLOBALS['wpdb'] = new DemoImportDatabase();

// Core API doubles used by the real WXR parser and processor in batch regressions.
function remove_filter($hook, $callback, $priority = 10) {
    foreach ($GLOBALS['hooks'][$hook] ?? [] as $key => $entry)
        if ($entry[0] === $callback) unset($GLOBALS['hooks'][$hook][$key]);
}
function remove_action($hook, $callback, $priority = 10) { remove_filter($hook, $callback, $priority); }
function wp_defer_term_counting($defer) { $GLOBALS['defer_terms'] = $defer; }
function wp_defer_comment_counting($defer) { $GLOBALS['defer_comments'] = $defer; }
function wp_suspend_cache_invalidation($suspend) { $GLOBALS['suspend_cache'] = $suspend; }
function wp_cache_flush() {}
function get_taxonomies() { return []; }
function flush_rewrite_rules() { $GLOBALS['rewrite_flushes'] = ($GLOBALS['rewrite_flushes'] ?? 0) + 1; }
function sanitize_user($user, $strict = false) { return $user; }
function wp_slash($value) { return $value; }
function post_exists($title, $content = '', $date = '') {
    foreach ($GLOBALS['imported_posts'] ?? [] as $id => $post) if ($post['post_title'] === $title) return $id;
    return 0;
}
function get_post_type_object($type) {
    $types = array_merge(['post', 'attachment'], $GLOBALS['demo_post_types'] ?? []);
    return in_array($type, $types, true) ? (object) ['labels' => (object) ['singular_name' => $type]] : null;
}
function wp_insert_post($post, $error = false) {
    $GLOBALS['insert_attempts'][] = $post['import_id'];
    if (($GLOBALS['fail_post'] ?? null) === (int) $post['import_id']) return new WP_Error('insert_failed', 'Fixture insertion failed.');
    $id = 1000 + (int) $post['import_id'];
    $post['guid'] = htmlentities($post['guid']);
    $GLOBALS['imported_posts'][$id] = $post;
    return $id;
}
function maybe_unserialize($value) { return $value; }
function add_post_meta($id, $key, $value) { $GLOBALS['post_meta'][$id][$key] = $value; }
function update_post_meta($id, $key, $value) { $GLOBALS['post_meta'][$id][$key] = $value; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_check_filetype($filename) { return ['ext' => pathinfo($filename, PATHINFO_EXTENSION) === 'jpg' ? 'jpg' : false]; }
function wp_upload_bits($name, $deprecated, $bits, $time) {
    $GLOBALS['upload_attempts'][] = $name;
    return ['error' => 'Fixture uploads directory is not writable.'];
}
