import type { Page } from '@playwright/test';
import { expect, test } from '@wordpress/e2e-test-utils-playwright';

const pcssStyles = 'style[id^="pcss-block-"]';

// Playwright's text matchers skip what's inside <style>.
const blockStyleText = (page: Page, classId: string) =>
	page.locator(`style[id="pcss-block-${classId}-inline-css"]`).textContent();

// requestUtils.rest() looks up the REST root on WP_BASE_URL, not this project's port.
async function restGet<T>(
	page: Page,
	route: string,
	params: Record<string, string>,
) {
	const nonce = await page.request.get(
		'/wp-admin/admin-ajax.php?action=rest-nonce',
	);
	const response = await page.request.get('/', {
		params: { rest_route: route, ...params },
		headers: { 'X-WP-Nonce': await nonce.text() },
	});
	expect(response.ok()).toBe(true);
	return (await response.json()) as T;
}

async function expectNoInjectedScript(page: Page) {
	const injected = await page.evaluate(
		() => 'pcssXss' in window || 'pcssXssUpper' in window,
	);
	expect(injected).toBe(false);
}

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

	test('Drops Pattern CSS from a block widget saved without edit_css', async ({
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
			.find((c) => c.includes('Themer widget'));
		expect(content).toBeDefined();
		expect(content).not.toContain('pcss');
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
