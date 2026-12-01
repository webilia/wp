<?php
namespace Webilia\WP\DemoImport;

use Webilia\WP\DemoImport\Importer\WXRImporter;

/** Keep the existing WXR parsers, filters, mappings and processors across requests. */
class BatchWXRImporter extends WXRImporter
{
    /** @var boolean */
    private $processing = false;

    private const STATE = ['version', 'base_url', 'mapping', 'requires_remapping', 'exists',
        'user_slug_override', 'url_remap', 'featured_images', 'processed_terms', 'processed_posts',
        'processed_menu_items', 'menu_item_orphans', 'missing_menu_items'];

    /**
     * @param array<mixed> $state
     * @return void
     */
    public function restore(array $state): void
    {
        foreach (self::STATE as $key) if (array_key_exists($key, $state)) $this->$key = $state[$key];
    }

    /**
     * @return array<mixed>
     */
    public function checkpoint(): array
    {
        $state = [];
        foreach (self::STATE as $key) $state[$key] = $this->$key;
        return $state;
    }

    /**
     * Keep the native prefilled GUID semantics without loading the complete posts table.
     * @param array<mixed> $data
     * @return int|false
     */
    protected function post_exists($data)
    {
        $key = $data['guid'];
        if (isset($this->exists['post'][$key])) return $this->exists['post'][$key] ?: false;
        global $wpdb;
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE BINARY guid = %s ORDER BY ID DESC LIMIT 1",
            htmlentities($key)
        ));
        $this->exists['post'][$key] = $id;
        return $id ?: false;
    }

    /**
     * Validate before mutations, then stream once into seekable records. Headers are separate.
     * @param string $file
     * @param resource $stream
     * @return int|\WP_Error
     */
    public function prepare(string $file, $stream)
    {
        $validation = $this->validate_import_file($file);
        if (is_wp_error($validation)) return $validation;
        $reader = new \XMLReader();
        if (!$reader->open($file, null, LIBXML_NONET)) return new \WP_Error('wxr_open', __('Could not open WXR content.', 'wordpress-importer'));
        $total = 0;
        try
        {
            // Do not call read() after next(): next() already positions on the following sibling.
            $more = $reader->read();
            while ($more)
            {
                if ($reader->nodeType !== \XMLReader::ELEMENT || $reader->depth !== 2)
                {
                    $more = $reader->read();
                    continue;
                }

                $type = $reader->name;
                if ($type === 'wp:wxr_version') $this->version = $reader->readString();
                else if ($type === 'wp:base_site_url') $this->base_url = $reader->readString();
                else if (in_array($type, ['item', 'wp:author', 'wp:category', 'wp:tag', 'wp:term'], true))
                {
                    $node = $reader->expand();
                    if ($type === 'item') $parsed = $this->parse_post_node($node);
                    else if ($type === 'wp:author') $parsed = $this->parse_author_node($node);
                    else $parsed = $this->parse_term_node($node, substr($type, 3));
                    $record = ['type' => $type, 'parsed' => $parsed];
                    if (is_wp_error($parsed))
                        $record = ['type' => $type, 'error' => $parsed->get_error_message(), 'code' => $parsed->get_error_code()];
                    RecordFile::append($stream, $record);
                    $total++;
                }

                $more = $reader->next();
            }
        }
        finally { $reader->close(); }

        return $total;
    }

    /**
     * @param string $file
     * @return mixed
     */
    public function begin(string $file)
    {
        $this->processing();
        return $this->import_start($file);
    }

    /**
     * Register request-local import filters and core deferrals.
     * @return void
     */
    public function processing(): void
    {
        if ($this->processing) return;
        $this->processing = true;
        add_filter('wxr_importer.pre_process.user', '__return_false');
        add_filter('import_post_meta_key', [$this, 'is_valid_meta_key']);
        add_filter('http_request_timeout', [$this, 'bump_request_timeout']);
        // Removing an unregistered optional callback is a no-op in WordPress.
        remove_action('wxr_importer.pre_process.post_meta', ['Elementor\\Compatibility', 'on_wxr_importer_pre_process_post_meta']);
        wp_defer_term_counting(true);
        wp_defer_comment_counting(true);
        wp_suspend_cache_invalidation(true);
    }

    /**
     * Restore core processing between requests without firing completion hooks.
     * @return void
     */
    public function pause(): void
    {
        $this->processing = false;
        wp_suspend_cache_invalidation(false);
        wp_defer_term_counting(false);
        wp_defer_comment_counting(false);
        remove_filter('import_post_meta_key', [$this, 'is_valid_meta_key']);
        remove_filter('http_request_timeout', [$this, 'bump_request_timeout']);
        remove_filter('wxr_importer.pre_process.user', '__return_false');
    }

    /**
     * @param array<mixed> $record
     * @return mixed
     */
    public function record(array $record)
    {
        if (isset($record['error']))
        {
            if ($record['code'] === 'wxr_importer.post.cannot_import_draft') return false;
            return new \WP_Error($record['code'], $record['error']);
        }

        $p = $record['parsed'];
        if ($record['type'] === 'item') return $this->process_post($p['data'], $p['meta'], $p['comments'], $p['terms']);
        if ($record['type'] === 'wp:author') return $this->process_author($p['data'], $p['meta']);
        return $this->process_term($p['data'], $p['meta']);
    }

    /**
     * Resolve references and run the core import completion hook once.
     * @return void
     */
    public function finish(): void
    {
        $this->post_process();
        if ($this->options['aggressive_url_search']) $this->replace_attachment_urls_in_content();
        $this->remap_featured_images();
        $this->import_end();
    }
}
