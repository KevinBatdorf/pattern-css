import type { Page } from '@playwright/test';
import { expect, test } from '@wordpress/e2e-test-utils-playwright';
import {
	blockAttribute,
	blockStyleText,
	remountBlocks,
	restGet,
	savePost,
	signRequest,
	waitForSigning,
	waitForWasm,
	warmUp,
} from '../helpers';

const pcssStyles = 'style[id^="pcss-block-"]';

async function expectNoInjectedScript(page: Page) {
	const injected = await page.evaluate(
		() => 'pcssXss' in window || 'pcssXssUpper' in window,
	);
	expect(injected).toBe(false);
}

test.beforeAll(warmUp);

test.beforeEach(async ({ requestUtils }) => {
	await requestUtils.login();
});

test.describe('Pattern CSS (security)', () => {
	for (const slug of [
		'author-css',
		'author-nested',
		'author-escaped-key',
		'author-kses-trick',
		'author-late-filter',
		'author-orphan',
		'author-forged-signature',
		'author-parser-limit',
	]) {
		test(`Drops Pattern CSS saved by an Author: ${slug}`, async ({
			page,
		}) => {
			await page.goto(`/?name=${slug}`);
			await expect(
				page.getByRole('heading', { level: 1, name: slug }),
			).toBeVisible();
			await expect(page.locator(pcssStyles)).toHaveCount(0);
			await expectNoInjectedScript(page);
		});
	}

	test('Ignores Pattern CSS on a later page of an Author post', async ({
		page,
	}) => {
		await page.goto('/?name=author-orphan-nextpage&page=2');
		await expect(page.getByText('Orphan closer')).toBeVisible();
		await expect(page.locator(pcssStyles)).toHaveCount(0);
	});

	test('Ignores Pattern CSS an embed pulls in from a post title', async ({
		page,
	}) => {
		await page.goto('/?name=author-oembed');
		await expect(
			page.locator('blockquote.wp-embedded-content'),
		).toHaveCount(1);
		await expect(page.locator(pcssStyles)).toHaveCount(0);
	});

	test('Ignores Pattern CSS an embed caches while an Admin views a page', async ({
		page,
	}) => {
		// The Admin's first visit caches the embed, the second prints the cached copy.
		for (let visit = 0; visit < 2; visit++) {
			await page.goto('/?p=999999&pcss_embed_widget=1');
			await expect(
				page.locator('blockquote.wp-embedded-content'),
			).toHaveCount(1);
		}
		await expect(page.locator(pcssStyles)).toHaveCount(0);
	});

	test('Ignores unsigned CSS written straight to the database', async ({
		page,
	}) => {
		await page.goto('/?name=direct-db');
		await expect(page.getByText('Unsigned in the database')).toBeVisible();
		await expect(page.locator(pcssStyles)).toHaveCount(0);
	});

	test('Drops Pattern CSS from a Contributor post the Admin previews', async ({
		page,
	}) => {
		// Core blanks the slug of a Contributor's pending post.
		const [post] = await restGet<{ id: number }[]>(page, '/wp/v2/posts', {
			search: 'contributor-kses-trick',
			status: 'pending',
			context: 'edit',
		});
		await page.goto(`/?p=${post.id}&preview=true`);
		await expect(
			page.getByRole('heading', {
				level: 1,
				name: 'contributor-kses-trick',
			}),
		).toBeVisible();
		await expect(page.locator(pcssStyles)).toHaveCount(0);
		await expectNoInjectedScript(page);
	});

	for (const text of ['Themer widget', 'Themer option widget']) {
		test(`Drops Pattern CSS from a block widget saved without edit_css: ${text}`, async ({
			page,
		}) => {
			const widgets = await restGet<
				{ instance?: { raw?: { content?: string } } }[]
			>(page, '/wp/v2/widgets', {
				sidebar: 'wp_inactive_widgets',
				context: 'edit',
			});
			const content = widgets
				.map((widget) => widget.instance?.raw?.content ?? '')
				.find((c) => c.includes(`>${text}<`));
			expect(content).toBeDefined();
			expect(content).not.toContain('pcss');
		});
	}

	test('Ignores unsigned Pattern CSS in an Admin save', async ({ page }) => {
		await page.goto('/?name=admin-unsigned');
		await expect(page.getByText('Unsigned in an Admin save')).toBeVisible();
		await expect(page.locator(pcssStyles)).toHaveCount(0);
	});

	test('Leaves unsigned widget CSS in an Admin save unsigned', async ({
		page,
	}) => {
		const widgets = await restGet<
			{ instance?: { raw?: { content?: string } } }[]
		>(page, '/wp/v2/widgets', {
			sidebar: 'wp_inactive_widgets',
			context: 'edit',
		});
		const content = widgets
			.map((widget) => widget.instance?.raw?.content ?? '')
			.find((c) => c.includes('>Admin unsigned widget<'));
		expect(content).toContain('"pcssClassId":"pcss-admin-widget"');
		expect(content).not.toContain('pcssSignature');
	});

	test('Ignores Pattern CSS hidden in an image caption an Admin publishes', async ({
		admin,
		editor,
		page,
	}) => {
		await admin.createNewPost({ title: 'admin-caption' });
		await editor.insertBlock({
			name: 'core/image',
			attributes: { url: '/wp-includes/images/w-logo-blue.png' },
		});
		// Set the way the Media Library sets an Author's upload caption.
		await page.evaluate(() => {
			const { getSelectedBlockClientId } =
				window.wp.data.select('core/block-editor');
			window.wp.data
				.dispatch('core/block-editor')
				.updateBlockAttributes(getSelectedBlockClientId(), {
					caption:
						'<!-- wp:paragraph {"pcssAdditionalCss":"[block] {}","pcssAdditionalCssCompiled":"body{outline:9px solid red}","pcssClassId":"pcss-caption"} /-->Photo by the author',
				});
		});
		const postId = await editor.publishPost();
		const post = await restGet<{ content: { raw: string } }>(
			page,
			`/wp/v2/posts/${postId}`,
			{ context: 'edit' },
		);
		expect(post.content.raw).toContain('"pcssClassId":"pcss-caption"');

		await page.goto(`/?p=${postId}`);
		await expect(page.getByText('Photo by the author')).toBeVisible();
		await expect(page.locator(pcssStyles)).toHaveCount(0);
	});

	test('Refuses to re-sign recompiled CSS whose signature is forged', async ({
		admin,
		page,
	}) => {
		const [post] = await restGet<{ id: number }[]>(page, '/wp/v2/posts', {
			slug: 'admin-forged-recompile',
			context: 'edit',
		});
		const refused = signRequest(page);
		await admin.editPost(post.id);
		await remountBlocks(page);
		expect((await refused).status()).toBe(403);
		await waitForSigning(page);
		await savePost(page, post.id);

		await page.goto(`/?p=${post.id}`);
		await expect(page.getByText('Forged recompile')).toBeVisible();
		await expect(page.locator(pcssStyles)).toHaveCount(0);
	});

	test('Refuses to sign a stored compile the panel did not make', async ({
		admin,
		editor,
		page,
	}) => {
		const [post] = await restGet<{ id: number }[]>(page, '/wp/v2/posts', {
			slug: 'admin-hidden-compile',
			context: 'edit',
		});
		await admin.editPost(post.id);
		await waitForWasm(page);
		await editor.canvas.getByText('Hidden compile').click();
		await page.getByRole('button', { name: 'Pattern CSS' }).click();
		await page
			.locator('[data-cy="pcss-editor-block"] textarea')
			.fill('[block] {\n  color: #334;\n}\n}');
		await page.getByRole('button', { name: 'Advanced' }).click();
		await page.getByRole('button', { name: 'Generate New ID' }).click();
		await expect
			.poll(() => blockAttribute(page, 0, 'pcssClassId'))
			.not.toBe('pcss-hidden-compile');
		await waitForSigning(page);
		expect(await blockAttribute(page, 0, 'pcssSignature')).toBe('');
		await savePost(page, post.id);

		await page.goto(`/?p=${post.id}`);
		await expect(page.getByText('Hidden compile')).toBeVisible();
		await expect(page.locator(pcssStyles)).toHaveCount(0);
	});

	test('Keeps another selected block out of the CSS an Admin types', async ({
		admin,
		page,
	}) => {
		const [post] = await restGet<{ id: number }[]>(page, '/wp/v2/posts', {
			slug: 'admin-multi-select',
			context: 'edit',
		});
		await admin.editPost(post.id);
		await waitForWasm(page);
		await page.evaluate(() => {
			const { getBlocks } = window.wp.data.select('core/block-editor');
			const [first, second] = getBlocks();
			window.wp.data
				.dispatch('core/block-editor')
				.multiSelect(first.clientId, second.clientId);
		});
		await page.getByRole('button', { name: 'Pattern CSS' }).click();
		await page.locator('[data-cy="pcss-editor-block"] textarea').click();
		await page.keyboard.press('ControlOrMeta+a');
		await page.keyboard.type('[block] { font-weight: 700; }', {
			delay: 40,
		});
		await expect
			.poll(() => blockAttribute(page, 0, 'pcssAdditionalCss'))
			.toContain('font-weight');
		await waitForSigning(page);
		expect(
			await blockAttribute(page, 0, 'pcssAdditionalCss'),
		).not.toContain('outline');
		expect(await blockAttribute(page, 1, 'pcssClassId')).toBe(
			'pcss-multi-select',
		);
		await savePost(page, post.id);

		await page.goto(`/?p=${post.id}`);
		await expect(page.getByText('Selected with it')).toBeVisible();
		const styles = await page.locator(pcssStyles).allTextContents();
		expect(styles.join('')).not.toContain('outline');
	});

	test('Keeps Pattern CSS saved by an Admin', async ({ page }) => {
		await page.goto('/?name=admin-css');
		expect(await blockStyleText(page, 'pcss-admin')).toContain(
			'@media (width<=600px){.pcss-admin{color:red}}',
		);
		expect(await blockStyleText(page, 'pcss-日本')).toContain(
			'.pcss-日本{color:blue}',
		);
	});

	test('Escapes a closing style tag in stored CSS', async ({ page }) => {
		await page.goto('/?name=legacy-xss');
		expect(await blockStyleText(page, 'pcss-legacy')).toMatch(
			/\\3c\\2fstyle><script>/i,
		);
		expect(await blockStyleText(page, 'pcss-legacy-upper')).toMatch(
			/\\3c\\2fstyle><script>/i,
		);
		await expectNoInjectedScript(page);
	});

	test('Skips a block whose class ID or CSS is malformed', async ({
		page,
	}) => {
		const response = await page.goto('/?name=invalid-attrs');
		expect(response?.status()).toBe(200);
		await expect(
			page.getByRole('heading', { level: 1, name: 'invalid-attrs' }),
		).toBeVisible();
		await expect(page.locator(pcssStyles)).toHaveCount(0);
	});
});
