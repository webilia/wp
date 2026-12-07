<?php
require __DIR__ . '/demo-import-bootstrap.php';

class BatchProbe extends \Webilia\WP\DemoImport\Boot {
    public function state() { return $this->get_import_data(); }
    public function save($data) { $this->set_import_data($data); }
}
function batchFile($contents) {
    $path = tempnam(sys_get_temp_dir(), 'batch-test-');
    file_put_contents($path, $contents);
    $GLOBALS['batch_fixtures'][] = $path;
    return $path;
}
register_shutdown_function(static function () {
    foreach ($GLOBALS['batch_fixtures'] ?? [] as $path) if (is_file($path)) unlink($path);
});
function batchXML($count, $compact = false, $featured = false) {
    $xml = '<rss xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel>';
    $xml .= '<title>Header</title><wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>https://old.test</wp:base_site_url>';
    for ($i = 1; $i <= $count; $i++) {
        $xml .= '<item><title>Record ' . $i . '</title><guid>https://old.test/' . $i . '</guid><content:encoded>Content</content:encoded><dc:creator></dc:creator><wp:post_id>' . $i . '</wp:post_id><wp:post_type>post</wp:post_type><wp:post_date>2020-01-01 00:00:00</wp:post_date><wp:is_sticky>0</wp:is_sticky>';
        if ($featured && $i === 1) $xml .= '<wp:postmeta><wp:meta_key>_thumbnail_id</wp:meta_key><wp:meta_value>41</wp:meta_value></wp:postmeta>';
        $xml .= '</item>' . ($compact ? '' : "\n");
    }
    return $xml . '</channel></rss>';
}
function batchConfig($demo, &$events) {
    return ['base_url' => 'https://site.test/wp/', 'ui_url' => 'https://site.test/ui/', 'callbacks' => [
        'demos' => static function () use ($demo) { return [$demo]; },
        'before_content_import' => static function () use (&$events) { $events[] = 'content'; },
        'before_widgets_import' => static function () use (&$events) { $events[] = 'widgets'; },
        'after_import' => static function () use (&$events) { $events[] = 'after'; },
    ]];
}
function batchRequest($probe, $payload = []) {
    $_POST = $payload + ['security' => 'webilia-wp-demo-ajax-verification', 'selected' => 0];
    return response([$probe, 'ajax_import_demo_data']);
}
function batchFinish($probe, $last = null) {
    for ($i = 0; $i < 100; $i++) {
        $last = batchRequest($probe, $last && !empty($last->data['session']) ? ['session' => $last->data['session']] : []);
        check($last->status === 200, 'Batch succeeds: ' . json_encode($last->data));
        if ($last->data['status'] === 'completed') return $last;
    }
    throw new RuntimeException('Import did not complete.');
}
$start = $end = 0;
add_action('import_start', static function () use (&$start) { $start++; });
add_action('import_end', static function () use (&$end) { $end++; });
foreach ([false, true] as $compact) foreach ([0, 1, 19, 20, 21, 40, 41] as $count) {
    $GLOBALS['imported_posts'] = $GLOBALS['insert_attempts'] = [];
    $events = [];
    $path = batchFile(batchXML($count, $compact, true));
    $config = batchConfig(['key' => 'boundary', 'local_import_file' => $path], $events);
    $probe = new BatchProbe($config);
    $first = batchRequest($probe);
    check($first->status === 200, 'First batch succeeds: ' . json_encode($first->data));
    check($first->data['processed'] === min(20, $count), 'Headers do not count as data records.');
    check($first->data['offset'] === ($count > 20 ? 20 : 0), 'Offset resets only after the stage completes.');
    check($first->data['stage'] === ($count > 20 ? 'content' : 'widgets'), 'A stage finishes before advancing.');
    $spools = $probe->state()['files']['temporary'];
    // Drop the transient and reconstruct the controller, as on a new PHP request or page reload.
    $GLOBALS['transients'] = [];
    $probe = new BatchProbe($config);
    $last = batchFinish($probe, $first);
    check(count($GLOBALS['imported_posts']) === $count && count($GLOBALS['insert_attempts']) === $count, 'Each valid record is inserted exactly once.');
    check($last->data['processed'] === $count && $last->data['total'] === $count, 'Final totals equal the data record count.');
    check($last->data['counts'] === ['successful' => $count, 'skipped' => 0, 'failed' => 0], 'Successful/skipped/failed counts remain accurate.');
    check($events === ['content', 'widgets', 'after'] && $probe->state() === [], 'Lifecycle hooks run once and the session is removed.');
    foreach ($spools as $spool) check(!is_file($spool), 'Completion removes generated files.');
    check(is_file($path), 'Configured local files survive completion.');
    check(batchRequest($probe, ['session' => $last->data['session']])->data === $last->data, 'A lost completion response does not rerun hooks.');
    if ($count === 41) check($GLOBALS['post_meta'][1001]['_thumbnail_id'] === 1041, 'Cross-batch featured image mappings survive requests.');
    check(!$GLOBALS['suspend_cache'] && !$GLOBALS['defer_terms'] && !$GLOBALS['defer_comments'], 'Core deferrals are restored between requests.');
}
check($start === 14 && $end === 14, 'Core import hooks run once per import.');

