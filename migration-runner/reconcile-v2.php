<?php
/** Fixed migration reconciliation. Page contents remain on the WordPress server. */
if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI) { exit; }
final class IBF_URL_Reconcile_V2 {
    const STATE = 'ibf_url_reconcile_v2_20261221';
    const LOCK = 'ibf_url_migration_runner_20261221_lock';
    private static function value($target) {
        return $target['kind'] === 'meta' ? (string) get_post_meta($target['id'], '_elementor_data', true) : (string) get_post_field('post_content', $target['id'], 'raw');
    }
    private static function url_edits($value, $aliases) {
        preg_match_all('~/(?:samboat|clickboat)-[0-9]+~', $value, $matches);
        $edits = array(); $unknown = array();
        foreach (array_unique($matches[0]) as $prefix) {
            $old = $prefix . '/';
            if (!isset($aliases[$old])) { $unknown[] = $old; continue; }
            foreach (array(array($old, $aliases[$old]), array(str_replace('/', '\\/', $old), str_replace('/', '\\/', $aliases[$old]))) as $pair) {
                if (strpos($value, $pair[0]) !== false) { $edits[$pair[0]] = array('old_content' => $pair[0], 'new_content' => $pair[1], 'replace_all' => true); }
            }
        }
        return array(array_values($edits), $unknown);
    }
    private static function scan() {
        global $wpdb;
        $pattern = '/(samboat|clickboat)-[0-9]+';
        $posts = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type='page' AND post_status='publish' AND post_content REGEXP %s", $pattern));
        $meta = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID WHERE p.post_type='page' AND p.post_status='publish' AND m.meta_key='_elementor_data' AND m.meta_value REGEXP %s", $pattern));
        return array('published_content_fields' => array_map('intval', $posts), 'published_elementor_fields' => array_map('intval', $meta));
    }
    private static function summary($state) {
        return array('status' => $state['status'], 'cursor' => $state['cursor'], 'steps' => count($state['steps']), 'verified_saves' => count($state['receipts']), 'checked_fields' => count($state['targets']), 'obsolete_fields' => $state['obsolete_fields'], 'errors' => $state['errors'], 'receipts' => $state['receipts']);
    }
    public static function run($operation) {
        if (!current_user_can('manage_options') || untrailingslashit(home_url('/')) !== 'https://ibizaboatfinder.com') { throw new RuntimeException('Wrong site or capability.'); }
        $plan = require __DIR__ . '/reconcile-plan-v2.php';
        $locked = false;
        try {
            if ($operation !== 'reconcile-status' && $operation !== 'url-scan') {
                if (!add_option(self::LOCK, array('started' => time(), 'user' => get_current_user_id()), '', false)) { throw new RuntimeException('Another migration writer is active.'); }
                $locked = true;
            }
            $state = get_option(self::STATE, null);
            $identity = hash_file('sha256', __DIR__ . '/reconcile-plan-v2.php');
            if ($state !== null && !hash_equals($identity, $state['identity'])) { throw new RuntimeException('Reconciliation plan identity changed.'); }
            if ($operation === 'reconcile-preflight') {
                if ($state !== null) { throw new RuntimeException('Preflight already exists; inspect status instead.'); }
                $original = get_option('ibf_url_migration_runner_20261221');
                if ($original['cursor'] !== 1396 || $original['verified'] !== 1084) { throw new RuntimeException('Original queue progress changed.'); }
                $state = array('identity' => $identity, 'status' => 'preflight_checked', 'cursor' => 0, 'steps' => array(), 'targets' => array(), 'obsolete_fields' => array(), 'errors' => array(), 'receipts' => array());
                foreach ($plan['targets'] as $target) {
                    if (!current_user_can('edit_post', $target['id'])) { throw new RuntimeException('Page permission changed.'); }
                    $value = self::value($target);
                    if (!hash_equals($target['before'], hash('sha256', $value))) { $state['errors'][] = array('target' => $target['target'], 'reason' => 'fresh_preimage_changed'); continue; }
                    list($edits, $unknown) = self::url_edits($value, $plan['aliases']);
                    if ($unknown) { $state['errors'][] = array('target' => $target['target'], 'unknown_public_paths' => $unknown); continue; }
                    foreach ($target['revision_edits'] as $edit) { if (strpos($value, $edit['old_content']) !== false) { $edits[] = $edit; } }
                    if (!$edits) { $state['obsolete_fields'][] = $target['target']; }
                    foreach (array_chunk($edits, 50) as $chunk) {
                        $before = hash('sha256', $value);
                        foreach ($chunk as $edit) { $value = str_replace($edit['old_content'], $edit['new_content'], $value); }
                        if ($target['kind'] === 'meta') { json_decode($value, true); if (json_last_error() !== JSON_ERROR_NONE) { throw new RuntimeException('Proposed Elementor JSON is invalid.'); } }
                        $body = array('target_type' => $target['kind'], 'post_id' => $target['id'], 'edits' => $chunk);
                        if ($target['kind'] === 'meta') { $body['meta_key'] = '_elementor_data'; } else { $body['field'] = 'post_content'; }
                        $state['steps'][] = array('id' => $target['id'], 'kind' => $target['kind'], 'target' => $target['target'], 'before' => $before, 'after' => hash('sha256', $value), 'body' => $body);
                    }
                    $target['after'] = hash('sha256', $value); $state['targets'][] = $target;
                }
                if ($state['errors']) { $state['status'] = 'preflight_requires_review'; }
                add_option(self::STATE, $state, '', false);
            } elseif ($operation === 'reconcile-apply') {
                if (!$state || $state['errors']) { throw new RuntimeException('A clean reconciliation preflight is required.'); }
                $start = microtime(true); $count = 0; $state['status'] = 'running';
                while ($state['cursor'] < count($state['steps']) && $count < 12 && microtime(true) - $start < 18) {
                    $step = $state['steps'][$state['cursor']];
                    if (!current_user_can('edit_post', $step['id'])) { throw new RuntimeException('Page permission changed.'); }
                    $live = hash('sha256', self::value($step));
                    if (hash_equals($step['after'], $live)) { $result = 'already_applied_verified'; }
                    else {
                        if (!hash_equals($step['before'], $live)) { throw new RuntimeException('Intervening content change at ' . $step['target']); }
                        $request = new WP_REST_Request('POST', '/wpvibe/v1/content/edit');
                        $request->set_header('Content-Type', 'application/json'); $request->set_body(wp_json_encode($step['body']));
                        $response = rest_do_request($request);
                        if (is_wp_error($response) || $response->get_status() >= 400) { throw new RuntimeException('Owning save rejected reconciliation at ' . $step['target']); }
                        if (!hash_equals($step['after'], hash('sha256', self::value($step)))) { throw new RuntimeException('Saved result differs at ' . $step['target']); }
                        $result = 'owning_route_applied_verified';
                    }
                    $state['receipts'][] = array('target' => $step['target'], 'before' => $step['before'], 'after' => $step['after'], 'result' => $result, 'verified_on' => gmdate('c'));
                    $state['cursor']++; $count++; update_option(self::STATE, $state, false);
                }
                if ($state['cursor'] === count($state['steps'])) {
                    foreach ($state['targets'] as $target) { if (!hash_equals($target['after'], hash('sha256', self::value($target)))) { throw new RuntimeException('Final field changed at ' . $target['target']); } }
                    $scan = self::scan();
                    if ($scan['published_content_fields'] || $scan['published_elementor_fields']) { throw new RuntimeException('Published numbered paths remain: ' . wp_json_encode($scan)); }
                    $state['status'] = 'reconciled_pending_final_checks';
                    $root = get_option('ibf_master_inventory_v2');
                    if ((int) $root['url_migration']['page_patch_calls_remaining'] !== 312 || (int) $root['url_migration']['page_patch_calls_completed'] !== 1322) { throw new RuntimeException('Root migration progress changed.'); }
                    $root['url_migration']['page_patch_calls_remaining'] = 0;
                    $root['url_migration']['page_patch_calls_completed'] = 1634;
                    $root['url_migration']['reconciliation'] = array('original_deferred_calls_resolved' => 312, 'fresh_fields_checked' => count($state['targets']), 'native_saves_verified' => count($state['receipts']), 'obsolete_fields' => $state['obsolete_fields'], 'verified_on' => gmdate('c'));
                    $root['url_migration']['blocker'] = 'URL replacements reconciled; final native, editorial, rendered and sitemap verification pending.';
                    update_option('ibf_master_inventory_v2', $root, false);
                }
                update_option(self::STATE, $state, false);
            } elseif ($operation === 'url-scan') {
                echo wp_json_encode(array('success' => true, 'data' => self::scan())) . PHP_EOL; return;
            } elseif ($operation !== 'reconcile-status') { throw new RuntimeException('Unsupported reconciliation operation.'); }
            echo wp_json_encode(array('success' => true, 'data' => $state ? self::summary($state) : array('status' => 'not_preflighted'))) . PHP_EOL;
        } finally { if ($locked) { delete_option(self::LOCK); } }
    }
}
IBF_URL_Reconcile_V2::run(isset($args[0]) ? $args[0] : 'reconcile-status');
