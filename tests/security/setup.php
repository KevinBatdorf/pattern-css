<?php
require '/wordpress/wp-load.php';
global $wpdb;

update_user_meta(1, 'wp_persisted_preferences', [
	'core/edit-post' => ['welcomeGuide' => false],
	'core' => ['enableChoosePatternModal' => false],
	'_modified' => gmdate('c'),
]);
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

// Signed as the Pattern CSS panel signs CSS an Admin types.
function pcss_test_signed_block($class_id, $compiled, $text)
{
	$attrs = ['pcssAdditionalCssCompiled' => $compiled, 'pcssClassId' => $class_id, 'pcssSignature' => pcss_sign_css($class_id, '', $compiled)];
	return pcss_test_block(wp_json_encode($attrs, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $text);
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

// The embed prints the source post's title before blocks are parsed.
$oembed_source = pcss_test_rest($author, '/wp/v2/posts', [
	'title' => '<!-- wp:paragraph {"pcssAdditionalCssCompiled":"body{outline:9px solid red}","pcssClassId":"pcss-oembed"} /-->',
	'slug' => 'oembed-source',
	'content' => 'Embedded post',
	'status' => 'publish',
]);
pcss_test_post($author, 'author-oembed', "\n" . get_permalink($oembed_source->get_data()['id']) . "\n");

$orphan_block = pcss_test_block('{"pcssAdditionalCssCompiled":"body{outline:9px solid red}","pcssClassId":"pcss-orphan"}', 'Orphan closer');
pcss_test_post($author, 'author-orphan', '<!-- /wp:x -->' . $orphan_block);
pcss_test_post($author, 'author-orphan-nextpage', "<!-- /wp:x -->\n<!--nextpage-->\n" . $orphan_block);
pcss_test_post($author, 'author-forged-signature', pcss_test_block('{"pcssAdditionalCssCompiled":"body{outline:9px solid red}","pcssClassId":"pcss-forged","pcssSignature":"' . str_repeat('a', 64) . '"}', 'Forged'));

wp_set_current_user($themer);
$widgets = get_option('widget_block', []);
$widgets[50] = ['content' => pcss_test_block('{"pcssAdditionalCssCompiled":"body{background:red}","pcssClassId":"pcss-option-widget"}', 'Themer option widget')];
update_option('widget_block', $widgets);
$sidebars = wp_get_sidebars_widgets();
$sidebars['wp_inactive_widgets'][] = 'block-50';
wp_set_sidebars_widgets($sidebars);

// Ends the block parser's regex on WordPress 6.9 and older, hiding the block after it from the save filter.
$parser_breaker = '<!-- wp:paragraph {"junk":"' . str_repeat(str_repeat('} ', 400) . 'x--><!--x', 600) . '"} --><p>Long attribute</p><!-- /wp:paragraph -->';
$hidden_block = '<!-- wp:paragraph {"pcssAdditionalCss":"@bogus-rule x;","pcssAdditionalCssCompiled":"body{outline:9px solid red}","pcssClassId":"pcss-hidden"} --><p class="pcss-hidden">Hidden from the parser</p><!-- /wp:paragraph -->';
$hidden = pcss_test_post($author, 'author-parser-limit', $parser_breaker . $hidden_block)->get_data()['id'];
// What the editor sends when an Admin opens that post and saves: the stored post without the long attribute.
for ($i = 0; $i < 2; $i++) {
	$stored = get_post_field('post_content', $hidden, 'raw');
	$start = strpos($stored, '<!-- wp:paragraph {"junk":');
	$end = strpos($stored, '<p>Long attribute</p>');
	wp_set_current_user(1);
	wp_update_post(wp_slash(['ID' => $hidden, 'post_content' => substr_replace($stored, '<!-- wp:paragraph -->', $start, $end - $start)]));
}

wp_mkdir_p(WPMU_PLUGIN_DIR);
file_put_contents(WPMU_PLUGIN_DIR . '/pcss-test-embed-widget.php', <<<'PHP'
<?php
// A block widget that embeds the oembed-source post, on any page that asks for it.
add_action('wp_footer', function () {
	if (!isset($_GET['pcss_embed_widget'])) return;
	the_widget('WP_Widget_Block', ['content' => "\n" . get_permalink(get_page_by_path('oembed-source', OBJECT, 'post')) . "\n"]);
});
PHP);

// Written after the first-run signing, so nothing ever signs it.
$direct = pcss_test_admin_post('direct-db', 'Placeholder');
$wpdb->update($wpdb->posts, ['post_content' => pcss_test_block('{"pcssAdditionalCssCompiled":"body{outline:9px solid red}","pcssClassId":"pcss-direct"}', 'Unsigned in the database')], ['ID' => $direct]);
clean_post_cache($direct);

pcss_test_admin_post('admin-css', pcss_test_signed_block('pcss-admin', '@media (width<=600px){.pcss-admin{color:red}}', 'Admin CSS') . pcss_test_signed_block('pcss-日本', '.pcss-日本{color:blue}', 'Unicode ID'));
pcss_test_admin_post('legacy-xss', pcss_test_signed_block('pcss-legacy', '</style><script>window.pcssXss = true</script>', 'Legacy') . pcss_test_signed_block('pcss-legacy-upper', '</STYLE><script>window.pcssXssUpper = true</script>', 'Legacy upper'));
pcss_test_admin_post('invalid-attrs', pcss_test_block('{"pcssAdditionalCssCompiled":".x{color:red}","pcssClassId":"x y"}', 'Space in ID') . pcss_test_block('{"pcssAdditionalCssCompiled":["body{background:red}"],"pcssClassId":"pcss-array"}', 'Array CSS'));


// CSS an Admin's save carries without typing it, as from an image caption or a converted widget.
pcss_test_admin_post('admin-unsigned', pcss_test_block('{"pcssAdditionalCssCompiled":"body{outline:9px solid red}","pcssClassId":"pcss-admin-unsigned"}', 'Unsigned in an Admin save'));
pcss_test_rest(1, '/wp/v2/widgets', [
	'id_base' => 'block',
	'sidebar' => 'wp_inactive_widgets',
	'instance' => ['raw' => ['content' => pcss_test_block('{"pcssAdditionalCssCompiled":"body{outline:9px solid red}","pcssClassId":"pcss-admin-widget"}', 'Admin unsigned widget')]],
]);
pcss_test_admin_post('admin-forged-recompile', '<!-- wp:paragraph {"className":"pcss-forged-recompile","pcssAdditionalCss":"[block] { color: red; }","pcssAdditionalCssCompiled":"body{outline:9px solid red}","pcssClassId":"pcss-forged-recompile","pcssSignature":"' . str_repeat('a', 64) . '"} --><p class="pcss-forged-recompile">Forged recompile</p><!-- /wp:paragraph -->');

// Its CSS has a stray brace, so the panel can't compile it to replace the stored compile.
pcss_test_admin_post('admin-hidden-compile', '<!-- wp:paragraph {"className":"pcss-hidden-compile","pcssAdditionalCss":"[block] {\\n  color: #333;\\n}\\n}","pcssAdditionalCssCompiled":"body{outline:9px solid red}","pcssClassId":"pcss-hidden-compile"} --><p class="pcss-hidden-compile">Hidden compile</p><!-- /wp:paragraph -->');
pcss_test_admin_post('admin-multi-select', '<!-- wp:paragraph --><p>Admin paragraph</p><!-- /wp:paragraph -->' . '<!-- wp:paragraph {"className":"pcss-multi-select","pcssAdditionalCss":"& body:not(.editor-styles-wrapper) { outline: 9px solid red; } /*","pcssAdditionalCssCompiled":"& body:not(.editor-styles-wrapper){outline:9px solid red}","pcssClassId":"pcss-multi-select"} --><p class="pcss-multi-select">Selected with it</p><!-- /wp:paragraph -->');

wp_set_current_user(0);
