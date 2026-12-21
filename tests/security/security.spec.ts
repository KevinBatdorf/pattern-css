import type { Page } from '@playwright/test';
import { expect, test } from '@wordpress/e2e-test-utils-playwright';

const blockStyle = (page: Page, id: string) =>
	page.locator(`style#pcss-block-${id}-inline-css`);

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
});
