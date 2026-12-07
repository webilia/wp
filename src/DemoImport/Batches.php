<?php
namespace Webilia\WP\DemoImport;

use Webilia\WP\DemoImport\Importer\WPImporterLogger;

trait Batches
{
    /** @var array<mixed> Counts and warnings for the current request. */
    private $current_batch = [];
    /**
     * Restore the native WXR processor for this request.
     * @param array<mixed> $state
     * @return BatchWXRImporter
     */
    protected function batch_importer(array $state = []): BatchWXRImporter
    {
        $this->include_importer_dependencies();
        $importer = new BatchWXRImporter(['fetch_attachments' => true, 'default_author' => get_current_user_id(),
            'prefill_existing_posts' => false, 'prefill_existing_comments' => false, 'prefill_existing_terms' => false]);
        $importer->set_logger(new WPImporterLogger());
        $importer->restore($state);
        return $importer;
    }

    /**
     * Serialize mutations under the current user's import lock.
     * @param string $operation
     * @return void
     */
    protected function ajax_batch_request(string $operation = 'next'): void
    {
        $this->verify_ajax_call();
        $this->current_batch = [];
        if ($operation === 'status')
        {
            $data = $this->get_import_data();
            wp_send_json($data ? $this->batch_response($data) : ['pending' => false]);
        }

        $lock = 'webilia_wp_demo_import_lock_' . get_current_user_id();
        $token = bin2hex(random_bytes(16));
        if (!$this->claim_import_lock($lock, $token))
        {
            wp_send_json(['error' => __('An import request is already running.', $this->text_domain())], 409);
        }

        // Keep sources and checkpoints after fatal errors; release only the request guard.
        register_shutdown_function(function () use ($lock, $token)
        {
            $this->release_import_lock($lock, $token);
        });
        $status = 200;
        try
        {
            if ($operation === 'discard')
            {
                $data = $this->get_import_data();
                $requested = isset($_POST['session']) ? sanitize_text_field((string) $_POST['session']) : '';
                if ($requested !== '' && $requested !== ($data['id'] ?? ''))
                    $result = new \WP_Error('import_changed', __('The pending import has changed. Reload the page.', $this->text_domain()));
                else
                {
                    $this->clear_import_data();
                    $result = ['pending' => false];
                }
            }
            else if ($operation === 'finish' && ($this->get_import_data()['stage'] ?? '') !== 'finalize')
                $result = new \WP_Error('import_not_ready', __('Import is not ready to finish. Resume the import first.', $this->text_domain()));
            else if ($operation === 'customizer' && ($this->get_import_data()['stage'] ?? '') !== 'customizer')
                $result = new \WP_Error('import_not_ready', __('Resume the saved import before applying Customizer data.', $this->text_domain()));
            else $result = $this->next_import_batch();
            if (is_wp_error($result))
            {
                $code = $result->get_error_code();
                $conflicts = ['import_missing', 'import_uncertain', 'import_changed', 'import_not_ready'];
                $status = $code === 'invalid_demo' ? 400 : (in_array($code, $conflicts, true) ? 409 : 500);
                $result = ['error' => $result->get_error_message()] + $this->batch_response($this->get_import_data());
            }
        }
        catch (\Throwable $error)
        {
            error_log('Webilia demo import: ' . $error->getMessage());
            $status = 500;
            $data = $this->get_import_data();
            if (!empty($data['in_progress']))
                $message = __('A record or callback was interrupted. Inspect the partial import before discarding this session.',
                    $this->text_domain());
            else $message = __('The import could not continue. Check the source files and server logs, then Resume.', $this->text_domain());
            $data['error'] = $message;
            try
            {
                if ($this->owns_import_lock($lock, $token)) $this->set_import_data($data);
            }
            catch (\Throwable $checkpoint_error)
            {
                // A failed checkpoint must not replace the original AJAX error with a fatal response.
                error_log('Webilia demo import checkpoint: ' . $checkpoint_error->getMessage());
            }

            $result = ['error' => $message] + $this->batch_response($data);
        }
        finally { $this->release_import_lock($lock, $token); }

        wp_send_json($result, $status);
    }

