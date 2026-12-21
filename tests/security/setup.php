<?php
require '/wordpress/wp-load.php';

$author = wp_insert_user(['user_login' => 'author', 'user_pass' => 'password', 'user_email' => 'author@example.com', 'role' => 'author']);
$contributor = wp_insert_user(['user_login' => 'contributor', 'user_pass' => 'password', 'user_email' => 'contributor@example.com', 'role' => 'contributor']);

function pcss_test_block($class_id, $css, $text)
{
	$attrs = wp_json_encode(['pcssClassId' => $class_id, 'pcssAdditionalCssCompiled' => $css]);
	return "<!-- wp:paragraph $attrs --><p class=\"$class_id\">$text</p><!-- /wp:paragraph -->";
}

function pcss_test_post($slug, $content, $args = [])
{
	return wp_insert_post(wp_slash(array_merge(['post_title' => $slug, 'post_name' => $slug, 'post_content' => $content, 'post_status' => 'publish'], $args)));
}

// The Author's own saves go through kses, as they do on a real site.
wp_set_current_user($author);
$titled = pcss_test_post('titled', 'Embedded post', ['post_title' => '<!-- wp:paragraph {"pcssClassId":"pcss-title","pcssAdditionalCssCompiled":"body{outline:9px solid red}"} /-->']);
$image = wp_insert_attachment(wp_slash([
	'post_title' => 'Photo',
	'post_excerpt' => '<!-- wp:paragraph {"pcssClassId":"pcss-caption","pcssAdditionalCssCompiled":"body{outline:9px solid red}"} /-->Photo by the author',
	'post_mime_type' => 'image/png',
	'post_status' => 'inherit',
]), ABSPATH . 'wp-includes/images/w-logo-blue.png');
$logo = wp_insert_attachment(wp_slash(['post_title' => 'Logo', 'post_content' => 'Logo description', 'post_mime_type' => 'image/png', 'post_status' => 'inherit']), ABSPATH . 'wp-includes/images/w-logo-blue.png');
// Straight to the database, so the description keeps its block markup.
$wpdb->update($wpdb->posts, ['post_content' => '<!-- wp:paragraph {"pcssClassId":"pcss-description","pcssAdditionalCssCompiled":"body{outline:9px solid red}"} /-->Logo description'], ['ID' => $logo]);
clean_post_cache($logo);

wp_set_current_user(1);
// An Admin cropping the Author's image for a site logo copies its description.
require_once ABSPATH . 'wp-admin/includes/image.php';
wp_insert_attachment(array_merge(wp_copy_parent_attachment_properties(ABSPATH . 'wp-includes/images/w-logo-blue.png', $logo, 'custom-logo'), ['import_id' => 9100]), ABSPATH . 'wp-includes/images/w-logo-blue.png');
update_option('wp_attachment_pages_enabled', 1);
pcss_test_post('admin-latest', '<!-- wp:latest-posts {"postsToShow":50,"displayPostContent":true,"displayPostContentRadio":"full_post"} /-->');
pcss_test_post('author-post', pcss_test_block('pcss-author', 'body{outline:9px solid red}', 'Author CSS'), ['post_author' => $author]);
pcss_test_post('contributor-draft', pcss_test_block('pcss-contributor', 'body{outline:9px solid red}', 'Contributor CSS'), ['post_author' => $contributor, 'post_status' => 'pending', 'import_id' => 9002]);
$pattern = pcss_test_post('author-pattern', pcss_test_block('pcss-pattern', 'body{outline:9px solid red}', 'Author pattern'), ['post_author' => $author, 'post_type' => 'wp_block']);
pcss_test_post('admin-pattern', "<!-- wp:block {\"ref\":$pattern} /-->");
pcss_test_post('admin-excerpts', '<!-- wp:query {"queryId":1,"query":{"perPage":10,"postType":"post","author":"' . $author . '","inherit":false}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-excerpt /--><!-- /wp:post-template --></div><!-- /wp:query -->');
pcss_test_post('admin-embed', "\n" . get_permalink($titled) . "\n");
// An Admin post with the Author's image and its caption.
pcss_test_post('admin-caption', '<!-- wp:image {"id":' . $image . '} --><figure class="wp-block-image"><img src="/wp-includes/images/w-logo-blue.png" alt="" class="wp-image-' . $image . '"/><figcaption class="wp-element-caption">' . get_post($image)->post_excerpt . '</figcaption></figure><!-- /wp:image -->');
$admin_post = pcss_test_post('admin-post', pcss_test_block('pcss-admin', '.pcss-admin{color:rgb(1, 2, 3)}', 'Admin CSS') . pcss_test_block('pcss-tag', '</style><script>window.pcssXss = true</script>', 'Style tag') . pcss_test_block('pcss-tag-upper', '</STYLE ><script>window.pcssXss = true</script>', 'Upper style tag'));
$admin_pattern = pcss_test_post('admin-synced', pcss_test_block('pcss-admin-pattern', '.pcss-admin-pattern{color:rgb(7, 8, 9)}', 'Admin pattern'), ['post_type' => 'wp_block']);
$empty_pattern = pcss_test_post('admin-empty-pattern', '', ['post_type' => 'wp_block']);
pcss_test_post('author-only-admin-pattern', "<!-- wp:block {\"ref\":$admin_pattern} /-->", ['post_author' => $author]);

