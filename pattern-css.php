<?php

/**
 * Plugin Name:       Pattern CSS
 * Description:       Lightening Fast, Safe, In-editor CSS Optimization and Minification Tool
 * Requires at least: 6.7
 * Requires PHP:      7.0
 * Version:           1.5.8
 * Author:            Kevin Batdorf
 * Author URI:        https://twitter.com/kevinbatdorf
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pattern-css
 *
 * @package           kevinbatdorf
 */


if (!defined('ABSPATH')) {
	exit;
}

add_action('init', function () {
	wp_set_script_translations('kevinbatdorf/pattern-css', 'pattern-css');
});

add_action('enqueue_block_editor_assets', function () {
	if (!current_user_can('edit_css')) return;
	$assets = require plugin_dir_path(__FILE__) . 'build/index.asset.php';
	wp_enqueue_script(
		'kevinbatdorf/pattern-css',
		plugins_url('build/index.js', __FILE__),
		$assets['dependencies'],
		$assets['version'],
		true
	);
	wp_add_inline_script(
		'kevinbatdorf/pattern-css',
		'window.patternCss = ' . wp_json_encode([
			'pluginUrl' => esc_url_raw(plugin_dir_url(__FILE__)),
			'selectorOverride' => defined('PATTERN_CSS_SELECTOR_OVERRIDE') ?
				constant('PATTERN_CSS_SELECTOR_OVERRIDE') : null,
			'globalCss' => get_option('pcss_global_css', ''),
			'globalCssCompiled' => get_option('pcss_global_css_compiled', ''),
			'allowManualOverride' => defined('PATTERN_CSS_ALLOW_MANUAL_OVERRIDE'),
		]) . ';',
		'before'
	);
	wp_enqueue_style('kevinbatdorf/pattern-css', plugins_url('build/index.css', __FILE__));
});

// This loads in global styles
add_action('wp_enqueue_scripts', function () {
	$global_css_compiled = get_option('pcss_global_css_compiled', '');
	if (empty($global_css_compiled)) return;

	wp_register_style('pcss-global-css', false, [], null);
	wp_enqueue_style('pcss-global-css');
	wp_add_inline_style('pcss-global-css', $global_css_compiled);
}, 10);

// Authors of the posts and synced patterns being rendered; each block is checked against the innermost.
$pcss_authors = [];
$pcss_enter = function ($value, $author) use (&$pcss_authors) {
	$pcss_authors[] = (int) $author;
	return $value;
};
$pcss_leave = function ($value) use (&$pcss_authors) {
	array_pop($pcss_authors);
	return $value;
};
add_filter('the_content', function ($content) use ($pcss_enter) {
	global $authordata;
	// get_the_content() reads the post data that set $authordata, which can differ from get_post().
	if (did_action('the_post')) return $pcss_enter($content, $authordata instanceof WP_User ? $authordata->ID : 0);
	$post = get_post();
	return $pcss_enter($content, $post ? $post->post_author : 0);
}, PHP_INT_MIN);
add_filter('the_content', $pcss_leave, PHP_INT_MAX);
// Excerpts render the post's blocks outside the_content.
add_filter('get_the_excerpt', function ($excerpt, $post) use ($pcss_enter) {
	return $pcss_enter($excerpt, $post ? $post->post_author : 0);
}, PHP_INT_MIN, 2);
add_filter('get_the_excerpt', $pcss_leave, PHP_INT_MAX);
add_filter('register_block_type_args', function ($args, $name) use (&$pcss_authors) {
	if (!in_array($name, ['core/block', 'core/latest-posts'], true) || empty($args['render_callback'])) return $args;
	$render = $args['render_callback'];
	$args['render_callback'] = function ($attributes, $content, $block) use ($render, $name, &$pcss_authors) {
		// Since WordPress 7.1, Latest Posts renders full posts without the_content, so no author is known.
		$pattern = $name === 'core/block' ? get_post($attributes['ref'] ?? 0) : null;
		$pcss_authors[] = $pattern ? (int) $pattern->post_author : 0;
		// Blocks hidden inside a reference to an empty pattern would otherwise render as the pattern's.
		if ($block instanceof WP_Block) {
			$block->inner_blocks = [];
			$block->inner_content = [];
		}
		try {
			return call_user_func($render, $attributes, $content, $block);
		} finally {
			array_pop($pcss_authors);
		}
	};
	return $args;
}, 10, 2);

// Titles, captions and descriptions end up in admins' content via embeds and crops, where block markup renders.
function pcss_neutralize_block_markup($text)
{
	return is_string($text) ? preg_replace('/<!--(?=\s+\/?wp:)/i', '<!--~', $text) : $text;
}
add_filter('title_save_pre', 'pcss_neutralize_block_markup', PHP_INT_MAX);
add_filter('excerpt_save_pre', 'pcss_neutralize_block_markup', PHP_INT_MAX);
add_filter('wp_insert_attachment_data', function ($data) {
	$data['post_content'] = pcss_neutralize_block_markup($data['post_content']);
	return $data;
}, PHP_INT_MAX);

// This works by looking for blocks with the compiled CSS attribute
// during the render phase, and inlines the css if found.
// That keeps the inline styles ONLY loaded on pages that have the block.
add_filter('pre_render_block', function ($pre_render, $parsed_block) use (&$pcss_authors) {
	// $pre_render is null by default
	if (!isset($parsed_block['attrs']['pcssAdditionalCssCompiled'])) return $pre_render;
	if (empty($parsed_block['attrs']['pcssAdditionalCssCompiled'])) return $pre_render;

	$pcss_additional_css = $parsed_block['attrs']['pcssAdditionalCssCompiled'];
	$pcss_block_id = $parsed_block['attrs']['pcssClassId'];

	if (empty($pcss_block_id) || empty($pcss_additional_css)) return $pre_render;
	// Users who can't edit CSS, like Authors, could otherwise restyle the whole page.
	$author = end($pcss_authors);
	if ($author !== false && !user_can($author, 'edit_css')) return $pre_render;
	// Skip if already registered (e.g. same block in a Query Loop)
	if (wp_style_is("pcss-block-{$pcss_block_id}", 'registered')) return $pre_render;

	wp_register_style("pcss-block-{$pcss_block_id}", false, [], null);
	wp_enqueue_style("pcss-block-{$pcss_block_id}");

	// A closing style tag in stored CSS would end the style early and run what follows as HTML.
	wp_add_inline_style("pcss-block-{$pcss_block_id}", str_ireplace('</style', '<\\/style', $pcss_additional_css));
	return $pre_render;
}, 10, 2);

include_once(__DIR__ . '/php/router.php');
include_once(__DIR__ . '/php/routes.php');