// Channel-level authors/terms are data, while version/base-URL headers remain separate.
$GLOBALS['imported_posts'] = $GLOBALS['insert_attempts'] = [];
$events = [];
$author = '<wp:author><wp:author_id>1</wp:author_id><wp:author_login>writer</wp:author_login></wp:author>';
$term = '<wp:term><wp:term_id>8</wp:term_id><wp:term_taxonomy>category</wp:term_taxonomy><wp:term_slug>category</wp:term_slug><wp:term_name>Category</wp:term_name></wp:term>';
$xml = batchXML(41, true);
$xml = str_replace('<item><title>Record 20</title>', $author . $term . '<item><title>Record 20</title>', $xml);
add_filter('wxr_importer.pre_process.term', '__return_false');
$config = batchConfig(['key' => 'headers', 'local_import_file' => batchFile($xml)], $events);
$probe = new BatchProbe($config);
$first = batchRequest($probe);
check($first->data['offset'] === 20 && $first->data['counts']['skipped'] === 1, 'An author at the batch boundary counts once as a skipped record.');
check($probe->state()['wxr']['version'] === '1.2' && $probe->state()['wxr']['base_url'] === 'https://old.test', 'WXR headers are saved separately.');
$last = batchFinish(new BatchProbe($config), $first);
check($last->data['processed'] === 43 && $last->data['counts'] === ['successful' => 41, 'skipped' => 2, 'failed' => 0], 'Authors, terms and posts share a precise data offset.');
check(count($GLOBALS['insert_attempts']) === 41, 'Adjacent author/term nodes never skip or repeat a valid post.');
remove_filter('wxr_importer.pre_process.term', '__return_false');

// Reimport edited posts by their GUID, including escaped GUIDs, without title/content matching.
$GLOBALS['imported_posts'] = $GLOBALS['insert_attempts'] = [];
$events = [];
$xml = str_replace('https://old.test/', 'https://old.test/?source=demo&amp;post=', batchXML(21, true));
$config = batchConfig(['key' => 'edited-posts', 'local_import_file' => batchFile($xml)], $events);
batchFinish(new BatchProbe($config));
foreach ($GLOBALS['imported_posts'] as &$post) {
    $post['post_title'] = 'Edited ' . $post['post_title'];
    $post['post_content'] = 'Edited content';
    $post['post_date'] = '2026-01-01 00:00:00';
}
unset($post);
$GLOBALS['insert_attempts'] = $GLOBALS['guid_lookups'] = [];
$last = batchFinish(new BatchProbe($config));
check($last->data['counts'] === ['successful' => 0, 'skipped' => 21, 'failed' => 0], 'Reimport skips edited posts with the same GUID.');
check(count($GLOBALS['imported_posts']) === 21 && $GLOBALS['insert_attempts'] === [], 'Edited posts are never reinserted.');
check(count($GLOBALS['guid_lookups']) === 21, 'Duplicate detection queries only source GUIDs rather than preloading all posts.');
$freshXML = str_replace('https://old.test/', 'https://different.test/', batchXML(1));
$freshConfig = batchConfig(['key' => 'new-guid', 'local_import_file' => batchFile($freshXML)], $events);
$GLOBALS['imported_posts'][1001]['post_title'] = 'Record 1';
$last = batchFinish(new BatchProbe($freshConfig));
check($last->data['counts']['successful'] === 1 && count($GLOBALS['insert_attempts']) === 1, 'Matching titles with distinct GUIDs retain the original GUID-based import behavior.');

// A theme switch must reject both the first Customizer batch and a later resumed batch.
$events = [];
$themeMods = [];
for ($i = 1; $i <= 21; $i++) $themeMods['review_mod_' . $i] = $i;
$customizerPath = batchFile(serialize(['template' => 'example-theme', 'mods' => $themeMods,
    'options' => ['review_customizer_option' => 'Imported option']]));
