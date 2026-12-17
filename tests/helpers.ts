import type { Page, PlaywrightWorkerArgs, TestInfo } from '@playwright/test';
import { expect } from '@wordpress/e2e-test-utils-playwright';

// Playwright's text matchers skip what's inside <style>.
export const blockStyleText = (page: Page, classId: string) =>
	page.locator(`style[id="pcss-block-${classId}-inline-css"]`).textContent();

// requestUtils.rest() looks up the REST root on WP_BASE_URL, not this project's port.
export const restGet = async <T>(
	page: Page,
	route: string,
	params: Record<string, string>,
) => {
	const nonce = await page.request.get(
		'/wp-admin/admin-ajax.php?action=rest-nonce',
	);
	const response = await page.request.get('/', {
		params: { rest_route: route, ...params },
		headers: { 'X-WP-Nonce': await nonce.text() },
	});
	expect(response.ok()).toBe(true);
	return (await response.json()) as T;
};

// A fresh Playground server answers some parallel requests with a 500 until it has warmed up.
export const warmUp = async (
	{ playwright }: PlaywrightWorkerArgs,
	testInfo: TestInfo,
) => {
	const request = await playwright.request.newContext({
		baseURL: testInfo.project.use.baseURL,
	});
	for (let round = 0; round < 3; round++) {
		await Promise.all(
			Array.from({ length: 12 }, () =>
				request.get('/').catch(() => null),
			),
		);
	}
	await request.dispose();
};
