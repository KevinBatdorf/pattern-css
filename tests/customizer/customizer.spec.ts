import { expect, test } from '@wordpress/e2e-test-utils-playwright';
import { blockStyleText, warmUp } from '../helpers';

test.beforeAll(warmUp);

test.beforeEach(async ({ requestUtils }) => {
	await requestUtils.login();
});

test.describe('Pattern CSS (Customizer)', () => {
	test('Drops widget CSS a Themer drafted when an Admin publishes the changeset', async ({
		page,
	}) => {
		await page.goto('/');
		await expect(page.getByText('Themer draft')).toBeVisible();
		await expect(
			page.locator('style[id="pcss-block-pcss-themer-inline-css"]'),
		).toHaveCount(0);
	});

	test('Keeps the Admin widget CSS and block settings when a Themer publishes the draft', async ({
		page,
	}) => {
		await page.goto('/');
		await expect(
			page.locator('h3.has-text-align-center', {
				hasText: 'Admin heading',
			}),
		).toBeVisible();
		expect(await blockStyleText(page, 'pcss-admin')).toContain(
			'.pcss-admin{color:red}',
		);
		expect(await blockStyleText(page, 'pcss-admin-draft')).toContain(
			'.pcss-admin-draft{color:red}',
		);
	});
});
