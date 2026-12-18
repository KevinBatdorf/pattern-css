import type { Page, PlaywrightWorkerArgs, TestInfo } from '@playwright/test';
import { expect } from '@wordpress/e2e-test-utils-playwright';

// Playwright's text matchers skip what's inside <style>.
export const blockStyleText = (page: Page, classId: string) =>
	page.locator(`style[id="pcss-block-${classId}-inline-css"]`).textContent();

const restNonce = async (page: Page) =>
	(
		await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')
	).text();

// requestUtils.rest() looks up the REST root on WP_BASE_URL, not this project's port.
export const restGet = async <T>(
	page: Page,
	route: string,
	params: Record<string, string>,
) => {
	const response = await page.request.get('/', {
		params: { rest_route: route, ...params },
		headers: { 'X-WP-Nonce': await restNonce(page) },
	});
	expect(response.ok(), await response.text()).toBe(true);
	return (await response.json()) as T;
};

export const restPost = async <T>(
	page: Page,
	route: string,
	data: Record<string, unknown>,
) => {
	const response = await page.request.post('/', {
		params: { rest_route: route },
		headers: { 'X-WP-Nonce': await restNonce(page) },
		data,
	});
	expect(response.ok(), await response.text()).toBe(true);
	return (await response.json()) as T;
};

export const waitForWasm = async (page: Page) => {
	await expect(async () => {
		const ready = await page.evaluate(() => !!window.patternCss?.transform);
		expect(ready).toBe(true);
	}).toPass({ timeout: 15000 });
};

export const signRequest = (page: Page) =>
	page.waitForResponse(
		(response) =>
			decodeURIComponent(response.url()).includes(
				'pattern-css/v1/sign',
			) && response.request().method() === 'POST',
	);

// Pattern CSS only recompiles blocks that mount after its compiler has loaded.
export const remountBlocks = async (page: Page) => {
	await waitForWasm(page);
	await page.waitForFunction(
		() => window.wp.data.select('core/block-editor').getBlocks().length > 0,
	);
	await page.evaluate(() => {
		const content = window.wp.data
			.select('core/editor')
			.getEditedPostContent();
		window.wp.data
			.dispatch('core/editor')
			.resetEditorBlocks(window.wp.blocks.parse(content));
	});
};

export const blockAttribute = (page: Page, index: number, name: string) =>
	page.evaluate(
		([index, name]) =>
			window.wp.data.select('core/block-editor').getBlocks()[index]
				.attributes[name],
		[index, name] as const,
	);

// Saving stays locked while the panel waits for a signature.
export const waitForSigning = (page: Page) =>
	expect
		.poll(() =>
			page.evaluate(() =>
				window.wp.data.select('core/editor').isPostSavingLocked(),
			),
		)
		.toBe(false);

export const savePost = async (page: Page, postId: number) => {
	const saved = page.waitForResponse(
		(response) =>
			response.url().includes(`posts/${postId}`) &&
			response.request().method() === 'POST',
	);
	await page
		.getByRole('region', { name: 'Editor top bar' })
		.getByRole('button', { name: 'Save', exact: true })
		.click();
	expect((await saved).ok()).toBe(true);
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
