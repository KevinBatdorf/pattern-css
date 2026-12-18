<?php
require '/wordpress/wp-load.php';
global $wpdb;

update_user_meta(1, 'wp_persisted_preferences', [
	'core/edit-post' => ['welcomeGuide' => false],
	'core/edit-site' => ['welcomeGuide' => false],
	'core' => ['enableChoosePatternModal' => false],
	'_modified' => gmdate('c'),
]);
$author = wp_insert_user(['user_login' => 'author', 'user_pass' => wp_generate_password(), 'user_email' => 'author@example.test', 'role' => 'author']);

function pcss_test_block($class_id, $text)
{
	return '<!-- wp:paragraph {"pcssAdditionalCssCompiled":".' . $class_id . '{color:red}","pcssClassId":"' . $class_id . '"} --><p>' . $text . '</p><!-- /wp:paragraph -->';
}

function pcss_test_admin_post($slug, $content, $type = 'post')
{
	wp_set_current_user(1);
	return wp_insert_post(wp_slash(['post_title' => $slug, 'post_name' => $slug, 'post_content' => $content, 'post_status' => 'publish', 'post_type' => $type]));
}

// Content saved before signing existed: no signature, written straight to the database.
function pcss_test_write_unsigned($post_id, $content)
{
	global $wpdb;
	$wpdb->update($wpdb->posts, ['post_content' => $content], ['ID' => $post_id]);
	clean_post_cache($post_id);
}

$theme_dir = WP_CONTENT_DIR . '/themes/pcss-child';
foreach (['patterns', 'parts', 'templates'] as $sub_dir) wp_mkdir_p("$theme_dir/$sub_dir");
file_put_contents("$theme_dir/style.css", "/*\nTheme Name: PCSS Child\nTemplate: " . get_template() . "\n*/\n");
file_put_contents("$theme_dir/templates/page-file-template.html", '<!-- wp:post-title {"level":1} /-->' . pcss_test_block('pcss-file-template', 'From the template file') . '<!-- wp:post-content /-->');
file_put_contents("$theme_dir/templates/page-customized.html", '<!-- wp:post-title {"level":1} /-->' . pcss_test_block('pcss-customized', 'From the customized template') . '<!-- wp:post-content /-->');
file_put_contents("$theme_dir/parts/file-part.html", pcss_test_block('pcss-file-part', 'From the template part file'));
file_put_contents("$theme_dir/patterns/file-pattern.php", "<?php\n/**\n * Title: File pattern\n * Slug: pcss-child/file-pattern\n * Inserter: no\n */\n?>\n" . pcss_test_block('pcss-file-pattern', 'From the pattern file'));
// Differs from the editor's compile of its CSS, so the editor recompiles it on insert.
file_put_contents("$theme_dir/patterns/drift-pattern.php", "<?php\n/**\n * Title: Drift pattern\n * Slug: pcss-child/drift-pattern\n */\n?>\n" . '<!-- wp:paragraph {"className":"pcss-drift-pattern","pcssAdditionalCss":"[block] { color: red; }","pcssAdditionalCssCompiled":".pcss-drift-pattern{color:red;}","pcssClassId":"pcss-drift-pattern"} --><p class="pcss-drift-pattern">From the drift pattern</p><!-- /wp:paragraph -->');
switch_theme('pcss-child');
_register_theme_block_patterns();

// Stands in for a pattern from the online pattern directory, which anyone can submit.
wp_mkdir_p(WPMU_PLUGIN_DIR);
file_put_contents(WPMU_PLUGIN_DIR . '/pcss-test-directory-pattern.php', '<?php
$pcss_register = function () {
	register_block_pattern("pcss-test/directory", ["title" => "Directory pattern", "source" => "pattern-directory/core", "content" => ' . var_export(pcss_test_block('pcss-directory', 'From the pattern directory'), true) . ']);
};
did_action("init") ? $pcss_register() : add_action("init", $pcss_register);
');
require WPMU_PLUGIN_DIR . '/pcss-test-directory-pattern.php';

pcss_test_admin_post('file-template', 'Page content', 'page');
pcss_test_admin_post('customized', 'Page content', 'page');
wp_set_current_user($author);
wp_insert_post(wp_slash([
	'post_title' => 'author-file-refs',
	'post_name' => 'author-file-refs',
	'post_status' => 'publish',
	'post_content' => '<!-- wp:pattern {"slug":"pcss-child/file-pattern"} /--><!-- wp:template-part {"slug":"file-part","theme":"pcss-child"} /-->',
]));

// The markup the editor itself saves, so the block opens without a validation warning.
wp_set_current_user($author);
wp_insert_post(wp_slash(['post_title' => 'author-pattern-copy', 'post_name' => 'author-pattern-copy', 'post_status' => 'publish', 'post_content' => pcss_test_block('pcss-file-pattern', 'Copied from the pattern file')]));
wp_insert_post(wp_slash(['post_title' => 'author-directory-pattern', 'post_name' => 'author-directory-pattern', 'post_status' => 'publish', 'post_content' => pcss_test_block('pcss-directory', 'Copied from the directory') . '<!-- wp:pattern {"slug":"pcss-test/directory"} /-->']));

pcss_test_admin_post('admin-edited', '<!-- wp:paragraph {"className":"pcss-admin-edited","pcssAdditionalCss":"[block] { color: red; }","pcssAdditionalCssCompiled":".pcss-admin-edited{color:red}","pcssClassId":"pcss-admin-edited"} --><p class="pcss-admin-edited">Before the edit</p><!-- /wp:paragraph -->');

// Differs from the editor's compile of its CSS, so opening the post recompiles it.
pcss_test_admin_post('drift-signed', '<!-- wp:paragraph {"className":"pcss-drift","pcssAdditionalCss":"[block] { color: red; }","pcssAdditionalCssCompiled":".pcss-drift{color:red;}","pcssClassId":"pcss-drift"} --><p class="pcss-drift">Recompiled</p><!-- /wp:paragraph -->');

$cron_kept = pcss_test_admin_post('cron-kept', pcss_test_block('pcss-cron-kept', 'Cron kept'));
wp_set_current_user(0);
wp_update_post(['ID' => $cron_kept, 'post_title' => 'cron-kept']);

$legacy = pcss_test_admin_post('legacy-post', 'Placeholder');
pcss_test_write_unsigned($legacy, pcss_test_block('pcss-legacy-signed', 'Legacy'));

// A background update before the first-run signing reaches the post.
$legacy_cron = pcss_test_admin_post('legacy-cron', 'Placeholder');
pcss_test_write_unsigned($legacy_cron, pcss_test_block('pcss-legacy-cron', 'Legacy cron'));
wp_set_current_user(0);
wp_update_post(['ID' => $legacy_cron, 'post_title' => 'legacy-cron']);

$widgets = get_option('widget_block', []);
$widgets[60] = ['content' => pcss_test_block('pcss-legacy-widget', 'Legacy widget')];
if (false === get_option('widget_block')) {
	$wpdb->insert($wpdb->options, ['option_name' => 'widget_block', 'option_value' => maybe_serialize($widgets), 'autoload' => 'on']);
} else {
	$wpdb->update($wpdb->options, ['option_value' => maybe_serialize($widgets)], ['option_name' => 'widget_block']);
}
wp_cache_delete('widget_block', 'options');
wp_cache_delete('alloptions', 'options');
$sidebars = wp_get_sidebars_widgets();
$sidebars['wp_inactive_widgets'][] = 'block-60';
wp_set_sidebars_widgets($sidebars);

// The next request runs the first-run signing over everything above.
delete_option('pcss_signing_migration');
wp_set_current_user(0);
