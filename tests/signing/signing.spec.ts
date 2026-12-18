import { expect, test } from '@wordpress/e2e-test-utils-playwright';
import {
	blockStyleText,
	remountBlocks,
	restGet,
	restPost,
	savePost,
	signRequest,
	waitForSigning,
	waitForWasm,
	warmUp,
} from '../helpers';

test.beforeAll(warmUp);

test.beforeEach(async ({ requestUtils }) => {
	await requestUtils.login();
});

test.describe('Pattern CSS (signing)', () => {
	test('Keeps CSS saved before the update', async ({ page }) => {
		await page.goto('/?name=legacy-post');
		expect(await blockStyleText(page, 'pcss-legacy-signed')).toContain(
			'.pcss-legacy-signed{color:red}',
		);
	});

	test('Keeps CSS a background update saved before first-run signing', async ({
		page,
	}) => {
		await page.goto('/?name=legacy-cron');
		expect(await blockStyleText(page, 'pcss-legacy-cron')).toContain(
			'.pcss-legacy-cron{color:red}',
		);
	});

	test('Signs block widgets saved before the update', async ({ page }) => {
		const widgets = await restGet<
			{ instance?: { raw?: { content?: string } } }[]
		>(page, '/wp/v2/widgets', {
			sidebar: 'wp_inactive_widgets',
			context: 'edit',
		});
		const content = widgets
			.map((widget) => widget.instance?.raw?.content ?? '')
			.find((c) => c.includes('>Legacy widget<'));
		expect(content).toContain('"pcssClassId":"pcss-legacy-widget"');
		expect(content).toMatch(/"pcssSignature":"[0-9a-f]{64}"/);
	});

	test('Keeps admin CSS when a background job updates the post', async ({
		page,
	}) => {
		await page.goto('/?name=cron-kept');
		expect(await blockStyleText(page, 'pcss-cron-kept')).toContain(
			'.pcss-cron-kept{color:red}',
		);
	});

	test('Keeps CSS after an admin edits the post in the editor', async ({
		admin,
		editor,
		page,
	}) => {
		const [post] = await restGet<{ id: number }[]>(page, '/wp/v2/posts', {
			slug: 'admin-edited',
			context: 'edit',
		});
		await admin.editPost(post.id);
		await editor.canvas.getByText('Before the edit').click();
		await page.keyboard.press('End');
		await page.keyboard.type(' and after');

		const saved = page.waitForResponse(
			(response) =>
				response.url().includes(`posts/${post.id}`) &&
				response.request().method() === 'POST',
		);
		await page
			.getByRole('region', { name: 'Editor top bar' })
			.getByRole('button', { name: 'Save', exact: true })
			.click();
		expect((await saved).ok()).toBe(true);

		await page.goto(`/?p=${post.id}`);
		await expect(page.getByText('Before the edit and after')).toBeVisible();
		expect(await blockStyleText(page, 'pcss-admin-edited')).toContain(
			'.pcss-admin-edited{color:red}',
		);
	});

	test('Prints CSS an Admin types in the panel, and after a new ID', async ({
		admin,
		editor,
		page,
	}) => {
		await admin.createNewPost({ title: 'typed-css' });
		await editor.insertBlock({
			name: 'core/paragraph',
			attributes: { content: 'Typed in the panel' },
		});
		await editor.canvas.getByText('Typed in the panel').click();
		await page.getByRole('button', { name: 'Pattern CSS' }).click();
		await waitForWasm(page);
		let signed = signRequest(page);
		await page
			.locator('[data-cy="pcss-editor-block"] textarea')
			.fill('[block] { color: red; }');
		expect((await signed).ok()).toBe(true);
		await waitForSigning(page);
		const firstId = await page.evaluate(
			() =>
				window.wp.data.select('core/block-editor').getBlocks()[0]
					.attributes.pcssClassId,
		);
		const postId = await editor.publishPost();

		await page.goto(`/?p=${postId}`);
		expect(await blockStyleText(page, firstId)).toContain(
			`.${firstId}{color:red}`,
		);

		await admin.editPost(postId);
		await editor.canvas.getByText('Typed in the panel').click();
		await waitForWasm(page);
		await page.getByRole('button', { name: 'Advanced' }).click();
		signed = signRequest(page);
		await page.getByRole('button', { name: 'Generate New ID' }).click();
		expect((await signed).ok()).toBe(true);
		await waitForSigning(page);
		const newId = await page.evaluate(
			() =>
				window.wp.data.select('core/block-editor').getBlocks()[0]
					.attributes.pcssClassId,
		);
		expect(newId).not.toBe(firstId);
		await savePost(page, postId);

		await page.goto(`/?p=${postId}`);
		expect(await blockStyleText(page, newId)).toContain(
			`.${newId}{color:red}`,
		);
	});

	test('Re-signs CSS the editor recompiles when an Admin opens a post', async ({
		admin,
		page,
	}) => {
		const [post] = await restGet<{ id: number }[]>(page, '/wp/v2/posts', {
			slug: 'drift-signed',
			context: 'edit',
		});
		const signed = signRequest(page);
		await admin.editPost(post.id);
		await remountBlocks(page);
		expect((await signed).ok()).toBe(true);
		await waitForSigning(page);
		await savePost(page, post.id);

		await page.goto(`/?p=${post.id}`);
		const style = await blockStyleText(page, 'pcss-drift');
		expect(style).toContain('.pcss-drift{color:red}');
		expect(style).not.toContain('red;');
	});

	test('Keeps theme template CSS after an Admin customizes the template', async ({
		page,
	}) => {
		const route = '/wp/v2/templates/pcss-child//page-customized';
		const template = await restGet<{ content: { raw: string } }>(
			page,
			route,
			{ context: 'edit' },
		);
		const saved = await restPost<{ source: string }>(page, route, {
			content: template.content.raw,
		});
		expect(saved.source).toBe('custom');

		await page.goto('/?pagename=customized');
		await expect(
			page.getByText('From the customized template'),
		).toBeVisible();
		expect(await blockStyleText(page, 'pcss-customized')).toContain(
			'.pcss-customized{color:red}',
		);
	});

	test('Prints theme pattern CSS the editor recompiles when an Admin inserts it', async ({
		admin,
		editor,
		page,
	}) => {
		await admin.createNewPost({ title: 'drift-pattern' });
		await waitForWasm(page);
		await editor.insertBlock({
			name: 'core/pattern',
			attributes: { slug: 'pcss-child/drift-pattern' },
		});
		await expect(
			editor.canvas.getByText('From the drift pattern'),
		).toBeVisible();
		await expect
			.poll(() =>
				editor.canvas
					.locator('style')
					.evaluateAll((styles) =>
						styles.some((style) =>
							style.textContent?.includes(
								'.pcss-drift-pattern{color:red}',
							),
						),
					),
			)
			.toBe(true);
		await waitForSigning(page);
		const postId = await editor.publishPost();

		await page.goto(`/?p=${postId}`);
		expect(await blockStyleText(page, 'pcss-drift-pattern')).toContain(
			'.pcss-drift-pattern{color:red;}',
		);
	});

	test('Prints CSS from a theme template file', async ({ page }) => {
		await page.goto('/?pagename=file-template');
		await expect(page.getByText('From the template file')).toBeVisible();
		expect(await blockStyleText(page, 'pcss-file-template')).toContain(
			'.pcss-file-template{color:red}',
		);
	});

	test('Prints CSS from theme patterns and template parts in an Author post', async ({
		page,
	}) => {
		await page.goto('/?name=author-file-refs');
		await expect(page.getByText('From the pattern file')).toBeVisible();
		await expect(
			page.getByText('From the template part file'),
		).toBeVisible();
		expect(await blockStyleText(page, 'pcss-file-pattern')).toContain(
			'.pcss-file-pattern{color:red}',
		);
		expect(await blockStyleText(page, 'pcss-file-part')).toContain(
			'.pcss-file-part{color:red}',
		);
	});

	test('Prints theme pattern CSS an Author copied into a post', async ({
		page,
	}) => {
		await page.goto('/?name=author-pattern-copy');
		await expect(
			page.getByText('Copied from the pattern file'),
		).toBeVisible();
		expect(await blockStyleText(page, 'pcss-file-pattern')).toContain(
			'.pcss-file-pattern{color:red}',
		);
	});

	test('Ignores CSS from a pattern directory pattern', async ({ page }) => {
		await page.goto('/?name=author-directory-pattern');
		await expect(page.getByText('Copied from the directory')).toBeVisible();
		await expect(
			page.getByText('From the pattern directory'),
		).toBeVisible();
		await expect(page.locator('style[id^="pcss-block-"]')).toHaveCount(0);
	});
});
