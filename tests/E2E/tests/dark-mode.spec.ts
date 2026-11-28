import { expect, test } from '../fixtures';

// the demo user keeps the default theme "system", so the browser's dark scheme switches it
test.use({ colorScheme: 'dark' });

test('surfaces follow the dark mode, no white is left', async ({ page }) => {
    for (const path of ['/', '/packages', '/organizations', '/settings/account', '/settings/appearance', '/settings/planning']) {
        await page.goto(path);
        await expect(page.locator('body')).toHaveAttribute('data-bs-theme', 'dark');
        const white = await page.evaluate(() =>
            [...document.querySelectorAll('body *')]
                .filter((element) => element.checkVisibility() && getComputedStyle(element).backgroundColor === 'rgb(255, 255, 255)')
                .map((element) => element.tagName.toLowerCase() + '.' + [...element.classList].join('.')),
        );
        expect(white, path).toEqual([]);
    }
});

test('printing uses the light theme', async ({ page }) => {
    await page.goto('/');
    await page.evaluate(() => dispatchEvent(new Event('beforeprint')));
    await expect(page.locator('body')).toHaveAttribute('data-bs-theme', 'light');
    await page.evaluate(() => dispatchEvent(new Event('afterprint')));
    await expect(page.locator('body')).toHaveAttribute('data-bs-theme', 'dark');
});