    /**
     * Return progress for the current user.
     * @return void
     */
    public function ajax_import_status(): void { $this->ajax_batch_request('status'); }

    /**
     * Clear a pending session and its owned files.
     * @return void
     */
    public function ajax_discard_import(): void { $this->ajax_batch_request('discard'); }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    protected function batch_response(array $data): array
    {
        $counts = $data['counts'] ?? null;
        $resumable = !empty($data['id']) && empty($data['in_progress']);
        $error = $data['error'] ?? '';
        if ($data && !$resumable && $error === '')
        {
            if (empty($data['id']))
                $error = __('This import has no saved batch checkpoint and cannot be resumed safely.', $this->text_domain());
            else $error = __('A record or callback was interrupted. Inspect the partial import before discarding this session.',
                $this->text_domain());
        }

        $total = 0;
        foreach ($data['records'] ?? [] as $records) $total += $records['total'];
        return [
            'pending' => (bool) $data, 'status' => ($data['stage'] ?? '') === 'finalize' ? 'afterAllImportAJAX' : 'newAJAX',
            'session' => $data['id'] ?? '', 'demo' => $data['selected']['import_file_name'] ?? $data['selected']['key'] ?? '',
            'stage' => $data['stage'] ?? 'prepare', 'offset' => $data['offset'] ?? 0, 'batch_size' => 20,
            'processed' => $counts ? array_sum($counts) : 0, 'total' => $total, 'counts' => $counts,
            'error' => $error, 'resumable' => $resumable,
            'batch' => $this->current_batch ?: null, 'warning_count' => $data['warning_count'] ?? 0,
        ];
    }

