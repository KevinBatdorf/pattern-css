import type { Page } from '@playwright/test';
import {
	expect,
	type RequestUtils,
	test,
} from '@wordpress/e2e-test-utils-playwright';

const blockStyle = (page: Page, id: string) =>
	page.locator(`style#pcss-block-${id}-inline-css`);
// Notices are also copied into a hidden screen reader region.
const authorWarning = (page: Page) =>
	page
		.getByText("The Pattern CSS here won't show")
		.and(page.locator(':not(.a11y-speak-region)'));
const postId = async (requestUtils: RequestUtils, slug: string) => {
	const response = await requestUtils.request.get('/', {
		params: { rest_route: '/wp/v2/posts', slug },
	});
	const [post] = await response.json();
	return post.id as number;
};

test.beforeAll(async ({ requestUtils }) => {
	// The server answers before the blueprint finishes creating the fixtures.
	await expect
		.poll(
			async () =>
				(await requestUtils.request.get('/?name=setup-done')).status(),
			{ timeout: 60000 },
		)
		.toBe(200);
});

test.beforeEach(async ({ requestUtils }) => {
	await requestUtils.login();
});

test.describe('Pattern CSS (security)', () => {
	test('Prints Pattern CSS from an Admin post, closing style tags escaped', async ({
		page,
	}) => {
		await page.goto('/?name=admin-post');
		await expect(blockStyle(page, 'pcss-admin')).toHaveCount(1);
		await expect(page.getByText('Admin CSS')).toHaveCSS(
			'color',
			'rgb(1, 2, 3)',
		);
		await expect(blockStyle(page, 'pcss-tag')).toHaveCount(1);
		await expect(blockStyle(page, 'pcss-tag-upper')).toHaveCount(1);
		expect(await page.evaluate(() => 'pcssXss' in window)).toBe(false);
	});

	test('Ignores Pattern CSS in an Author post but keeps the template CSS', async ({
		page,
	}) => {
		await page.goto('/?name=author-post');
		await expect(page.getByText('Author CSS')).toBeVisible();
		await expect(blockStyle(page, 'pcss-author')).toHaveCount(0);
		await expect(blockStyle(page, 'pcss-footer')).toHaveCount(1);
	});

	test('Ignores Pattern CSS in a Contributor post an Admin previews', async ({
		page,
	}) => {
		await page.goto('/?p=9002&preview=true');
		await expect(page.getByText('Contributor CSS')).toBeVisible();
		await expect(blockStyle(page, 'pcss-contributor')).toHaveCount(0);
	});

	test('Ignores Pattern CSS in an Author synced pattern on an Admin post', async ({
		page,
	}) => {
		await page.goto('/?name=admin-pattern');
		await expect(page.getByText('Author pattern')).toBeVisible();
		await expect(blockStyle(page, 'pcss-pattern')).toHaveCount(0);
	});

	test('Ignores Pattern CSS in Author excerpts listed on an Admin post', async ({
		page,
	}) => {
		await page.goto('/?name=admin-excerpts');
		await expect(page.getByText('Author CSS')).toBeVisible();
		await expect(blockStyle(page, 'pcss-author')).toHaveCount(0);
	});

	test('Prints Pattern CSS from an Admin synced pattern in an Author post', async ({
		page,
	}) => {
		await page.goto('/?name=author-with-admin-pattern');
		await expect(page.locator('.pcss-admin-pattern')).toHaveCSS(
			'color',
			'rgb(7, 8, 9)',
			{ timeout: 10000 },
		);
		await expect(blockStyle(page, 'pcss-beside-pattern')).toHaveCount(0);
	});

	for (const [name, slug, id] of [
		['wrapped in a synced pattern block', 'author-wrapped', 'pcss-wrapped'],
		[
			"wrapped in an Admin's synced pattern",
			'author-wrapped-pattern',
			'pcss-wrapped-pattern',
		],
		[
			"wrapped in an Admin's empty synced pattern",
			'author-wrapped-empty',
			'pcss-wrapped-empty',
		],
		[
			'placed after a synced pattern',
			'author-after-pattern',
			'pcss-after-pattern',
		],
		[
			'rendered again by nested Query Loops',
			'author-nested-loops',
			'pcss-nested',
		],
	]) {
		test(`Ignores Pattern CSS in an Author post ${name}`, async ({
			page,
		}) => {
			await page.goto(`/?name=${slug}`);
			await expect(blockStyle(page, 'pcss-footer')).toHaveCount(1);
			await expect(blockStyle(page, id)).toHaveCount(0);
		});
	}

	test('Ignores Pattern CSS in Author posts a Latest Posts block shows in full', async ({
		page,
	}) => {
		await page.goto('/?name=admin-latest');
		await expect(blockStyle(page, 'pcss-footer')).toHaveCount(1);
		await expect(blockStyle(page, 'pcss-author')).toHaveCount(0);
	});

	test('Ignores Pattern CSS hidden in an Author image description an Admin crops', async ({
		page,
	}) => {
		await page.goto('/?attachment_id=9100');
		await expect(page.getByText('Logo description')).toBeVisible();
		await expect(blockStyle(page, 'pcss-description')).toHaveCount(0);
	});

	test('Ignores Pattern CSS hidden in an Author post title an Admin embeds', async ({
		page,
	}) => {
		await page.goto('/?name=admin-embed');
		await expect(
			page.locator('blockquote.wp-embedded-content'),
		).toHaveCount(1);
		await expect(blockStyle(page, 'pcss-title')).toHaveCount(0);
	});

	test('Ignores Pattern CSS hidden in an Author image caption an Admin inserts', async ({
		page,
	}) => {
		await page.goto('/?name=admin-caption');
		await expect(page.getByText('Photo by the author')).toBeVisible();
		await expect(blockStyle(page, 'pcss-caption')).toHaveCount(0);
	});

	test('Warns in the editor until the author is someone who can use Pattern CSS', async ({
		admin,
		page,
		requestUtils,
	}) => {
		await admin.editPost(await postId(requestUtils, 'author-post'));
		await expect(authorWarning(page)).toBeVisible();
		await page.evaluate(() =>
			window.wp.data.dispatch('core/editor').editPost({ author: 1 }),
		);
		await expect(authorWarning(page)).toHaveCount(0);
	});

	test('No editor warning on an Admin post', async ({
		admin,
		page,
		requestUtils,
	}) => {
		const id = await postId(requestUtils, 'admin-post');
		const checked = page.waitForResponse(/can-edit-css/);
		await admin.editPost(id);
		expect(await (await checked).json()).toEqual({ canEditCss: true });
		await expect(authorWarning(page)).toHaveCount(0);
	});

	test("No editor warning on an Author post holding only an Admin's synced pattern", async ({
		admin,
		editor,
		page,
		requestUtils,
	}) => {
		const id = await postId(requestUtils, 'author-only-admin-pattern');
		let checked = false;
		page.on('request', (request) => {
			if (request.url().includes('can-edit-css')) checked = true;
		});
		await admin.editPost(id);
		await expect(editor.canvas.getByText('Admin pattern')).toBeVisible();
		await expect(authorWarning(page)).toHaveCount(0);
		expect(checked).toBe(false);
	});

	test('Warns in the site editor on an Author page and an Author synced pattern', async ({
		admin,
		page,
	}) => {
		for (const [postType, postId] of [
			['page', '9301'],
			['wp_block', '9302'],
		]) {
			await admin.visitSiteEditor({ postType, postId, canvas: 'edit' });
			await expect(authorWarning(page)).toBeVisible();
		}
	});

	test("No site editor warning on an Admin's synced pattern", async ({
		admin,
		page,
	}) => {
		const checked = page.waitForResponse(/can-edit-css/);
		await admin.visitSiteEditor({
			postType: 'wp_block',
			postId: '9303',
			canvas: 'edit',
		});
		expect(await (await checked).json()).toEqual({ canEditCss: true });
		await expect(authorWarning(page)).toHaveCount(0);
	});

	test('No site editor warning on a template part', async ({
		admin,
		editor,
		page,
		requestUtils,
	}) => {
		const response = await requestUtils.request.get('/', {
			params: { rest_route: '/wp/v2/posts', slug: 'active-theme' },
		});
		const [{ title }] = await response.json();
		let checked = false;
		page.on('request', (request) => {
			if (request.url().includes('can-edit-css')) checked = true;
		});
		await admin.visitSiteEditor({
			postType: 'wp_template_part',
			postId: `${title.rendered}//footer`,
			canvas: 'edit',
		});
		await expect(editor.canvas.getByText('Admin footer')).toBeVisible();
		await expect(authorWarning(page)).toHaveCount(0);
		expect(checked).toBe(false);
	});

	test('No warning on the widgets screen', async ({ admin, page }) => {
		let checked = false;
		page.on('request', (request) => {
			if (request.url().includes('can-edit-css')) checked = true;
		});
		await admin.visitAdminPage('widgets.php');
		// WordPress 6.7 starts with the widget area collapsed.
		await expect(page.getByText('Widget CSS')).toBeAttached();
		await expect
			.poll(() => page.evaluate(() => Boolean(window.patternCss)))
			.toBe(true);
		await expect(authorWarning(page)).toHaveCount(0);
		expect(checked).toBe(false);
	});
});