$config = batchConfig(['key' => 'theme-switch', 'local_import_file' => batchFile(batchXML(0)),
    'local_import_customizer_file' => $customizerPath], $events);
$probe = new BatchProbe($config);
for ($i = 0; $i < 3; $i++) $last = batchRequest($probe);
check($last->data['stage'] === 'customizer', 'Theme-switch fixture reaches Customizer after preparation.');
check(($probe->state()['records']['customizer']['template'] ?? '') === 'example-theme', 'The source template is saved outside the data-record offset.');
// Changing the source after preparation cannot rewrite the saved session's theme identity.
file_put_contents($customizerPath, serialize(['template' => 'other-theme', 'mods' => ['wrong' => true]]));
foreach ([0, 20] as $expectedOffset) {
    $GLOBALS['active_template'] = 'other-theme';
    $modsBefore = $GLOBALS['mods'] ?? [];
    $optionsBefore = $GLOBALS['options'];
    $processedBefore = $last->data['processed'];
    $failed = batchRequest(new BatchProbe($config), ['session' => $last->data['session']]);
    check($failed->status === 500 && strpos($failed->data['error'], 'active theme') !== false, 'A resumed Customizer batch rejects a changed active template.');
    check($failed->data['offset'] === $expectedOffset && $failed->data['processed'] === $processedBefore, 'A theme mismatch never advances progress or counts a record as failed.');
    check(($GLOBALS['mods'] ?? []) === $modsBefore && get_option('review_customizer_option') === ($optionsBefore['review_customizer_option'] ?? false), 'A mismatched batch writes neither mods nor Customizer options.');
    $GLOBALS['active_template'] = 'example-theme';
    $last = batchRequest(new BatchProbe($config), ['session' => $failed->data['session']]);
    check($last->status === 200, 'Switching back resumes the saved Customizer records.');
}
$last = batchFinish(new BatchProbe($config), $last);
check($last->data['counts'] === ['successful' => 22, 'skipped' => 0, 'failed' => 0], 'Theme-switch recovery preserves all record counts.');
check($GLOBALS['mods']['review_mod_21'] === 21 && get_option('review_customizer_option') === 'Imported option', 'Recovery applies the original prepared Customizer records.');
unset($GLOBALS['active_template']);

// All stages exceed the limit, including skipped widgets and one failed post.
$GLOBALS['imported_posts'] = $GLOBALS['insert_attempts'] = [];
$GLOBALS['fail_post'] = 21;
$events = [];
$widgets = [];
for ($i = 1; $i <= 41; $i++) $widgets['text-' . $i] = ['title' => 'Widget ' . $i];
$widgets['unknown-42'] = ['title' => 'Unavailable widget'];
$mods = [];
for ($i = 1; $i <= 41; $i++) $mods['mod_' . $i] = $i;
$settings = [];
for ($i = 1; $i <= 21; $i++) $settings[] = ['option_name' => 'settings_' . $i, 'file_url' => 'https://files.test/settings.json'];
$GLOBALS['downloads']['https://files.test/settings.json'] = '{"setting":"value"}';
$demo = ['key' => 'multi', 'local_import_file' => batchFile(batchXML(41)),
    'local_import_widget_file' => batchFile(json_encode(['sidebar' => $widgets])),
    'local_import_customizer_file' => batchFile(serialize(['template' => 'example-theme', 'mods' => $mods])), 'import_wsp' => $settings];