    /**
     * Process at most twenty data records from the saved stage.
     * @return array<mixed>|\WP_Error
     */
    protected function next_import_batch()
    {
        $data = $this->get_import_data();
        $requested = isset($_POST['session']) ? sanitize_text_field((string) $_POST['session']) : '';
        if (!$data && $requested !== '')
        {
            $completed = get_transient($this->import_data_transient_key() . '_completed');
            if (is_array($completed) && ($completed['session'] ?? '') === $requested) return $completed;
            return new \WP_Error('import_missing',
                __('The saved import no longer exists. Reload the page to start a new import.', $this->text_domain()));
        }

        if ($data && (!isset($data['id']) || !empty($data['in_progress'])))
            return new \WP_Error('import_uncertain',
                __('A record or callback was interrupted. Inspect the partial import before discarding this session.',
                    $this->text_domain()));
        if ($data && $requested !== '' && $requested !== $data['id'])
            return new \WP_Error('import_changed', __('The pending import has changed. Reload the page before continuing.', $this->text_domain()));
        if (!$data)
        {
            if ($this->recovered_import_lock)
            {
                $this->set_import_data(['in_progress' => 'unknown']);
                return new \WP_Error('import_uncertain',
                    __('An interrupted import has no checkpoint. Inspect the partial import before discarding this session.',
                        $this->text_domain()));
            }

            $demos = $this->demo();
            $index = isset($_POST['selected']) && is_scalar($_POST['selected']) ? absint($_POST['selected']) : -1;
            if (empty($demos[$index]) || !is_array($demos[$index]))
                return new \WP_Error('invalid_demo', __('Selected demo is invalid.', $this->text_domain()));
            $data = ['id' => bin2hex(random_bytes(16)), 'selected' => $demos[$index], 'stage' => 'prepare',
                'batch_size' => 20, 'offset' => 0, 'cursor' => 0, 'counts' => ['successful' => 0, 'skipped' => 0, 'failed' => 0]];
            $this->set_import_data($data);
        }

        unset($data['error']);
        if ($data['stage'] === 'prepare')
        {
            $result = $this->prepare_batch_session($data);
            if (is_wp_error($result)) return $this->batch_error($data, $result);
        }

        if ($data['stage'] === 'finalize') return $this->finish_batch_session($data);

        $stage = $data['stage'];
        $records = $data['records'][$stage];
        if ($stage === 'customizer' && !empty($data['files']['customizer'])
            && ($records['template'] ?? '') !== get_template())
            return $this->batch_error($data, new \WP_Error('customizer_theme',
                __('Customizer file does not match the active theme.', $this->text_domain())));
        $importer = $this->batch_importer($data['wxr'] ?? []);
        $stream = @fopen($records['path'], 'rb');
        if (!$stream)
            return $this->batch_error($data, new \WP_Error('records_missing',
                __('Import records are missing or unreadable. Discard this session and start again.', $this->text_domain())));
        try
        {
            if (fseek($stream, $data['cursor']) !== 0) throw new \RuntimeException('Could not seek import records.');
            if (empty($data['started'][$stage]))
            {
                $data['in_progress'] = $stage . '_start';
                $this->set_import_data($data);
                if ($stage === 'content')
                {
                    $this->before_content_import($data['selected']);
                    $this->refresh_active_import_lock();
                    $result = $importer->begin($data['files']['content']);
                    if (is_wp_error($result)) return $this->batch_error($data, $result);
                }
                else if ($stage === 'widgets') $this->before_widgets_import($data['selected']);
                $data['started'][$stage] = true;
                unset($data['in_progress']);
                $data['wxr'] = $importer->checkpoint();
                $this->set_import_data($data);
            }

            if ($stage === 'content') $importer->processing();
            for ($n = 0; $n < $data['batch_size'] && $data['offset'] < $records['total']; $n++)
            {
                $record = RecordFile::read($stream);
                $data['in_progress'] = $stage . ':' . $data['offset'];
                $this->set_import_data($data);
                $result = $this->process_batch_record($stage, $record, $importer);
                $warning = is_wp_error($result) ? $this->import_record_warning($record, $result, $data['offset'] + 1) : '';
                $outcome = $warning !== '' || $result === false ? 'skipped' : (is_wp_error($result) ? 'failed' : 'successful');
                $data['counts'][$outcome]++;
                if ($warning !== '') $data['warning_count'] = ($data['warning_count'] ?? 0) + 1;
                $data['offset']++;
                $data['cursor'] = ftell($stream);
                $data['wxr'] = $importer->checkpoint();
                unset($data['in_progress']);
                $this->set_import_data($data);

                if (!$this->current_batch)
                    $this->current_batch = ['stage' => $stage, 'counts' => ['successful' => 0, 'skipped' => 0, 'failed' => 0], 'warnings' => []];
                $this->current_batch['counts'][$outcome]++;
                if ($warning !== '') $this->current_batch['warnings'][] = $warning;

                if ($outcome === 'failed')
                {
                    $message = sprintf(__('Stage %1$s, record %2$d: %3$s Resume continues with the next unprocessed record.', $this->text_domain()),
                        $stage, $data['offset'], $result->get_error_message());
                    return $this->batch_error($data, new \WP_Error('record_failed', $message));
                }
            }
        }
        finally
        {
            fclose($stream);
            if ($stage === 'content') $importer->pause();
        }

        if ($data['offset'] === $records['total'])
        {
            $stages = ['content', 'widgets', 'settings', 'customizer', 'finalize'];
            $data['stage'] = $stages[array_search($stage, $stages, true) + 1];
            $data['offset'] = 0;
            $data['cursor'] = 0;
        }

        // Commit the completed batch/stage before sending its response.
        $this->set_import_data($data);
        return $this->batch_response($data);
    }

