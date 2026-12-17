<?php

if (!defined('ABSPATH')) {
	exit;
}

const PCSS_BLOCK_ATTRS = ['pcssAdditionalCss', 'pcssAdditionalCssCompiled', 'pcssClassId', 'pcssSignature'];

function pcss_signing_key()
{
	static $key = null;
	if ($key !== null) return $key;

	$stored = get_option('pcss_signing_key');
	if (is_string($stored) && $stored !== '') return $key = $stored;

	global $wpdb;
	// Two requests creating a key at once must not leave posts signed with a discarded key.
	$wpdb->query($wpdb->prepare(
		"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('pcss_signing_key', %s, 'on')",
		wp_generate_password(64, true, true)
	));
	wp_cache_delete('pcss_signing_key', 'options');
	wp_cache_delete('notoptions', 'options');
	wp_cache_delete('alloptions', 'options');
	return $key = (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'pcss_signing_key'");
}

function pcss_sign_css($class_id, $css)
{
	return hash_hmac('sha256', $class_id . "\n" . $css, pcss_signing_key());
}

function pcss_block_css(array $attrs)
{
	$css = $attrs['pcssAdditionalCssCompiled'] ?? '';
	$class_id = $attrs['pcssClassId'] ?? '';
	if (!is_string($css) || !is_string($class_id) || $css === '' || $class_id === '') return null;
	// The editor only writes slug IDs; anything else was hand-edited into the block.
	if (!preg_match('/^[\p{L}\p{N}_-]+$/uD', $class_id)) return null;
	return [$class_id, $css];
}

function pcss_has_valid_signature(array $attrs, array $block_css)
{
	$signature = $attrs['pcssSignature'] ?? '';
	return is_string($signature) && hash_equals(pcss_sign_css(...$block_css), $signature);
}

function pcss_block_css_keys(array $blocks)
{
	$keys = [];
	foreach ($blocks as $block) {
		$block_css = pcss_block_css($block['attrs'] ?? []);
		if ($block_css) $keys[implode("\n", $block_css)] = true;
		$keys += pcss_block_css_keys($block['innerBlocks'] ?? []);
	}
	return $keys;
}

// Theme and plugin files are code, so their block CSS needs no signature.
function pcss_trust_file_css($content = null)
{
	static $keys = [];
	if (is_string($content) && strpos($content, 'pcssClassId') !== false) {
		$keys += pcss_block_css_keys(parse_blocks($content));
	}
	return $keys;
}

// Blocks page-wide CSS from users without edit_css, including markup that skips saves, e.g. via an embed.
function pcss_block_css_is_trusted(array $attrs)
{
	$block_css = pcss_block_css($attrs);
	if (!$block_css) return false;
	if (pcss_has_valid_signature($attrs, $block_css)) return true;
	return isset(pcss_trust_file_css()[implode("\n", $block_css)]);
}

function pcss_block_attrs_key(array $attrs)
{
	$pcss_attrs = array_intersect_key($attrs, array_flip(PCSS_BLOCK_ATTRS));
	if (!$pcss_attrs) return null;
	ksort($pcss_attrs);
	return wp_json_encode($pcss_attrs);
}

function pcss_scan_blocks(array $blocks, array &$scan)
{
	foreach ($blocks as $block) {
		$attrs = $block['attrs'] ?? [];
		$attrs_key = pcss_block_attrs_key($attrs);
		if ($attrs_key !== null) $scan['attrs'][$attrs_key] = true;
		$block_css = pcss_block_css($attrs);
		if ($block_css) $scan[pcss_has_valid_signature($attrs, $block_css) ? 'signed' : 'unsigned'][implode("\n", $block_css)] = true;
		pcss_scan_blocks($block['innerBlocks'] ?? [], $scan);
	}
}

function pcss_scan_contents(array $contents)
{
	$scan = ['signed' => [], 'unsigned' => [], 'attrs' => [], 'complete' => true];
	foreach ($contents as $content) {
		if (!is_string($content) || $content === '') continue;
		preg_match('/^/', '');
		$blocks = parse_blocks($content);
		// On WordPress 6.9 and older a regex failure ends parsing, hiding blocks the editor still sees.
		if (preg_last_error() !== PREG_NO_ERROR) $scan['complete'] = false;
		pcss_scan_blocks($blocks, $scan);
	}
	return $scan;
}

// Patterns from the online pattern directory are excluded, since anyone can submit one.
function pcss_pattern_file_css_keys()
{
	static $keys = null;
	if ($keys !== null) return $keys;
	$keys = [];
	foreach (WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern) {
		if (strpos($pattern['source'] ?? '', 'pattern-directory/') === 0) continue;
		if (is_string($pattern['content'] ?? null)) $keys += pcss_block_css_keys(parse_blocks($pattern['content']));
	}
	return $keys;
}

function pcss_process_blocks(array $blocks, array $previous, $sign)
{
	return array_map(function ($block) use ($previous, $sign) {
		$attrs = $block['attrs'] ?? [];
		$block_css = pcss_block_css($attrs);
		$pair = $block_css ? implode("\n", $block_css) : null;
		$approve = $block_css && (
			pcss_has_valid_signature($attrs, $block_css)
			|| isset($previous['signed'][$pair])
			// An admin saving someone else's post must not sign CSS that was already there unsigned.
			|| ($sign && $previous['complete'] && !isset($previous['unsigned'][$pair]))
			|| isset(pcss_pattern_file_css_keys()[$pair])
		);
		if ($approve) {
			$attrs['pcssSignature'] = pcss_sign_css(...$block_css);
		} elseif (!$sign && !isset($previous['attrs'][pcss_block_attrs_key($attrs) ?? ''])) {
			// Only new CSS is dropped, so a background re-save doesn't delete an admin's CSS.
			$attrs = array_diff_key($attrs, array_flip(PCSS_BLOCK_ATTRS));
		}
		$block['attrs'] = $attrs;
		$block['innerBlocks'] = pcss_process_blocks($block['innerBlocks'] ?? [], $previous, $sign);
		return $block;
	}, $blocks);
}

function pcss_process_content($content, array $previous, $sign)
{
	$blocks = parse_blocks($content);
	$processed = pcss_process_blocks($blocks, $previous, $sign);
	return $processed === $blocks ? $content : serialize_blocks($processed);
}

// Oembed caches and changesets hold other users' markup but save during an admin's request.
function pcss_holds_block_content($post_type, $parent_id = 0)
{
	if ($post_type === 'revision' && $parent_id) $post_type = get_post_type($parent_id);
	$object = get_post_type_object($post_type);
	return $object && $object->show_in_rest && post_type_supports($post_type, 'editor');
}

// Without edit_css, a user could add CSS that restyles the whole page.
// Runs after kses, which can turn a broken block comment into a valid one.
add_filter('wp_insert_post_data', function ($data, $postarr) {
	if (!pcss_holds_block_content($data['post_type'], $data['post_parent'] ?? 0)) return $data;
	$previous = [];
	if (!empty($postarr['ID'])) $previous[] = get_post_field('post_content', $postarr['ID'], 'raw');
	if ($data['post_type'] === 'revision' && !empty($data['post_parent'])) {
		$previous[] = get_post_field('post_content', $data['post_parent'], 'raw');
	}
	$content = wp_unslash($data['post_content']);
	$processed = pcss_process_content($content, pcss_scan_contents($previous), current_user_can('edit_css'));
	if ($processed !== $content) $data['post_content'] = wp_slash($processed);
	return $data;
}, PHP_INT_MAX, 2);

function pcss_customize_publishing($publishing = null)
{
	static $state = false;
	if ($publishing !== null) $state = $publishing;
	return $state;
}
add_action('customize_save', function () {
	pcss_customize_publishing(true);
});
add_action('customize_save_after', function () {
	pcss_customize_publishing(false);
});

// Otherwise a Customizer publish signs other users' widget CSS as the publisher's.
function pcss_widget_saved_by_css_editor($number)
{
	global $wp_customize;
	if (!pcss_customize_publishing() || !($wp_customize instanceof WP_Customize_Manager)) return current_user_can('edit_css');
	$user_id = $wp_customize->changeset_data()["widget_block[$number]"]['user_id'] ?? 0;
	return $user_id && user_can($user_id, 'edit_css');
}

// Covers every block widget save path: the widgets screen, REST and the Customizer.
add_filter('pre_update_option_widget_block', function ($value, $old_value) {
	if (!is_array($value)) return $value;
	$previous = pcss_scan_contents(is_array($old_value) ? array_map(function ($instance) {
		return is_array($instance) ? $instance['content'] ?? '' : '';
	}, $old_value) : []);
	foreach ($value as $number => $instance) {
		if (!is_array($instance) || !is_string($instance['content'] ?? null)) continue;
		$value[$number]['content'] = pcss_process_content($instance['content'], $previous, pcss_widget_saved_by_css_editor($number));
	}
	return $value;
}, PHP_INT_MAX, 2);

add_filter('get_block_templates', function ($templates) {
	foreach ($templates as $template) {
		if (isset($template->source) && $template->source !== 'custom') pcss_trust_file_css($template->content ?? null);
	}
	return $templates;
}, PHP_INT_MAX);

add_filter('get_block_template', function ($template) {
	if (isset($template->source) && $template->source !== 'custom') pcss_trust_file_css($template->content ?? null);
	return $template;
}, PHP_INT_MAX);

add_filter('get_block_file_template', function ($template) {
	if ($template) pcss_trust_file_css($template->content ?? null);
	return $template;
}, PHP_INT_MAX);

add_filter('pre_render_block', function ($pre_render, $parsed_block) {
	if (($parsed_block['blockName'] ?? '') !== 'core/pattern') return $pre_render;
	$slug = $parsed_block['attrs']['slug'] ?? '';
	$registry = WP_Block_Patterns_Registry::get_instance();
	if (!is_string($slug) || !$registry->is_registered($slug)) return $pre_render;
	$pattern = $registry->get_registered($slug);
	if (strpos($pattern['source'] ?? '', 'pattern-directory/') === 0) return $pre_render;
	pcss_trust_file_css($pattern['content'] ?? null);
	return $pre_render;
}, 5, 2);

// Signs CSS saved before this update so it keeps showing; later posts go through the save filter.
// Waits for wp_loaded so post types registered late in init are recognized.
add_action('wp_loaded', function () {
	$state = get_option('pcss_signing_migration');
	if ($state === 'done') return;
	if (get_transient('pcss_signing_migration_lock')) return;
	set_transient('pcss_signing_migration_lock', 1, 60);

	global $wpdb;
	if (!is_array($state)) {
		$state = ['cutoff' => (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}"), 'cursor' => 0];
		$widgets = get_option('widget_block');
		if (is_array($widgets)) {
			foreach ($widgets as $number => $instance) {
				if (!is_array($instance) || !is_string($instance['content'] ?? null)) continue;
				$widgets[$number]['content'] = pcss_process_content($instance['content'], pcss_scan_contents([]), true);
			}
			update_option('widget_block', $widgets);
		}
		update_option('pcss_signing_migration', $state);
	}

	$started = microtime(true);
	do {
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT ID, post_type, post_parent FROM {$wpdb->posts} WHERE ID > %d AND ID <= %d AND post_content LIKE %s ORDER BY ID ASC LIMIT 50",
			$state['cursor'],
			$state['cutoff'],
			'%' . $wpdb->esc_like('pcssAdditionalCssCompiled') . '%'
		));
		foreach ($rows as $row) {
			$id = (int) $row->ID;
			$state['cursor'] = $id;
			if (post_type_exists($row->post_type) && !pcss_holds_block_content($row->post_type, (int) $row->post_parent)) continue;
			// Retries if someone saves the post between the read and the write, so their edit isn't overwritten.
			for ($attempt = 0; $attempt < 3; $attempt++) {
				$content = (string) $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id));
				$signed = pcss_process_content($content, pcss_scan_contents([]), true);
				if ($signed === $content) break;
				$updated = $wpdb->query($wpdb->prepare(
					"UPDATE {$wpdb->posts} SET post_content = %s WHERE ID = %d AND post_content = %s",
					$signed,
					$id,
					$content
				));
				if ($updated) break;
			}
			clean_post_cache($id);
		}
		update_option('pcss_signing_migration', count($rows) < 50 ? 'done' : $state);
	} while (count($rows) === 50 && microtime(true) - $started < 2);

	delete_transient('pcss_signing_migration_lock');
});
