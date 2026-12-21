<?php
/** Reviewed per-page metadata and indexing whitelist. Native contents never leave the server. */
if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI) { exit; }
final class IBF_Editorial_Review_V2 {
    const STATE = 'ibf_editorial_review_v2_20261221';
    const LOCK = 'ibf_url_migration_runner_20261221_lock';
    private static $plan;
    private static function stable($value) {
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= PHP_INT_MAX) { return (int) $value; }
        if (is_array($value)) { if (!array_is_list($value)) { ksort($value, SORT_STRING); } foreach ($value as &$child) { $child = self::stable($child); } unset($child); }
        return $value;
    }
    private static function digest($value) { $precision = ini_get('serialize_precision'); ini_set('serialize_precision', '-1'); try { return hash('sha256', json_encode(self::stable($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS)); } finally { ini_set('serialize_precision', $precision); } }
    private static function save($state) { if (get_option(self::STATE, null) === null) { add_option(self::STATE, $state, '', false); } else { update_option(self::STATE, $state, false); } }
    private static function record($row) {
        $value = get_option($row['storage']['option']);
        return isset($row['storage']['record_key']) ? $value[$row['storage']['record_key']] : $value;
    }
    private static function check_source($row) {
        $record = self::record($row);
        if (!is_array($record) || ($record['source_key'] ?? '') !== $row['source_key'] || ($record['record_hash'] ?? '') !== $row['record_hash']) { throw new RuntimeException('Source revision changed for page ' . $row['id']); }
        $body = $record; unset($body['record_hash']);
        if (!hash_equals($row['record_hash'], self::digest($body))) { throw new RuntimeException('Stored source integrity failed for page ' . $row['id']); }
        if (empty($record['publication']['eligible']) || !in_array($record['publication']['state'], array('publish', 'published'), true) || empty($record['canonical']['is_preferred_offer']) || $record['canonical']['source_key'] !== $row['source_key']) { throw new RuntimeException('Master eligibility changed for page ' . $row['id']); }
    }
    private static function check_page($row) {
        global $wpdb;
        $native = $wpdb->get_row($wpdb->prepare("SELECT ID,post_name,post_status,SHA2(post_content,256) content_sha,(SELECT SHA2(meta_value,256) FROM {$wpdb->postmeta} WHERE post_id=p.ID AND meta_key='_elementor_data' LIMIT 1) meta_sha FROM {$wpdb->posts} p WHERE ID=%d", $row['id']), ARRAY_A);
        if (!$native || $native['post_status'] !== 'publish' || '/' . $native['post_name'] . '/' !== $row['path'] || !hash_equals($row['before_content_sha'], $native['content_sha']) || !hash_equals($row['before_elementor_sha'], $native['meta_sha'])) { throw new RuntimeException('Page contents or publication changed for ' . $row['id']); }
    }
    private static function verify_native() {
        global $wpdb;
        $errors = array(); $count = 0; $records_verified = 0; $reviewed_pages_verified = 0;
        foreach (self::$plan['expected_native_options'] as $name => $expected) {
            $value = get_option($name, null);
            $records = strpos($name, 'ibf_master_samboat_records_v1_') === 0 ? $value : (strpos($name, 'idc_rental_catalogue_cb_') === 0 ? array($value) : array());
            foreach ($records as $record) {
                $body = $record; unset($body['record_hash']);
                if (hash_equals($record['record_hash'], self::digest($body))) { $records_verified++; } else { $errors[] = array('source_key' => $record['source_key'], 'reason' => 'record_hash_invalid'); }
                if (isset($record['reviewed_page'])) { if (hash_equals($record['publication']['reviewed_page_hash'], self::digest($record['reviewed_page']))) { $reviewed_pages_verified++; } else { $errors[] = array('source_key' => $record['source_key'], 'reason' => 'reviewed_page_hash_invalid'); } }
            }
            if ($name === 'ibf_master_inventory_v2' && is_array($value)) { unset($value['url_migration']); }
            $actual = self::digest($value);
            if (!hash_equals($expected, $actual)) { $errors[] = array('option' => $name, 'expected' => $expected, 'actual' => $actual); } else { $count++; }
        }
        $published = 0; $drafts = array(); $redirects = 0;
        foreach (self::$plan['boat_urls'] as $boat) {
            $post = $wpdb->get_row($wpdb->prepare("SELECT post_name,post_status FROM {$wpdb->posts} WHERE ID=%d", $boat['id']), ARRAY_A);
            if (!$post || $post['post_status'] !== $boat['status'] || '/' . $post['post_name'] . '/' !== $boat['new_path']) { $errors[] = array('page' => $boat['id'], 'reason' => 'slug_or_status_changed'); continue; }
            if ($boat['status'] !== 'publish') { $drafts[] = $boat['id']; continue; }
            $published++;
            $rows = $wpdb->get_results($wpdb->prepare("SELECT action_data,action_code,status,regex,action_type,match_type FROM {$wpdb->prefix}redirection_items WHERE url=%s AND status='enabled'", $boat['old_path']), ARRAY_A);
            $ok = count($rows) === 1;
            if ($ok) { $r = $rows[0]; $ok = (int) $r['action_code'] === 301 && (int) $r['regex'] === 0 && $r['action_type'] === 'url' && $r['match_type'] === 'url' && wp_parse_url($r['action_data'], PHP_URL_PATH) === $boat['new_path'] && (!wp_parse_url($r['action_data'], PHP_URL_HOST) || wp_parse_url($r['action_data'], PHP_URL_HOST) === 'ibizaboatfinder.com'); }
            if ($ok) { $redirects++; } else { $errors[] = array('page' => $boat['id'], 'reason' => 'redirect_mapping_changed'); }
        }
        $old_fields = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page' AND post_status='publish' AND post_content REGEXP '/(samboat|clickboat)-[0-9]+'");
        $old_fields += (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID WHERE p.post_type='page' AND p.post_status='publish' AND m.meta_key='_elementor_data' AND m.meta_value REGEXP '/(samboat|clickboat)-[0-9]+'");
        if ($old_fields) { $errors[] = array('reason' => 'old_numbered_paths_remain', 'fields' => $old_fields); }
        $http = array(); $samples = array(self::$plan['boat_urls'][0]);
        foreach (self::$plan['boat_urls'] as $boat) { if (strpos($boat['old_path'], '/clickboat-') === 0 && $boat['status'] === 'publish') { $samples[] = $boat; break; } }
        foreach ($samples as $boat) {
            $response = wp_remote_get(home_url($boat['old_path']) . '?ibf_redirect_check=20261221', array('redirection' => 0, 'timeout' => 20));
            $code = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response); $location = is_wp_error($response) ? '' : (string) wp_remote_retrieve_header($response, 'location');
            $ok = $code === 301 && wp_parse_url($location, PHP_URL_PATH) === $boat['new_path'] && strpos((string) wp_parse_url($location, PHP_URL_QUERY), 'ibf_redirect_check=20261221') !== false;
            $http[] = array('id' => $boat['id'], 'http_status' => $code, 'location' => $location, 'query_preserved' => $ok);
            if (!$ok) { $errors[] = array('page' => $boat['id'], 'reason' => 'public_redirect_query_test_failed'); }
        }
        return array('native_options_verified' => $count, 'record_hashes_verified' => $records_verified, 'reviewed_page_hashes_verified' => $reviewed_pages_verified, 'published_slugs_verified' => $published, 'drafts_preserved' => $drafts, 'enabled_301_verified' => $redirects, 'old_numbered_fields' => $old_fields, 'http_redirect_tests' => $http, 'errors' => $errors, 'verified_on' => gmdate('c'));
    }
    private static function purge() { if (function_exists('sg_cachepress_purge_cache')) { sg_cachepress_purge_cache(); } }
    private static function rendered($row, $released) {
        $response = wp_remote_get(home_url($row['path']), array('timeout' => 25, 'redirection' => 0));
        if (is_wp_error($response)) { return array('id' => $row['id'], 'ok' => false, 'error' => $response->get_error_message()); }
        $code = wp_remote_retrieve_response_code($response); $body = wp_remote_retrieve_body($response);
        $dom = new DOMDocument(); libxml_use_internal_errors(true); $dom->loadHTML('<?xml encoding="utf-8" ?>' . $body); libxml_clear_errors(); $xp = new DOMXPath($dom);
        $title = trim($xp->evaluate('string(//head/title)')); $descriptions = $xp->query('//head/meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="description"]');
        $description = $descriptions->length ? $descriptions->item(0)->getAttribute('content') : '';
        $canonicals = $xp->query('//head/link[contains(concat(" ",normalize-space(@rel)," ")," canonical ")]'); $canonical = $canonicals->length ? $canonicals->item(0)->getAttribute('href') : '';
        $robots = strtolower($xp->evaluate('string(//head/meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="robots"]/@content)'));
        $header = strtolower((string) wp_remote_retrieve_header($response, 'x-robots-tag')); $noindex = strpos($robots . ' ' . $header, 'noindex') !== false;
        $schema_errors = 0; $schemas = 0;
        foreach ($xp->query('//script[@type="application/ld+json"]') as $script) { $schemas++; json_decode($script->textContent, true); if (json_last_error() !== JSON_ERROR_NONE) { $schema_errors++; } }
        $expected_noindex = !$released || !$row['release_indexing'];
        $ok = $code === 200 && $title === $row['after_metadata']['ibf_seo_title'] && $descriptions->length === 1 && $description === $row['after_metadata']['ibf_seo_description'] && $canonicals->length === 1 && $canonical === home_url($row['path']) && $noindex === $expected_noindex && $schemas > 0 && $schema_errors === 0;
        return array('id' => $row['id'], 'url' => home_url($row['path']), 'http_status' => $code, 'title' => $title, 'description_count' => $descriptions->length, 'description_matches' => $description === $row['after_metadata']['ibf_seo_description'], 'canonical' => $canonical, 'canonical_count' => $canonicals->length, 'robots' => $robots, 'x_robots_tag' => $header, 'json_ld_blocks' => $schemas, 'invalid_json_ld' => $schema_errors, 'ok' => $ok, 'checked_on' => gmdate('c'));
    }
    private static function summary($state) { return array_diff_key($state, array('identity' => 1)); }
    public static function run($operation) {
        if (!current_user_can('manage_options') || untrailingslashit(home_url('/')) !== 'https://ibizaboatfinder.com') { throw new RuntimeException('Wrong site or capability.'); }
        self::$plan = require __DIR__ . '/editorial-plan-v1.php'; $identity = hash_file('sha256', __DIR__ . '/editorial-plan-v1.php'); $locked = false;
        try {
            if ($operation !== 'editorial-status') { if (!add_option(self::LOCK, array('started' => time()), '', false)) { throw new RuntimeException('Another writer is active.'); } $locked = true; }
            $state = get_option(self::STATE, null);
            if ($state && !hash_equals($identity, $state['identity'])) { throw new RuntimeException('Editorial plan identity changed.'); }
            if ($operation === 'editorial-preflight') {
                if ($state) { throw new RuntimeException('Editorial preflight already exists; inspect status.'); }
                $root = get_option('ibf_master_inventory_v2');
                if ((int) $root['url_migration']['page_patch_calls_remaining'] !== 0 || $root['url_migration']['new_page_generation_allowed'] !== false) { throw new RuntimeException('URL phase or generation gate changed.'); }
                $native = self::verify_native();
                $state = array('identity' => $identity, 'status' => 'preflight_checked', 'native' => $native, 'metadata_cursor' => 0, 'release_cursor' => 0, 'metadata_receipts' => array(), 'release_receipts' => array(), 'render_before' => array(), 'render_after' => array(), 'errors' => $native['errors']);
                if (!$state['errors']) { foreach (self::$plan['rows'] as $row) { self::check_page($row); self::check_source($row); } }
                self::save($state);
            } elseif ($operation === 'metadata-apply' || $operation === 'editorial-release') {
                if (!$state || $state['errors']) { throw new RuntimeException('A clean editorial preflight is required.'); }
                $release = $operation === 'editorial-release';
                if ($release && (count($state['render_before']) !== count(self::$plan['render_samples']) || in_array(false, array_column($state['render_before'], 'ok'), true))) { throw new RuntimeException('All rendered pre-release checks must pass.'); }
                $cursor = $release ? 'release_cursor' : 'metadata_cursor'; $receipts = $release ? 'release_receipts' : 'metadata_receipts'; $count = 0; $start = microtime(true);
                while ($state[$cursor] < count(self::$plan['rows']) && $count < 30 && microtime(true) - $start < 18) {
                    $row = self::$plan['rows'][$state[$cursor]]; self::check_page($row); self::check_source($row);
                    if (!current_user_can('edit_post', $row['id'])) { throw new RuntimeException('Page permission changed.'); }
                    foreach ($row['after_metadata'] as $key => $after) {
                        $live = (string) get_post_meta($row['id'], $key, true); $before = (string) ($row['before'][$key] ?? '');
                        if ($live !== $after) { if ($release || $live !== $before) { throw new RuntimeException('Metadata changed for page ' . $row['id']); } update_post_meta($row['id'], $key, $after); }
                        if ((string) get_post_meta($row['id'], $key, true) !== $after) { throw new RuntimeException('Metadata save did not verify.'); }
                    }
                    $flag = (string) get_post_meta($row['id'], '_idc_editorial_indexable', true); $before_flag = (string) ($row['before']['_idc_editorial_indexable'] ?? '');
                    if ($release && $row['release_indexing']) { if ($flag !== '1') { if ($flag !== $before_flag) { throw new RuntimeException('Indexing flag changed.'); } update_post_meta($row['id'], '_idc_editorial_indexable', '1'); } if (get_post_meta($row['id'], '_idc_editorial_indexable', true) !== '1') { throw new RuntimeException('Indexing opt-in did not verify.'); } }
                    elseif ($flag !== $before_flag) { throw new RuntimeException('A held or unreviewed indexing flag changed.'); }
                    $state[$receipts][] = array('id' => $row['id'], 'source_key' => $row['source_key'], 'metadata_verified' => true, 'indexing_released' => $release && $row['release_indexing'], 'verified_on' => gmdate('c'));
                    clean_post_cache($row['id']); wp_cache_delete($row['id'], 'post_meta'); wp_cache_delete($row['id'], 'posts');
                    $state[$cursor]++; $count++; self::save($state);
                }
                $state['status'] = $state[$cursor] === count(self::$plan['rows']) ? ($release ? 'released_pending_final_checks' : 'metadata_applied_pending_render') : ($release ? 'releasing' : 'metadata_running');
                if ($state[$cursor] === count(self::$plan['rows'])) { self::purge(); }
                self::save($state);
            } elseif ($operation === 'editorial-render-before' || $operation === 'editorial-render-after') {
                if (!$state || $state['metadata_cursor'] !== count(self::$plan['rows'])) { throw new RuntimeException('Metadata must be verified first.'); }
                $released = $operation === 'editorial-render-after'; $key = $released ? 'render_after' : 'render_before';
                if ($released && $state['release_cursor'] !== count(self::$plan['rows'])) { throw new RuntimeException('Whitelist release is incomplete.'); }
                $by_id = array_column(self::$plan['rows'], null, 'id'); $count = 0;
                foreach (self::$plan['render_samples'] as $id) { if (isset($state[$key][$id])) { continue; } $state[$key][$id] = self::rendered($by_id[$id], $released); self::save($state); if (++$count >= 2) { break; } }
                $state['status'] = count($state[$key]) === count(self::$plan['render_samples']) ? ($released ? 'final_render_checked' : 'pre_release_render_checked') : 'render_check_running'; self::save($state);
            } elseif ($operation === 'editorial-finalise') {
                if (!$state || $state['release_cursor'] !== 503 || count($state['render_after']) !== count(self::$plan['render_samples']) || in_array(false, array_column($state['render_after'], 'ok'), true)) { throw new RuntimeException('Post-release rendered verification is incomplete.'); }
                $native = self::verify_native(); if ($native['errors']) { throw new RuntimeException('Final native verification changed: ' . wp_json_encode($native['errors'])); }
                $response = wp_remote_get(home_url('/wp-sitemap-posts-page-1.xml'), array('timeout' => 30));
                if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) { throw new RuntimeException('Public child sitemap fetch failed.'); }
                $xml = simplexml_load_string(wp_remote_retrieve_body($response)); if (!$xml) { throw new RuntimeException('Child sitemap XML did not parse.'); }
                $xml->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9'); $urls = array_map('strval', $xml->xpath('//s:url/s:loc')); $lookup = array_fill_keys($urls, true); $released_ids = array(); $held_ids = array();
                foreach (self::$plan['rows'] as $row) { $included = isset($lookup[home_url($row['path'])]); if ($included !== $row['release_indexing']) { throw new RuntimeException('Sitemap eligibility mismatch for page ' . $row['id']); } if ($row['release_indexing']) { $released_ids[] = $row['id']; } else { $held_ids[] = $row['id']; } }
                foreach ($urls as $url) { if (preg_match('~/(?:samboat|clickboat)-[0-9]+/~', $url)) { throw new RuntimeException('Old numbered boat URL remains in sitemap.'); } }
                $root = get_option('ibf_master_inventory_v2'); $root['url_migration']['status'] = 'complete'; $root['url_migration']['new_page_generation_allowed'] = true; $root['url_migration']['blocker'] = ''; $root['url_migration']['verified_on'] = gmdate('c');
                $root['url_migration']['editorial_review'] = array('reviewed_pages' => 503, 'metadata_verified' => 503, 'new_indexing_opt_ins' => $released_ids, 'held_noindex_ids' => $held_ids, 'public_sitemap_urls' => count($urls), 'verified_on' => gmdate('c'), 'search_console_resubmission' => 'pending');
                update_option('ibf_master_inventory_v2', $root, false);
                $state['status'] = 'verified_pending_search_console'; $state['final_native'] = $native; $state['sitemap'] = array('urls' => count($urls), 'new_opt_ins' => count($released_ids), 'held_noindex' => $held_ids, 'checked_on' => gmdate('c')); self::save($state);
            } elseif ($operation !== 'editorial-status') { throw new RuntimeException('Unsupported editorial operation.'); }
            echo wp_json_encode(array('success' => true, 'data' => $state ? self::summary($state) : array('status' => 'not_preflighted'))) . PHP_EOL;
        } finally { if ($locked) { delete_option(self::LOCK); } }
    }
}
IBF_Editorial_Review_V2::run(isset($args[0]) ? $args[0] : 'editorial-status');
