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

// This works by looking for blocks with the compiled CSS attribute
// during the render phase, and inlines the css if found.
// That keeps the inline styles ONLY loaded on pages that have the block.
add_filter('pre_render_block', function ($pre_render, $parsed_block) {
	// $pre_render is null by default
	$pcss_additional_css = $parsed_block['attrs']['pcssAdditionalCssCompiled'] ?? '';
	$pcss_block_id = $parsed_block['attrs']['pcssClassId'] ?? '';

	if (!is_string($pcss_additional_css) || !is_string($pcss_block_id)) return $pre_render;
	if (empty($pcss_block_id) || empty($pcss_additional_css)) return $pre_render;
	// The editor only writes slug IDs; anything else was hand-edited into the block.
	if (!preg_match('/^[\p{L}\p{N}_-]+$/u', $pcss_block_id)) return $pre_render;
	// Skip if already registered (e.g. same block in a Query Loop)
	if (wp_style_is("pcss-block-{$pcss_block_id}", 'registered')) return $pre_render;

	wp_register_style("pcss-block-{$pcss_block_id}", false, [], null);
	wp_enqueue_style("pcss-block-{$pcss_block_id}");

	// A closing style tag in the CSS ends the element on WordPress 6.9 and older.
	wp_add_inline_style("pcss-block-{$pcss_block_id}", str_ireplace('</style', '\3c\2fstyle', $pcss_additional_css));
	return $pre_render;
}, 10, 2);

function pcss_strip_block_attrs(array $blocks)
{
	return array_map(function ($block) {
		$block['attrs'] = array_diff_key($block['attrs'] ?? [], array_flip(['pcssAdditionalCss', 'pcssAdditionalCssCompiled', 'pcssClassId']));
		$block['innerBlocks'] = pcss_strip_block_attrs($block['innerBlocks'] ?? []);
		return $block;
	}, $blocks);
}

function pcss_strip_blocks_css($content)
{
	$blocks = parse_blocks($content);
	$stripped = pcss_strip_block_attrs($blocks);
	return $stripped === $blocks ? $content : serialize_blocks($stripped);
}

// Without edit_css, a user could add CSS that restyles the whole page.
// Runs after kses, which can turn a broken block comment into a valid one.
add_filter('wp_insert_post_data', function ($data) {
	if (current_user_can('edit_css')) return $data;
	$content = wp_unslash($data['post_content']);
	$stripped = pcss_strip_blocks_css($content);
	if ($stripped !== $content) $data['post_content'] = wp_slash($stripped);
	return $data;
}, PHP_INT_MAX);

// Stops users who can edit widgets but not CSS from adding page-wide CSS.
add_filter('widget_update_callback', function ($instance, $new_instance, $old_instance, $widget) {
	if ($widget->id_base !== 'block' || current_user_can('edit_css')) return $instance;
	if (!is_string($instance['content'] ?? null)) return $instance;
	$instance['content'] = pcss_strip_blocks_css($instance['content']);
	return $instance;
}, PHP_INT_MAX, 4);

include_once(__DIR__ . '/php/router.php');
include_once(__DIR__ . '/php/routes.php');
