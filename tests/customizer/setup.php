<?php
require '/wordpress/wp-load.php';
require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';

// Signed as the Pattern CSS panel signs CSS an Admin types.
function pcss_test_block($class_id, $text = null)
{
	$compiled = ".$class_id{color:red}";
	$attrs = wp_json_encode(['pcssAdditionalCssCompiled' => $compiled, 'pcssClassId' => $class_id, 'pcssSignature' => pcss_sign_css($class_id, '', $compiled)]);
	return "<!-- wp:paragraph $attrs --><p class=\"$class_id\">" . ($text ?? $class_id) . '</p><!-- /wp:paragraph -->';
}

// Opens the Customizer as $user_id: the latest unpublished changeset loads for everyone.
function pcss_test_customizer($user_id)
{
	wp_set_current_user($user_id);
	$GLOBALS['wp_customize'] = new WP_Customize_Manager(['changeset_uuid' => false, 'branching' => false, 'settings_previewed' => false]);
	$GLOBALS['wp_customize']->establish_loaded_changeset();
	$GLOBALS['wp_customize']->setup_theme();
	$GLOBALS['wp_customize']->wp_loaded();
	return $GLOBALS['wp_customize'];
}

function pcss_test_save_widget($user_id, $widget_id, $content, $status)
{
	$result = pcss_test_customizer($user_id)->save_changeset_post([
		'status' => $status,
		'data' => $widget_id ? ['widget_block[' . substr($widget_id, strlen('block-')) . ']' => ['value' => ['raw_instance' => ['content' => $content]]]] : [],
	]);
	if (is_wp_error($result)) throw new Exception($result->get_error_message());
}

// Each step is its own request, as when people save in the Customizer at different times.
$ids = get_option('pcss_test_widgets');
$themer = get_user_by('login', 'themer');

if ($pcss_step === 'theme') {
	add_role('pcss_themer', 'Themer', ['read' => true, 'edit_theme_options' => true]);
	wp_insert_user(['user_login' => 'themer', 'user_pass' => wp_generate_password(), 'user_email' => 'themer@example.test', 'role' => 'pcss_themer']);
	$theme_dir = WP_CONTENT_DIR . '/themes/pcss-classic';
	wp_mkdir_p($theme_dir);
	file_put_contents("$theme_dir/style.css", "/*\nTheme Name: PCSS Classic\n*/\n");
	file_put_contents("$theme_dir/functions.php", "<?php\nadd_action('widgets_init', function () { register_sidebar(['id' => 'pcss-sidebar', 'name' => 'PCSS sidebar']); });\n");
	file_put_contents("$theme_dir/index.php", "<!doctype html><html><head><meta charset=\"utf-8\"><?php wp_head(); ?></head><body>\n<?php dynamic_sidebar('pcss-sidebar'); wp_footer(); ?></body></html>\n");
	switch_theme('pcss-classic');
}

if ($pcss_step === 'widgets') {
	$create = function ($user_id, $content) {
		wp_set_current_user($user_id);
		$request = new WP_REST_Request('POST', '/wp/v2/widgets');
		$request->set_body_params(['id_base' => 'block', 'sidebar' => 'pcss-sidebar', 'instance' => ['raw' => ['content' => $content]]]);
		return rest_do_request($request)->get_data()['id'];
	};
	update_option('pcss_test_widgets', [
		'admin' => $create(1, '<!-- wp:paragraph --><p>Admin widget</p><!-- /wp:paragraph -->'),
		'themer' => $create($themer->ID, '<!-- wp:paragraph --><p>Themer widget</p><!-- /wp:paragraph -->'),
	]);
}

// Newlines in the block comment keep its JSON-escaped copy in the changeset from parsing as a block.
if ($pcss_step === 'themer-draft') {
	$attrs = wp_json_encode(['pcssAdditionalCssCompiled' => 'body{outline:9px solid red}', 'pcssClassId' => 'pcss-themer'], JSON_UNESCAPED_SLASHES);
	pcss_test_save_widget($themer->ID, $ids['themer'], "<!--\nwp:paragraph\n$attrs\n-->\n<p>Themer draft</p>\n<!--\n/wp:paragraph\n-->", 'draft');
}

if ($pcss_step === 'admin-publish') {
	pcss_test_save_widget(1, $ids['admin'], pcss_test_block('pcss-admin', 'Admin published'), 'publish');
}

if ($pcss_step === 'admin-draft') {
	pcss_test_save_widget(1, $ids['admin'], pcss_test_block('pcss-admin', 'Admin published') . '<!-- wp:heading {"level":3,"textAlign":"center"} --><h3 class="wp-block-heading has-text-align-center">Admin heading</h3><!-- /wp:heading -->' . pcss_test_block('pcss-admin-draft', 'Admin draft'), 'draft');
}

if ($pcss_step === 'themer-publish-draft') {
	pcss_test_save_widget($themer->ID, null, '', 'publish');
}

wp_set_current_user(0);
