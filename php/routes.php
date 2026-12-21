<?php

defined('ABSPATH') or die;

add_action('rest_api_init', function () {
	// Not a gate: tells the editor whether the front end will skip this author's Pattern CSS.
	PCSSRouter::get('/can-edit-css', function ($request) {
		$author = (int) $request['author'] ?: (int) get_post_field('post_author', (int) $request['post']);
		return new WP_REST_Response(['canEditCss' => user_can($author, 'edit_css')]);
	});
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
});
