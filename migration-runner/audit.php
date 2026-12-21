<?php
/** Fixed, read-only native evidence export for the authorised Ibiza migration. */
if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI) { exit; }
if (!current_user_can('manage_options') || untrailingslashit(home_url('/')) !== 'https://ibizaboatfinder.com') {
    throw new RuntimeException('Authorised access to the approved site is required.');
}
global $wpdb;
$output = __DIR__ . '/audit-native.jsonl.gz';
$stream = gzopen($output . '.writing', 'wb6');
if (!$stream) { throw new RuntimeException('Cannot create private evidence export.'); }
chmod($output . '.writing', 0600);
$emit = static function ($row) use ($stream) {
    $json = wp_json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || gzwrite($stream, $json . "\n") === false) { throw new RuntimeException('Evidence encoding failed.'); }
};
$emit(array('type' => 'header', 'site' => home_url('/'), 'captured_on' => gmdate('c')));
$ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type='page' AND post_status NOT IN ('trash','auto-draft') ORDER BY ID");
$keys = array('_elementor_data', 'ibf_seo_title', 'ibf_seo_description', '_idc_editorial_indexable', '_elementor_edit_mode');
foreach ($ids as $id) {
    $post = $wpdb->get_row($wpdb->prepare("SELECT ID,post_title,post_name,post_status,post_content,post_modified_gmt FROM {$wpdb->posts} WHERE ID=%d", $id), ARRAY_A);
    $placeholders = implode(',', array_fill(0, count($keys), '%s'));
    $rows = $wpdb->get_results($wpdb->prepare("SELECT meta_id,meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN ($placeholders) ORDER BY meta_id", array_merge(array((int) $id), $keys)), ARRAY_A);
    $post['metadata_rows'] = $rows;
    $emit(array('type' => 'page', 'data' => $post));
}
$names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name=%s ORDER BY option_name", $wpdb->esc_like('ibf_master_') . '%', $wpdb->esc_like('idc_rental_catalogue_cb_') . '%', 'ibf_url_migration_runner_20261221'));
foreach ($names as $name) { $emit(array('type' => 'option', 'name' => $name, 'value' => get_option($name))); }
$redirects = $wpdb->get_results("SELECT id,url,match_url,match_type,action_type,action_code,action_data,status,regex,group_id,match_data FROM {$wpdb->prefix}redirection_items ORDER BY id", ARRAY_A);
if ($wpdb->last_error) { throw new RuntimeException('Redirect evidence query failed: ' . $wpdb->last_error); }
foreach ($redirects as $row) { $emit(array('type' => 'redirect', 'data' => $row)); }
gzclose($stream);
rename($output . '.writing', $output);
chmod($output, 0600);
echo wp_json_encode(array('success' => true, 'pages' => count($ids), 'options' => count($names), 'redirects' => count($redirects), 'sha256' => hash_file('sha256', $output))) . PHP_EOL;
