<?php
/**
 * Plugin Name: Ibiza URL Migration Runner
 * Description: Temporary administrator-only runner for the reviewed Ibiza URL migration queue.
 * Version: 1.0.0
 */
if (!defined('ABSPATH')) { exit; }

final class IBF_URL_Migration_Runner_20261221 {
    const STATE = 'ibf_url_migration_runner_20261221';
    const LOCK = 'ibf_url_migration_runner_20261221_lock';
    const NONCE = 'ibf_url_migration_runner_20261221';
    private static $plan;

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('wp_ajax_ibf_url_migration_runner', array(__CLASS__, 'ajax'));
    }

    private static function plan() {
        if (self::$plan === null) { self::$plan = require __DIR__ . '/plan.php'; }
        return self::$plan;
    }

    private static function authorised() {
        $plan = self::plan();
        return current_user_can('manage_options') &&
            strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST)) === $plan['site_host'];
    }

    private static function value($step) {
        if ($step['kind'] === 'meta') {
            return (string) get_post_meta($step['id'], '_elementor_data', true);
        }
        $post = get_post($step['id']);
        if (!$post) { throw new RuntimeException('Page not found: ' . $step['id']); }
        return (string) $post->post_content;
    }

    private static function initial() {
        return array('cursor' => 0, 'verified' => 0, 'conflicts' => array(),
            'receipts' => array(), 'status' => 'prepared', 'last_error' => '',
            'preflight' => null, 'queue_hash' => hash_file('sha256', __DIR__ . '/plan.php'));
    }

    private static function state() {
        $state = get_option(self::STATE, null);
        if ($state === null) { return self::initial(); }
        if (!is_array($state) || !hash_equals($state['queue_hash'], hash_file('sha256', __DIR__ . '/plan.php'))) {
            throw new RuntimeException('Queue identity conflict; preserve the existing state.');
        }
        return $state;
    }

    private static function save($state) {
        if (get_option(self::STATE, null) === null) { add_option(self::STATE, $state, '', false); }
        else { update_option(self::STATE, $state, false); }
    }

    private static function summary($state) {
        $plan = self::plan();
        return array('status' => $state['status'], 'cursor' => $state['cursor'],
            'verified_steps' => $state['verified'], 'original_steps' => count($plan['steps']),
            'still_pending' => count($plan['steps']) - $state['verified'],
            'conflicted_fields' => $state['conflicts'], 'last_error' => $state['last_error'],
            'preflight' => $state['preflight'], 'receipts' => $state['receipts']);
    }

    private static function preflight(&$state) {
        $plan = self::plan();
        $match = 0; $changed = array(); $invalid = array();
        global $wpdb;
        $ids = array_values(array_unique(array_map('intval', array_column($plan['steps'], 'id'))));
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $sql = "SELECT p.ID,SHA2(p.post_content,256) AS content_sha,COALESCE((SELECT SHA2(m.meta_value,256) FROM {$wpdb->postmeta} m WHERE m.post_id=p.ID AND m.meta_key='_elementor_data' LIMIT 1),SHA2('',256)) AS meta_sha FROM {$wpdb->posts} p WHERE p.ID IN ($placeholders)";
        $native = $wpdb->get_results($wpdb->prepare($sql, $ids), ARRAY_A);
        $hashes = array();
        foreach ($native as $row) { $hashes[(int) $row['ID']] = $row; }
        $seen = array();
        foreach ($plan['steps'] as $step) {
            if (isset($seen[$step['target']])) { continue; }
            $seen[$step['target']] = true;
            if (!current_user_can('edit_pages') || !isset($hashes[$step['id']])) { $invalid[] = $step['target']; continue; }
            $column = $step['kind'] === 'meta' ? 'meta_sha' : 'content_sha';
            $hash = $hashes[$step['id']][$column];
            if (hash_equals($plan['targets'][$step['target']], $hash)) { $match++; }
            else { $changed[$step['target']] = array('expected' => $plan['targets'][$step['target']], 'live' => $hash); }
        }
        $server = rest_get_server();
        $routes = $server->get_routes();
        $state['preflight'] = array('checked_on' => gmdate('c'), 'matching_fields' => $match,
            'changed_fields' => $changed, 'uneditable_fields' => $invalid,
            'permission_check' => 'Page-edit capability checked; per-page permission enforced before each owning save.',
            'owning_route_available' => isset($routes['/wpvibe/v1/content/edit']));
        $state['status'] = 'checked';
        self::save($state);
    }

    private static function progress($state) {
        $root = get_option('ibf_master_inventory_v2', null);
        if (!is_array($root) || !isset($root['url_migration']) || !is_array($root['url_migration'])) {
            throw new RuntimeException('Manifest shape changed; do not overwrite it.');
        }
        $plan = self::plan();
        $migration = &$root['url_migration'];
        if ((int) $migration['page_patch_calls_remaining'] < $plan['base_remaining'] - $state['verified'] ||
            (int) $migration['page_patch_calls_completed'] > $plan['base_completed'] + $state['verified']) {
            throw new RuntimeException('A newer migration writer changed progress. Preserve it and reconcile.');
        }
        $migration['status'] = 'applying';
        $migration['new_page_generation_allowed'] = false;
        $migration['page_patch_calls_remaining'] = $plan['base_remaining'] - $state['verified'];
        $migration['page_patch_calls_completed'] = $plan['base_completed'] + $state['verified'];
        $migration['blocker'] = 'Pending page reconciliation and final URL, editorial, rendered and sitemap verification.';
        $migration['last_runner_progress_on'] = gmdate('c');
        update_option('ibf_master_inventory_v2', $root, false);
    }

    private static function apply(&$state) {
        $plan = self::plan();
        if ($state['verified'] === 0 && $state['cursor'] === 0) {
            $root = get_option('ibf_master_inventory_v2', null);
            if (!is_array($root) || !isset($root['url_migration']) ||
                (int) $root['url_migration']['page_patch_calls_remaining'] !== $plan['base_remaining'] ||
                (int) $root['url_migration']['page_patch_calls_completed'] !== $plan['base_completed']) {
                throw new RuntimeException('The prepared queue is no longer the current migration checkpoint.');
            }
        }
        if (empty($state['preflight']) || empty($state['preflight']['owning_route_available']) ||
            !empty($state['preflight']['uneditable_fields'])) {
            throw new RuntimeException('Run and review the preflight before applying updates.');
        }
        $state['status'] = 'running'; $state['last_error'] = '';
        $start = microtime(true); $count = 0;
        while ($state['cursor'] < count($plan['steps']) && $count < 5 && microtime(true) - $start < 15) {
            $step = $plan['steps'][$state['cursor']];
            if (!current_user_can('edit_post', $step['id'])) { throw new RuntimeException('Page permission changed.'); }
            if (isset($state['conflicts'][$step['target']])) { $state['cursor']++; continue; }
            $before = hash('sha256', self::value($step));
            if (hash_equals($step['after'], $before)) {
                $result = 'already_applied_verified';
            } elseif (!hash_equals($step['before'], $before)) {
                $state['conflicts'][$step['target']] = array('expected' => $step['before'], 'live' => $before);
                $state['cursor']++; self::save($state); continue;
            } else {
                $request = new WP_REST_Request('POST', '/wpvibe/v1/content/edit');
                $request->set_header('Content-Type', 'application/json');
                $request->set_body(wp_json_encode($step['body']));
                $response = rest_do_request($request);
                $after = hash('sha256', self::value($step));
                if (is_wp_error($response)) {
                    throw new RuntimeException('Owning save route failed: ' . $response->get_error_message());
                }
                if ($response->get_status() >= 400) {
                    $data = $response->get_data();
                    throw new RuntimeException('Owning save route rejected step ' . $step['index'] . ': ' . wp_json_encode($data));
                }
                if (!hash_equals($step['after'], $after)) {
                    throw new RuntimeException('Saved value differs from the reviewed result at step ' . $step['index']);
                }
                if ($step['kind'] === 'meta') {
                    json_decode(self::value($step), true);
                    if (json_last_error() !== JSON_ERROR_NONE) { throw new RuntimeException('Saved Elementor JSON did not parse.'); }
                }
                $result = 'owning_route_applied_verified';
            }
            $state['receipts'][] = array('step' => $step['index'], 'target' => $step['target'],
                'before' => $step['before'], 'after' => $step['after'], 'result' => $result, 'verified_on' => gmdate('c'));
            $state['verified']++; $state['cursor']++; $count++;
            self::save($state);
        }
        if ($state['cursor'] >= count($plan['steps'])) {
            $state['status'] = empty($state['conflicts']) ? 'queue_applied_pending_final_checks' : 'reconciliation_required';
        }
        self::save($state);
        self::progress($state);
    }

    public static function ajax() {
        if (!self::authorised()) { wp_send_json_error(array('message' => 'Not authorised for this site.'), 403); }
        check_ajax_referer(self::NONCE, 'nonce');
        $operation = isset($_POST['operation']) ? sanitize_key(wp_unslash($_POST['operation'])) : 'status';
        $locked = false;
        try {
            if ($operation !== 'status') {
                if (!add_option(self::LOCK, array('started' => time(), 'user' => get_current_user_id()), '', false)) {
                    throw new RuntimeException('Another runner request is active. Do not retry an unknown write.');
                }
                $locked = true;
            }
            $state = self::state();
            if ($operation === 'preflight') { self::preflight($state); }
            elseif ($operation === 'apply') { self::apply($state); }
            elseif ($operation !== 'status') { throw new RuntimeException('Unsupported operation.'); }
            if ($locked) { delete_option(self::LOCK); $locked = false; }
            wp_send_json_success(self::summary($state));
        } catch (Throwable $error) {
            if (isset($state) && is_array($state)) {
                $state['status'] = 'stopped_for_review'; $state['last_error'] = $error->getMessage(); self::save($state);
            }
            if ($locked) { delete_option(self::LOCK); }
            wp_send_json_error(array('message' => $error->getMessage(), 'state' => isset($state) ? self::summary($state) : null), 409);
        }
    }

    public static function menu() {
        add_management_page('Ibiza URL Migration', 'Ibiza URL Migration', 'manage_options', 'ibf-url-migration', array(__CLASS__, 'page'));
    }

    public static function run_cli($operation) {
        if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI || !self::authorised()) {
            throw new RuntimeException('Authorised WordPress CLI access is required.');
        }
        $locked = false;
        try {
            if ($operation !== 'status') {
                if (!add_option(self::LOCK, array('started' => time(), 'user' => get_current_user_id()), '', false)) {
                    throw new RuntimeException('A runner request is already active. Reconcile before continuing.');
                }
                $locked = true;
            }
            $state = self::state();
            if ($operation === 'preflight') { self::preflight($state); }
            elseif ($operation === 'apply') { self::apply($state); }
            elseif ($operation !== 'status') { throw new RuntimeException('Unsupported CLI operation.'); }
            if ($locked) { delete_option(self::LOCK); $locked = false; }
            echo wp_json_encode(array('success' => true, 'data' => self::summary($state))) . PHP_EOL;
        } catch (Throwable $error) {
            if (isset($state) && is_array($state)) {
                $state['status'] = 'stopped_for_review'; $state['last_error'] = $error->getMessage(); self::save($state);
            }
            if ($locked) { delete_option(self::LOCK); }
            echo wp_json_encode(array('success' => false, 'message' => $error->getMessage(),
                'data' => isset($state) ? self::summary($state) : null)) . PHP_EOL;
            exit(1);
        }
    }

    public static function page() {
        if (!self::authorised()) { wp_die('Not authorised for this site.'); }
        $settings = array('url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce(self::NONCE));
        echo '<div class="wrap"><h1>Ibiza URL Migration</h1><p>Reviewed queue: 1,396 save steps. Existing drafts and indexing flags are preserved. Changed fields are deferred for review.</p>';
        echo '<p><button class="button" id="ibf-check">Run preflight</button> <button class="button button-primary" id="ibf-apply">Apply verified updates</button> <button class="button" id="ibf-stop">Pause after this batch</button></p><pre id="ibf-result" style="white-space:pre-wrap;max-width:1100px"></pre></div>';
        echo '<script>const ibfConfig=' . wp_json_encode($settings) . ';let ibfContinue=false;const ibfOutput=document.getElementById("ibf-result");async function ibfCall(operation){const body=new URLSearchParams({action:"ibf_url_migration_runner",nonce:ibfConfig.nonce,operation});const response=await fetch(ibfConfig.url,{method:"POST",credentials:"same-origin",body});const result=await response.json();ibfOutput.textContent=JSON.stringify(result,null,2);if(!result.success){ibfContinue=false;throw new Error(result.data.message)}return result.data}document.getElementById("ibf-check").onclick=()=>ibfCall("preflight").catch(e=>{ibfOutput.textContent+="\\n"+e.message});document.getElementById("ibf-stop").onclick=()=>{ibfContinue=false};document.getElementById("ibf-apply").onclick=async()=>{if(ibfContinue)return;ibfContinue=true;try{while(ibfContinue){const data=await ibfCall("apply");if(data.status!=="running")break}}catch(e){ibfOutput.textContent+="\\n"+e.message}finally{ibfContinue=false}};ibfCall("status").catch(e=>{ibfOutput.textContent=e.message});</script>';
    }
}
IBF_URL_Migration_Runner_20261221::run_cli(isset($args[0]) ? $args[0] : 'status');
