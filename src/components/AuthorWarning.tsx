import apiFetch from '@wordpress/api-fetch';
import type { BlockInstance } from '@wordpress/blocks';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const noticeId = 'pcss-author-warning';
// Pattern CSS in these always prints, whoever saved them.
const trustedPostTypes = ['wp_template', 'wp_template_part', 'wp_navigation'];

// Synced patterns are separate posts, so their blocks aren't in this list.
const hasPatternCss = (blocks: BlockInstance[]): boolean =>
	blocks.some(
		({ attributes, innerBlocks }) =>
			Boolean(attributes?.pcssAdditionalCssCompiled) ||
			hasPatternCss(innerBlocks ?? []),
	);

export const AuthorWarning = () => {
	const { postId, author, hasCss } = useSelect((select) => {
		const editor = select(editorStore);
		const postType = editor.getCurrentPostType();
		return {
			postId: editor.getCurrentPostId(),
			author: editor.getEditedPostAttribute('author') as
				| number
				| undefined,
			hasCss:
				!trustedPostTypes.includes(postType) &&
				hasPatternCss(editor.getEditorBlocks()),
		};
	}, []);
	const [canEditCss, setCanEditCss] = useState<boolean>();
	const { createWarningNotice, removeNotice } = useDispatch('core/notices');

	useEffect(() => {
		setCanEditCss(undefined);
		if (!hasCss || !postId) return;
		const query = new URLSearchParams({ post: String(postId) });
		if (author) query.set('author', String(author));
		let current = true;
		apiFetch<{ canEditCss: boolean }>({
			path: `/pattern-css/v1/can-edit-css?${query}`,
		})
			.then((response) => current && setCanEditCss(response.canEditCss))
			.catch(() => undefined);
		return () => {
			current = false;
		};
	}, [hasCss, postId, author]);

	const show = hasCss && canEditCss === false;
	useEffect(() => {
		if (!show) {
			removeNotice(noticeId);
			return;
		}
		createWarningNotice(
			__(
				"The Pattern CSS here won't show on your site because the author can't use Pattern CSS. To show it, set the author to someone who can, or move these blocks into a synced pattern you create.",
				'pattern-css',
			),
			{ id: noticeId },
		);
	}, [show, createWarningNotice, removeNotice]);

	return null;
};