$config = batchConfig($demo, $events);
$GLOBALS['wp_registered_sidebars'] = ['sidebar' => []];
$GLOBALS['wp_registered_widget_controls'] = [['id_base' => 'text', 'name' => 'Text']];
$GLOBALS['options']['sidebars_widgets'] = [];
add_filter('wxr_importer.pre_process.post', static function ($data) { return (int) $data['post_id'] === 20 ? false : $data; });
$probe = new BatchProbe($config);
$first = batchRequest($probe);
check($first->data['counts'] === ['successful' => 19, 'skipped' => 1, 'failed' => 0] && $first->data['offset'] === 20, 'A skipped record advances the data offset.');
$failed = batchRequest(new BatchProbe($config), ['selected' => 999, 'offset' => 0, 'batch_size' => 999]);
check($failed->status === 500 && $failed->data['offset'] === 21 && $failed->data['counts']['failed'] === 1, 'Failures stop the batch and preserve accurate progress using the saved demo/size/offset.');
check($failed->data['resumable'] && strpos($failed->data['error'], 'record 21') !== false, 'Failures are actionable and offer Resume.');
$last = $failed;
$previous = $last->data['processed'];
$seen = [];
while ($last->data['status'] !== 'completed') {
    $last = batchRequest(new BatchProbe($config), ['session' => $last->data['session']]);
    check($last->status === 200, 'Resumed stage succeeds.');
    check($last->data['processed'] - $previous <= 20, 'Every request processes at most 20 records across all stages.');
    $previous = $last->data['processed'];
    $seen[$last->data['stage']] = true;
}
check($last->data['counts'] === ['successful' => 142, 'skipped' => 2, 'failed' => 1], 'All stage counts reconcile including skips and failures.');
check($last->data['total'] === 145 && $last->data['processed'] === 145, 'All stage data totals reconcile.');
check(count(get_option('sidebars_widgets')['sidebar']) === 41 && count($GLOBALS['imported_posts']) === 39, 'Resume never duplicates posts or widgets.');
check(count(array_unique($GLOBALS['insert_attempts'])) === count($GLOBALS['insert_attempts']), 'Failed and successful records are never attempted twice.');
check(isset($seen['settings'], $seen['customizer'], $seen['finalize']), 'Every stage completes in order.');
check($events === ['content', 'widgets', 'after'], 'All callbacks still run once after resuming.');
unset($GLOBALS['fail_post'], $GLOBALS['hooks']['wxr_importer.pre_process.post']);

// Blocked attachments and configured optional post types are warnings before any mutation.
$GLOBALS['imported_posts'] = $GLOBALS['insert_attempts'] = $GLOBALS['upload_attempts'] = [];
$GLOBALS['capabilities']['unfiltered_upload'] = false;
$events = [];
$attachmentURL = '<wp:attachment_url>https://files.test/icons/award.svg?version=2</wp:attachment_url>';
$allowedURL = '<wp:attachment_url>https://files.test/icons/photo.jpg?version=2</wp:attachment_url>';
$xml = preg_replace_callback('~<item>.*?</item>~s', static function ($matches) use ($attachmentURL, $allowedURL) {
    $item = $matches[0];
    if (strpos($item, '<wp:post_id>2</wp:post_id>') !== false)
        return str_replace('<wp:post_type>post</wp:post_type>', '<wp:post_type>attachment</wp:post_type>' . $attachmentURL, $item);
    if (strpos($item, '<wp:post_id>3</wp:post_id>') !== false)
        return str_replace('<wp:post_type>post</wp:post_type>', '<wp:post_type>listdom-plan</wp:post_type>', $item);
    if (strpos($item, '<wp:post_id>21</wp:post_id>') !== false)
        return str_replace('<wp:post_type>post</wp:post_type>', '<wp:post_type>attachment</wp:post_type>' . $allowedURL, $item);
    if (strpos($item, '<wp:post_id>22</wp:post_id>') !== false)
        return str_replace('<wp:post_type>post</wp:post_type>', '<wp:post_type>required-type</wp:post_type>', $item);
    return $item;
}, batchXML(24));
$config = batchConfig(['key' => 'asset-warnings', 'local_import_file' => batchFile($xml)], $events);
$config['optional_post_types'] = ['listdom-plan'];
$first = batchRequest(new BatchProbe($config));
check($first->status === 200 && $first->data['warning_count'] === 2 && $first->data['processed'] === 20, 'Blocked attachments and missing optional post types continue within the same batch.');
check($first->data['batch']['counts'] === ['successful' => 18, 'skipped' => 2, 'failed' => 0], 'The first batch reports only its own skips.');
check(strpos($first->data['batch']['warnings'][0], 'award.svg') !== false && strpos($first->data['batch']['warnings'][1], 'listdom-plan') !== false, 'Warnings explain the specific assets skipped.');
check($GLOBALS['upload_attempts'] === [], 'Blocked SVGs never reach the upload directory.');
$failed = batchRequest(new BatchProbe($config), ['session' => $first->data['session']]);
check($failed->status === 500 && $failed->data['batch']['counts'] === ['successful' => 0, 'skipped' => 0, 'failed' => 1], 'An allowed extension with a directory failure still pauses and reports only this batch.');
check($GLOBALS['upload_attempts'] === ['photo.jpg'], 'A URL query does not change the upload filename.');
$failed = batchRequest(new BatchProbe($config), ['session' => $first->data['session']]);
check($failed->status === 500 && strpos($failed->data['error'], 'required-type') !== false, 'An undeclared missing post type still stops the import.');
$resumed = batchRequest(new BatchProbe($config), ['session' => $first->data['session']]);
check($resumed->data['stage'] === 'widgets' && $resumed->data['batch']['stage'] === 'content', 'The last content batch is labeled content when the next stage is widgets.');
check($resumed->data['batch']['counts'] === ['successful' => 2, 'skipped' => 0, 'failed' => 0], 'Previous warnings and failures do not repeat in a clean batch.');
$last = batchFinish(new BatchProbe($config), $resumed);
check($last->data['title'] === 'Import completed with warnings' && $last->data['warning_count'] === 2 && $last->data['batch'] === null, 'Completion preserves the skip warning total without logging a phantom batch.');
check($last->data['counts'] === ['successful' => 20, 'skipped' => 2, 'failed' => 2], 'Completion counts include each record once.');

