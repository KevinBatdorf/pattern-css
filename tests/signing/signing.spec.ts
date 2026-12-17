import { expect, test } from '@wordpress/e2e-test-utils-playwright';
import { blockStyleText, restGet, warmUp } from '../helpers';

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