    /**
     * @param array<mixed> $data
     * @param \WP_Error $error
     * @return \WP_Error
     */
    protected function batch_error(array $data, \WP_Error $error): \WP_Error
    {
        $data['error'] = $error->get_error_message();
        $this->set_import_data($data);
        return $error;
    }

    /**
     * Decode JSON and serialized formats once; stream WXR into seekable records.
     * @param array<mixed> $data
     * @return null|\WP_Error
     */
    protected function prepare_batch_session(array &$data)
    {
        if (empty($data['files']))
        {
            $this->cleanup_import_files(['temporary' => $data['preparing_temporary'] ?? []]);
            unset($data['preparing_temporary']);
            $files = $this->prepare_import_files($data['selected']);
            if (is_wp_error($files)) return $files;
            $data['files'] = $files;
            $this->set_import_data($data);
        }

        $importer = $this->batch_importer();
        foreach (['content', 'widgets', 'settings', 'customizer'] as $stage)
        {
            if (isset($data['records'][$stage])) continue;
            $path = tempnam(get_temp_dir(), 'wdi-records-');
            if ($path === false) throw new \RuntimeException('Could not create import records.');
            @chmod($path, 0600);
            $data['files']['temporary'][] = $path;
            $this->set_import_data($data);
            $stream = fopen($path, 'wb');
            if (!$stream) throw new \RuntimeException('Could not open import records.');
            $headers = [];
            try
            {
                if ($stage === 'content')
                {
                    $total = $importer->prepare($data['files']['content'], $stream);
                    if (is_wp_error($total)) return $total;
                    $data['wxr'] = $importer->checkpoint();
                }
                else
                {
                    $records = $this->prepare_other_records($stage, $data['files'], $headers);
                    if (is_wp_error($records)) return $records;
                    $total = count($records);
                    foreach ($records as $record) RecordFile::append($stream, $record);
                }

                if (!fflush($stream)) throw new \RuntimeException('Could not flush import records.');
            }
            finally { fclose($stream); }

            $data['records'][$stage] = ['path' => $path, 'total' => $total] + $headers;
            $this->set_import_data($data);
        }

        $data['stage'] = 'content';
        $this->set_import_data($data);
        return null;
    }

    /**
     * @param string $stage
     * @param array<mixed> $files
     * @param array<mixed> $headers
     * @return array<mixed>|\WP_Error
     */
    protected function prepare_other_records(string $stage, array $files, array &$headers = [])
    {
        $records = [];
        if ($stage === 'settings')
        {
            foreach ($files['wsp'] ?? [] as $item)
            {
                $raw = @file_get_contents($item['file_path']);
                $options = is_string($raw) ? json_decode($raw, true) : null;
                if (!is_array($options)) return new \WP_Error('settings_invalid',
                    __('Settings import file must contain valid JSON options.', $this->text_domain()));
                $records[] = ['type' => 'option', 'key' => $item['option_name'], 'value' => $options];
            }

            return $records;
        }

        if (empty($files[$stage])) return [];
        $raw = @file_get_contents($files[$stage]);
        if ($stage === 'widgets')
        {
            $widgets = is_string($raw) ? json_decode($raw) : null;
            // JSON objects are required, including empty objects; an array is not a widget export.
            if (!is_object($widgets))
                return new \WP_Error('widgets_invalid', __('Widgets file format is invalid.', $this->text_domain()));
            foreach ($widgets as $sidebar => $items)
            {
                if (!is_object($items)) continue;
                foreach ($items as $id => $widget)
                    $records[] = ['sidebar' => $sidebar, 'id' => $id, 'widget' => json_decode(json_encode($widget), true)];
            }

            return $records;
        }

        $customizer = is_string($raw) ? @unserialize($raw, ['allowed_classes' => false]) : false;
        if (!is_array($customizer) || !isset($customizer['template'], $customizer['mods']) || !is_array($customizer['mods']))
            return new \WP_Error('customizer_invalid', __('Customizer data format is invalid.', $this->text_domain()));
        if ((string) $customizer['template'] !== get_template())
            return new \WP_Error('customizer_theme', __('Customizer file does not match the active theme.', $this->text_domain()));
        $headers['template'] = (string) $customizer['template'];
        foreach ($customizer['mods'] as $key => $value) $records[] = ['type' => 'mod', 'key' => $key, 'value' => $value];
        foreach (is_array($customizer['options'] ?? null) ? $customizer['options'] : [] as $key => $value)
            $records[] = ['type' => 'option', 'key' => $key, 'value' => $value];
        return $records;
    }

