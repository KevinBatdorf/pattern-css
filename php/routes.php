<?php

defined('ABSPATH') or die;

add_action('rest_api_init', function () {
	PCSSRouter::post('/global-css', function ($payload) {
		if (isset($payload['global_css'])) {
			update_option('pcss_global_css', (string) $payload['global_css']);
		}
		if (isset($payload['global_css_compiled'])) {
			update_option('pcss_global_css_compiled', (string) $payload['global_css_compiled']);
		}
		return new WP_REST_Response(
			[
				'global_css' => get_option('pcss_global_css', ''),
				'global_css_compiled' => get_option('pcss_global_css_compiled', ''),
			]
		);
	});

	// Only users with edit_css get here, so only CSS they approved shows on the page.
	PCSSRouter::post('/sign', function ($payload) {
		$block_css = pcss_block_css([
			'pcssClassId' => $payload['classId'],
			'pcssAdditionalCss' => $payload['css'],
			'pcssAdditionalCssCompiled' => $payload['compiled'],
		]);
		if (!$block_css) return new WP_Error('pcss_invalid_css', 'Invalid block CSS.', ['status' => 400]);
		$previous = $payload['previous'];
		if ($previous !== null) {
			$previous_attrs = [
				'pcssClassId' => $block_css[0],
				'pcssAdditionalCss' => $block_css[1],
				'pcssAdditionalCssCompiled' => is_array($previous) ? $previous['compiled'] ?? '' : '',
				'pcssSignature' => is_array($previous) ? $previous['signature'] ?? '' : '',
			];
			$previous_css = pcss_block_css($previous_attrs);
			if (!$previous_css || !pcss_has_valid_signature($previous_attrs, $previous_css)) {
				return new WP_Error('pcss_unsigned', 'The previous CSS was not signed.', ['status' => 403]);
			}
		}
		return new WP_REST_Response(['signature' => pcss_sign_css(...$block_css)]);
	});
});