pcss_test_post('author-with-admin-pattern', "<!-- wp:block {\"ref\":$admin_pattern} /-->" . pcss_test_block('pcss-beside-pattern', 'body{outline:9px solid red}', 'Beside pattern'), ['post_author' => $author]);
pcss_test_post('author-wrapped-pattern', "<!-- wp:block {\"ref\":$admin_pattern} -->" . pcss_test_block('pcss-wrapped-pattern', 'body{outline:9px solid red}', 'Wrapped in pattern') . '<!-- /wp:block -->', ['post_author' => $author]);
pcss_test_post('author-wrapped-empty', "<!-- wp:block {\"ref\":$empty_pattern} -->" . pcss_test_block('pcss-wrapped-empty', 'body{outline:9px solid red}', 'Wrapped in empty pattern') . '<!-- /wp:block -->', ['post_author' => $author]);
pcss_test_post('author-wrapped', "<!-- wp:block {\"ref\":$admin_post} -->" . pcss_test_block('pcss-wrapped', 'body{outline:9px solid red}', 'Wrapped') . '<!-- /wp:block -->', ['post_author' => $author]);
pcss_test_post('author-after-pattern', "<!-- wp:block {\"ref\":$pattern} /-->" . pcss_test_block('pcss-after-pattern', 'body{outline:9px solid red}', 'After pattern'), ['post_author' => $author]);
// The inner loop resets the post data to this post while the outer loop's post stays current.
$admin_loop = '<!-- wp:query {"queryId":%d,"query":{"perPage":1,"postType":"post","author":"1","inherit":false}} --><div class="wp-block-query"><!-- wp:post-template -->%s<!-- /wp:post-template --></div><!-- /wp:query -->';
pcss_test_post('author-nested-loops', pcss_test_block('pcss-nested', 'body{outline:9px solid red}', 'Nested loops') . sprintf($admin_loop, 11, sprintf($admin_loop, 12, '<!-- wp:post-title /-->') . '<!-- wp:post-content /-->'), ['post_author' => $author]);

$footer = wp_insert_post(wp_slash(['post_type' => 'wp_template_part', 'post_name' => 'footer', 'post_title' => 'Footer', 'post_status' => 'publish', 'post_content' => pcss_test_block('pcss-footer', '.pcss-footer{color:rgb(4, 5, 6)}', 'Admin footer')]));
wp_set_post_terms($footer, get_stylesheet(), 'wp_theme');
wp_set_post_terms($footer, 'footer', 'wp_template_part_area');

// Block themes only get the widgets screen once a sidebar is registered.
wp_mkdir_p(WPMU_PLUGIN_DIR);
file_put_contents(WPMU_PLUGIN_DIR . '/pcss-test-sidebar.php', "<?php add_action('widgets_init', function () { register_sidebar(['id' => 'pcss-test', 'name' => 'Test sidebar']); });");
update_option('widget_block', [2 => ['content' => pcss_test_block('pcss-widget', '.pcss-widget{color:rgb(1, 1, 1)}', 'Widget CSS')], '_multiwidget' => 1]);
update_option('sidebars_widgets', ['wp_inactive_widgets' => [], 'pcss-test' => ['block-2'], 'array_version' => 3]);
update_user_meta(1, 'wp_persisted_preferences', ['core/edit-widgets' => ['welcomeGuide' => false], '_modified' => gmdate('c')]);

// The site editor finds template parts by theme, which the tests read from this title.
pcss_test_post('active-theme', 'Active theme', ['post_title' => get_stylesheet()]);

// Fixed IDs for the site editor, created last so automatic IDs can't take them.
pcss_test_post('author-page', pcss_test_block('pcss-author-page', 'body{outline:9px solid red}', 'Author page'), ['post_type' => 'page', 'post_author' => $author, 'import_id' => 9301]);
pcss_test_post('author-site-pattern', pcss_test_block('pcss-author-site-pattern', 'body{outline:9px solid red}', 'Author site pattern'), ['post_type' => 'wp_block', 'post_author' => $author, 'import_id' => 9302]);
pcss_test_post('admin-site-pattern', pcss_test_block('pcss-admin-site-pattern', '.pcss-admin-site-pattern{color:rgb(1, 1, 1)}', 'Admin site pattern'), ['post_type' => 'wp_block', 'import_id' => 9303]);

pcss_test_post('setup-done', 'Setup done');
