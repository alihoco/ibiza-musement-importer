<?php
/** Server-local verification and held-provider merge. Only counts and hashes are returned. */
if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI) { exit; }
final class IBF_VeryBoat_Final_V1 {
    const STATE = 'ibf_veryboat_native_ingestion_20261221';
    const LOCK = 'ibf_url_migration_runner_20261221_lock';
    private static $plan;
    private static function ordered($value, $normalise) {
        if ($normalise && is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= PHP_INT_MAX) { return (int) $value; }
        if (is_array($value)) { if (!array_is_list($value)) { ksort($value, SORT_STRING); } foreach ($value as &$child) { $child = self::ordered($child, $normalise); } unset($child); }
        return $value;
    }
    private static function digest($value, $normalise = true) {
        $precision = ini_get('serialize_precision'); ini_set('serialize_precision', '-1');
        try { $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS; if (!$normalise) { $flags |= JSON_PRESERVE_ZERO_FRACTION; } return hash('sha256', json_encode(self::ordered($value, $normalise), $flags)); }
        finally { ini_set('serialize_precision', $precision); }
    }
    private static function desired() {
        $values = array(); $records = array(); $storage = array();
        foreach (self::$plan['record_shards'] as $name) {
            $value = get_option($name);
            if (!is_array($value)) { throw new RuntimeException('A private record shard has an unexpected shape.'); }
            foreach ($value as $key => &$record) {
                $body = $record; unset($body['record_hash']); $new = self::digest($body);
                if ($record['supplier'] !== 'veryboat' || $record['publication']['state'] !== 'hold_supplier_permission' || $record['publication']['eligible'] !== false || $record['publication']['new_page_allowed'] !== false || $record['canonical']['is_preferred_offer'] !== false || $record['publication']['wp_id'] !== null || $record['publication']['path'] !== null) { throw new RuntimeException('A private publication hold changed.'); }
                $record['record_hash'] = $new; $records[$key] = $record; $storage[$key] = array('option' => $name, 'key' => $key);
            }
            unset($record); $values[$name] = $value;
        }
        if (count($records) !== 351) { throw new RuntimeException('Private record count changed.'); }
        $index = array();
        foreach ($records as $key => $record) {
            $index[$key] = array('source_key' => $key, 'supplier' => 'veryboat', 'storage' => $storage[$key], 'name' => $record['catalogue']['title'], 'category' => 'private_charter', 'wp_id' => null, 'path' => null, 'publication_state' => 'hold_supplier_permission', 'eligible' => false, 'canonical_key' => $record['canonical']['source_key'], 'preferred' => false, 'source_capture_preserved' => true, 'record_hash' => $record['record_hash'], 'duplicate_status' => $record['review']['duplicate_status'], 'proposed_match_only' => $record['canonical']['proposed_match_only'] ?? true, 'identity_audit_status' => $record['review']['identity_audit']['status'] ?? 'not_in_168_record_audit');
        }
        $offset = 0;
        foreach (self::$plan['index_groups'] as $group) { $values[$group['option']] = array_slice($index, $offset, $group['count'], true); $offset += $group['count']; }
        if ($offset !== 351) { throw new RuntimeException('Private index boundaries changed.'); }
        $values['ibf_master_veryboat_v1'] = get_option('ibf_master_veryboat_v1');
        foreach ($values as $name => $value) { if (!hash_equals(self::$plan['expected_after_native'][$name], self::digest($value))) { throw new RuntimeException('Rebuilt private value differs from the reviewed projection: ' . $name); } }
        return $values;
    }
    private static function root_merge($state) {
        global $wpdb;
        wp_cache_delete('ibf_master_inventory_v2', 'options'); $root = get_option('ibf_master_inventory_v2');
        if ($root['url_migration']['status'] !== 'complete' || $root['url_migration']['editorial_review']['search_console_resubmission'] !== 'submitted_successfully') { throw new RuntimeException('The public migration and sitemap phase is not verified complete.'); }
        $combined = array();
        foreach (self::$plan['expected_original_indexes'] as $name => $expected) {
            $value = get_option($name);
            if (!hash_equals($expected, self::digest($value))) { throw new RuntimeException('An existing supplier index changed.'); }
            foreach ($value as $key => $row) { if (isset($combined[$key])) { throw new RuntimeException('Existing source index keys overlap.'); } $combined[$key] = $row; }
        }
        if (count($combined) !== 1245) { throw new RuntimeException('Existing inventory union changed.'); }
        $new_names = array(); $private_count = 0;
        foreach (self::$plan['index_groups'] as $group) {
            $new_names[] = $group['option']; $value = get_option($group['option']);
            foreach ($value as $key => $row) {
                if (isset($combined[$key]) || $row['eligible'] !== false || $row['preferred'] !== false || $row['publication_state'] !== 'hold_supplier_permission' || $row['wp_id'] !== null || $row['path'] !== null) { throw new RuntimeException('A private index hold or identity changed.'); }
                $record = get_option($row['storage']['option'])[$row['storage']['key']];
                if ($record['record_hash'] !== $row['record_hash']) { throw new RuntimeException('Private index revision does not match its record.'); }
                $combined[$key] = $row; $private_count++;
            }
        }
        if ($private_count !== 351 || count($combined) !== 1596) { throw new RuntimeException('Final source count mismatch.'); }
        $expected_names = array_merge(array_keys(self::$plan['expected_original_indexes']), $new_names);
        foreach ($root['index_shards'] as $name) { if (!in_array($name, $expected_names, true)) { throw new RuntimeException('An unknown newer index must be preserved and reviewed.'); } }
        $already = ($root['provider_ingestions']['veryboat']['status'] ?? '') === 'private_complete';
        if (!$already && (int) $root['source_record_count'] !== 1245) { throw new RuntimeException('Root count changed before the private merge.'); }
        $before_pages = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page'");
        $root['index_shards'] = array_values(array_unique(array_merge($root['index_shards'], $new_names)));
        $root['source_record_count'] = count($combined); $root['counts_by_supplier']['veryboat'] = 351;
        if (!is_array($root['inactive_suppliers']) || !array_is_list($root['inactive_suppliers'])) { throw new RuntimeException('Inactive supplier shape changed.'); }
        if (!in_array('veryboat', $root['inactive_suppliers'], true)) { $root['inactive_suppliers'][] = 'veryboat'; }
        $root['supplier_publication_states']['veryboat'] = 'hold_supplier_permission';
        $root['provider_manifests']['veryboat'] = 'ibf_master_veryboat_v1';
        $root['provider_ingestions']['veryboat'] = array('status' => 'private_complete', 'record_count' => 351, 'native_options' => 97, 'publication_allowed' => false, 'asset_reuse_allowed' => false, 'rates_confirmed' => false, 'record_hash_encoding' => 'WordPress-normalized canonical JSON v1', 'verified_on' => gmdate('c'));
        if (!$already) { update_option('ibf_master_inventory_v2', $root, false); }
        $saved = get_option('ibf_master_inventory_v2');
        if (self::digest($saved) !== self::digest($root) && !$already) { throw new RuntimeException('The fresh root merge did not verify.'); }
        if ((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page'") !== $before_pages) { throw new RuntimeException('Unexpected page creation during a private-only import.'); }
        if (function_exists('sg_cachepress_purge_cache')) { sg_cachepress_purge_cache(); }
        $response = wp_remote_get(home_url('/wp-sitemap-posts-page-1.xml'), array('timeout' => 30));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) { throw new RuntimeException('Final public sitemap could not be verified.'); }
        $xml = simplexml_load_string(wp_remote_retrieve_body($response)); $xml->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $urls = $xml->xpath('//s:url/s:loc'); if (count($urls) !== self::$plan['sitemap_urls']) { throw new RuntimeException('A private merge changed public sitemap coverage.'); }
        return array('source_record_count' => 1596, 'veryboat_records' => 351, 'all_veryboat_held' => true, 'native_options_verified' => 97, 'private_record_hashes_verified' => 351, 'existing_index_shards_preserved' => 18, 'private_index_shards_added' => 5, 'public_pages_created' => 0, 'veryboat_publication_released' => 0, 'public_sitemap_urls' => count($urls), 'root_hash' => self::digest($saved), 'verified_on' => gmdate('c'));
    }
    public static function run($operation) {
        if (!current_user_can('manage_options') || untrailingslashit(home_url('/')) !== 'https://ibizaboatfinder.com') { throw new RuntimeException('Wrong site or capability.'); }
        self::$plan = require __DIR__ . '/veryboat-final-plan-v1.php'; $identity = hash_file('sha256', __DIR__ . '/veryboat-final-plan-v1.php'); $locked = false;
        try {
            $state = get_option(self::STATE, null);
            if ($state && !hash_equals($identity, $state['identity'])) { throw new RuntimeException('Private plan identity changed.'); }
            if ($operation === 'vb-run') {
                if (!add_option(self::LOCK, array('started' => time()), '', false)) { throw new RuntimeException('Another migration writer is active.'); } $locked = true;
                if (!$state) {
                    $state = array('identity' => $identity, 'status' => 'checked', 'cursor' => 0, 'receipts' => array(), 'known_placeholder_rebuilt' => false);
                    foreach (self::$plan['expected_before_native'] as $name => $expected) {
                        $value = get_option($name);
                        if ($name === self::$plan['known_placeholder_index'] && $value === '[wpvibe-masked: credential]') { $state['known_placeholder_rebuilt'] = true; continue; }
                        if (!hash_equals($expected, self::digest($value))) { throw new RuntimeException('A private preimage changed: ' . $name); }
                    }
                    add_option(self::STATE, $state, '', false);
                }
                $desired = self::desired(); $names = array_keys(self::$plan['expected_after_native']); $start = microtime(true);
                while ($state['cursor'] < count($names) && microtime(true) - $start < 18) {
                    $name = $names[$state['cursor']]; $current = get_option($name); $after = self::$plan['expected_after_native'][$name];
                    if (hash_equals($after, self::digest($current))) { $result = 'already_verified'; }
                    else {
                        $placeholder = $name === self::$plan['known_placeholder_index'] && $current === '[wpvibe-masked: credential]';
                        if (!$placeholder && !hash_equals(self::$plan['expected_before_native'][$name], self::digest($current))) { throw new RuntimeException('A private value changed before its native update.'); }
                        update_option($name, $desired[$name], false);
                        if (!hash_equals($after, self::digest(get_option($name)))) { throw new RuntimeException('A private native save did not verify.'); }
                        $result = $placeholder ? 'known_placeholder_rebuilt_from_held_records' : 'integrity_metadata_normalised_verified';
                    }
                    $state['receipts'][] = array('option' => $name, 'after_hash' => $after, 'result' => $result, 'verified_on' => gmdate('c')); $state['cursor']++; update_option(self::STATE, $state, false);
                }
                if ($state['cursor'] === count($names)) { $state['final'] = self::root_merge($state); $state['status'] = 'complete_private_held'; } else { $state['status'] = 'running'; }
                update_option(self::STATE, $state, false);
            } elseif ($operation !== 'vb-status') { throw new RuntimeException('Unsupported private operation.'); }
            if ($state) { unset($state['identity']); }
            echo wp_json_encode(array('success' => true, 'data' => $state ?: array('status' => 'not_started'))) . PHP_EOL;
        } finally { if ($locked) { delete_option(self::LOCK); } }
    }
}
IBF_VeryBoat_Final_V1::run(isset($args[0]) ? $args[0] : 'vb-status');