$GLOBALS['imported_posts'] = [];
$GLOBALS['demo_post_types'] = ['listdom-plan'];
$config = batchConfig(['key' => 'registered-plan', 'local_import_file' => batchFile(str_replace('<wp:post_type>post', '<wp:post_type>listdom-plan', batchXML(1)))], $events);
$config['optional_post_types'] = ['listdom-plan'];
$last = batchFinish(new BatchProbe($config));
check($last->data['warning_count'] === 0 && $last->data['counts']['successful'] === 1, 'An optional post type is imported when registered.');
unset($GLOBALS['demo_post_types'], $GLOBALS['capabilities']['unfiltered_upload']);

// User isolation, discard, permission checks, missing files, and uncertain interruption.
$events = [];
$config = batchConfig(['key' => 'discard', 'local_import_file' => batchFile(batchXML(41))], $events);
$probe = new BatchProbe($config);
$first = batchRequest($probe);
$saved = $probe->state();
$GLOBALS['current_user_id'] = 9;
$_POST = ['security' => 'webilia-wp-demo-ajax-verification'];
check(response([$probe, 'ajax_import_status'])->data === ['pending' => false], 'Pending sessions are scoped to the current user.');
response([$probe, 'ajax_discard_import']);
$GLOBALS['current_user_id'] = 4;
check($probe->state() === $saved, 'Another user cannot discard this session.');
$GLOBALS['capabilities']['manage_options'] = false;
check(response([$probe, 'ajax_discard_import'])->status === 403, 'Discard enforces capabilities.');
$GLOBALS['capabilities']['manage_options'] = true;
$_POST = ['security' => 'invalid'];
check(response([$probe, 'ajax_import_status'])->status === 403, 'Status enforces the AJAX nonce.');
$_POST = ['security' => 'webilia-wp-demo-ajax-verification'];
unlink($saved['records']['content']['path']);
check(batchRequest($probe)->status === 500 && $probe->state()['offset'] === $saved['offset'], 'Missing spools fail without resetting progress.');
$postCount = count($GLOBALS['imported_posts']);
response([$probe, 'ajax_discard_import']);
check($probe->state() === [] && count($GLOBALS['imported_posts']) === $postCount, 'Discard removes the session without deleting imported content.');
foreach ($saved['files']['temporary'] as $path) check(!is_file($path), 'Discard removes owned temporary files.');
$probe->save($saved + ['in_progress' => 'content:20']);
$interrupted = response([$probe, 'ajax_import_status'])->data;
check(!$interrupted['resumable'] && $interrupted['error'] !== '', 'Interrupted checkpoints explain why Resume is unavailable on reload.');
check(batchRequest($probe)->status === 409, 'An unknown mid-record outcome cannot silently replay non-idempotent work.');
response([$probe, 'ajax_discard_import']);
$legacy = ['signature' => 'old-import', 'selected' => ['import_file_name' => 'Placora Civic Demo'], 'in_progress' => 'content'];
$probe->save($legacy);
$status = response([$probe, 'ajax_import_status'])->data;
check($status['pending'] && !$status['resumable'] && $status['counts'] === null, 'Legacy imports do not invent batch progress or enable unsafe resumes.');
check(strpos($status['error'], 'no saved batch checkpoint') !== false && $status['demo'] === 'Placora Civic Demo', 'Legacy recovery explains the missing checkpoint and retains the demo name.');
check($probe->state() === $legacy, 'Reading legacy recovery status preserves the pending session.');
response([$probe, 'ajax_discard_import']);
echo "Demo batch boundaries, resume, counts, stages, mappings, security and discard checks passed.\n";
