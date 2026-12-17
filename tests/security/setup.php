<?php
require '/wordpress/wp-load.php';

$author = wp_insert_user(['user_login' => 'author', 'user_pass' => wp_generate_password(), 'user_email' => 'author@example.test', 'role' => 'author']);
$contributor = wp_insert_user(['user_login' => 'contributor', 'user_pass' => wp_generate_password(), 'user_email' => 'contributor@example.test', 'role' => 'contributor']);
add_role('pcss_themer', 'Themer', ['read' => true, 'edit_theme_options' => true]);
$themer = wp_insert_user(['user_login' => 'themer', 'user_pass' => wp_generate_password(), 'user_email' => 'themer@example.test', 'role' => 'pcss_themer']);

function pcss_test_rest($user_id, $route, $params)
{
	wp_set_current_user($user_id);
	$request = new WP_REST_Request('POST', $route);
	$request->set_body_params($params);
	return rest_do_request($request);
}

function pcss_test_post($user_id, $slug, $content, $status = 'publish')
{
	return pcss_test_rest($user_id, '/wp/v2/posts', ['title' => $slug, 'slug' => $slug, 'content' => $content, 'status' => $status]);
}

// No render during setup, so a render error fails a test, not the boot.
function pcss_test_admin_post($slug, $content)
{
	wp_set_current_user(1);
	return wp_insert_post(wp_slash(['post_title' => $slug, 'post_name' => $slug, 'post_content' => $content, 'post_status' => 'publish']));
}

function pcss_test_block($attrs, $text)
{
	return "<!-- wp:paragraph $attrs --><p>$text</p><!-- /wp:paragraph -->";
}

$xss = wp_json_encode('</style><script>window.pcssXss = true</script>', JSON_HEX_TAG);
$xss_upper = wp_json_encode('</STYLE><script>window.pcssXssUpper = true</script>', JSON_HEX_TAG);
$kses_trick = '<!-- wp:paragraph {"pcssAdditionalCssCompiled":' . $xss . ',"pcssClassId":"a>b"} <x> --><p>KSES trick</p><!-- /wp:paragraph -->';

pcss_test_post($author, 'author-css', pcss_test_block('{"pcssAdditionalCss":"body{background:red}","pcssAdditionalCssCompiled":"body{background:red}","pcssClassId":"pcss-author"}', 'Author CSS'));
pcss_test_post($author, 'author-nested', '<!-- wp:group --><div class="wp-block-group">' . pcss_test_block('{"pcssAdditionalCssCompiled":"body{background:red}","pcssClassId":"pcss-nested"}', 'Nested') . '</div><!-- /wp:group -->');
pcss_test_post($author, 'author-escaped-key', pcss_test_block('{"\\u0070cssAdditionalCssCompiled":"body{background:red}","pcssClassId":"pcss-escaped"}', 'Escaped key'));
pcss_test_post($author, 'author-kses-trick', $kses_trick);
pcss_test_post($contributor, 'contributor-kses-trick', $kses_trick, 'pending');

$late_block = function ($content) {
	return str_replace('[pcss-late]', wp_slash(pcss_test_block('{"pcssAdditionalCssCompiled":"body{background:red}","pcssClassId":"pcss-late"}', 'Late')), $content);
};
add_filter('content_save_pre', $late_block, PHP_INT_MAX);
pcss_test_post($author, 'author-late-filter', '[pcss-late]');
remove_filter('content_save_pre', $late_block, PHP_INT_MAX);

pcss_test_rest($themer, '/wp/v2/widgets', [
	'id_base' => 'block',
	'sidebar' => 'wp_inactive_widgets',
	'instance' => ['raw' => ['content' => pcss_test_block('{"pcssAdditionalCssCompiled":"body{background:red}","pcssClassId":"pcss-widget"}', 'Themer widget')]],
]);

pcss_test_admin_post('admin-css', pcss_test_block('{"pcssAdditionalCssCompiled":"@media (width<=600px){.pcss-admin{color:red}}","pcssClassId":"pcss-admin"}', 'Admin CSS') . pcss_test_block('{"pcssAdditionalCssCompiled":".pcss-日本{color:blue}","pcssClassId":"pcss-日本"}', 'Unicode ID'));
pcss_test_admin_post('legacy-xss', pcss_test_block('{"pcssAdditionalCssCompiled":' . $xss . ',"pcssClassId":"pcss-legacy"}', 'Legacy') . pcss_test_block('{"pcssAdditionalCssCompiled":' . $xss_upper . ',"pcssClassId":"pcss-legacy-upper"}', 'Legacy upper'));
pcss_test_admin_post('invalid-attrs', pcss_test_block('{"pcssAdditionalCssCompiled":".x{color:red}","pcssClassId":"x y"}', 'Space in ID') . pcss_test_block('{"pcssAdditionalCssCompiled":["body{background:red}"],"pcssClassId":"pcss-array"}', 'Array CSS'));

wp_set_current_user(0);