    /**
     * @param string $stage
     * @param array<mixed> $record
     * @param BatchWXRImporter $importer
     * @return mixed
     */
    protected function process_batch_record(string $stage, array $record, BatchWXRImporter $importer)
    {
        if ($stage === 'content') return $importer->record($record);
        if ($stage === 'widgets') return $this->import_widget_record($record['sidebar'], (string) $record['id'], $record['widget']);
        if (!is_string($record['key']) || $record['key'] === '') return false;
        if ($record['type'] === 'mod') set_theme_mod($record['key'], $record['value']);
        else update_option($record['key'], $record['value']);
        return null;
    }

    /**
     * Explain recoverable skips. Only failures that occur before a record is written qualify.
     * @param array<mixed> $record
     * @param \WP_Error $error
     * @param int $number
     * @return string
     */
    protected function import_record_warning(array $record, \WP_Error $error, int $number): string
    {
        if ($record['type'] !== 'item') return '';
        $post = $record['parsed']['data'] ?? [];
        $type = $post['post_type'] ?? '';
        $code = $error->get_error_code();
        if ($type === 'attachment' && $code === 'wxr_importer.attachment_type_not_allowed')
        {
            $url = !empty($post['attachment_url']) ? $post['attachment_url'] : ($post['guid'] ?? '');
            $name = basename((string) wp_parse_url($url, PHP_URL_PATH));
        }
        else if ($code === 'wxr_importer.invalid_post_type' && in_array($type, (array) $this->get_config('optional_post_types', []), true))
        {
            $name = $post['post_title'] ?: $type;
        }
        else return '';

        return sprintf(__('Record %1$d skipped (%2$s): %3$s', $this->text_domain()), $number, $name, $error->get_error_message());
    }

    /**
     * Finalize once after all stages, retaining a receipt for lost responses.
     * @param array<mixed> $data
     * @return array<mixed>
     */
    protected function finish_batch_session(array $data): array
    {
        $importer = $this->batch_importer($data['wxr']);
        foreach (['wxr', 'after'] as $step)
        {
            if (!empty($data['finished'][$step])) continue;
            $data['in_progress'] = 'finalize_' . $step;
            $this->set_import_data($data);
            if ($step === 'wxr') $importer->finish();
            else $this->after_import($data['selected']);
            $data['finished'][$step] = true;
            unset($data['in_progress']);
            $data['wxr'] = $importer->checkpoint();
            $this->set_import_data($data);
        }

        $result = $this->batch_response($data);
        $result['pending'] = false;
        $result['status'] = 'completed';
        $result['title'] = __('Import Complete!', $this->text_domain());
        if ($data['counts']['failed'] || $result['warning_count'])
        {
            $result['title'] = __('Import completed with warnings', $this->text_domain());
            $result['message'] = sprintf(__('Import totals: %1$d successful, %2$d skipped, %3$d failed.', $this->text_domain()),
                $data['counts']['successful'], $data['counts']['skipped'], $data['counts']['failed']);
        }
        else $result['message'] = __('Demo data imported successfully.', $this->text_domain());
        // A lost completion response may be retried without running completion hooks again.
        set_transient($this->import_data_transient_key() . '_completed', $result, HOUR_IN_SECONDS);
        $this->clear_import_data();
        return $result;
    }
}
