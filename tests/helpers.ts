import type { Locator } from '@playwright/test';

// Focusing the example CSS moves the cursor a frame later, which can land in the middle of a fill.
export const fillCss = async (textarea: Locator, css: string) => {
	await textarea.focus();
	await textarea.evaluate(
		() =>
			new Promise((resolve) =>
				requestAnimationFrame(() => requestAnimationFrame(resolve)),
			),
	);
	await textarea.fill(css);
};
