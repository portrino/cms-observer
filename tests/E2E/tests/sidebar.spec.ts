import { expect, test } from '../fixtures';

test('sidebar collapse survives a page load', async ({ page }) => {
    const body = page.locator('body');
    const closeIcon = page.locator('.sidebar-toggle .sidebar-icon-close');
    const openIcon = page.locator('.sidebar-toggle .sidebar-icon-open');
    await expect(body).not.toHaveClass(/sidebar-collapsed/);
    await expect(closeIcon).toBeVisible();
    await expect(openIcon).toBeHidden();

    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
    await expect(body).toHaveClass(/sidebar-collapsed/);
    // the icon shows what the next click does
    await expect(openIcon).toBeVisible();
    await expect(closeIcon).toBeHidden();

    await page.reload();
    await expect(body).toHaveClass(/sidebar-collapsed/);
    await expect(openIcon).toBeVisible();
});

test('the user menu sits at the bottom of the sidebar, also when collapsed', async ({ page }) => {
    const settings = page.getByRole('link', { name: 'Settings', exact: true });

    await page.getByRole('button', { name: 'User menu' }).click();
    await expect(settings).toBeVisible();
    await page.keyboard.press('Escape');

    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
    await page.getByRole('button', { name: 'User menu' }).click();
    // opens beyond the narrow sidebar instead of being cut off by it
    await expect(settings).toBeInViewport({ ratio: 1 });
    await settings.click();
    await page.waitForURL('/settings/account');

    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
});

test('the brand opens the system information, also when collapsed', async ({ page }) => {
    const brand = page.getByRole('button', { name: 'System information' });
    const menu = page.locator('.system-info');

    await brand.click();
    await expect(menu.getByText('Application context')).toBeVisible();
    await expect(menu).toBeInViewport({ ratio: 1 });
    await page.keyboard.press('Escape');

    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
    // only the name goes, the logo stays
    await expect(brand.locator('img')).toBeVisible();
    await expect(brand.getByText('CMS Observer')).toBeHidden();
    await brand.click();
    // opens beyond the narrow sidebar instead of being cut off by it
    await expect(menu).toBeInViewport({ ratio: 1 });
    await page.keyboard.press('Escape');

    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
});

test('the filters stay in view while scrolling', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 400 });
    // the longest list, the demo seed's packages, so there is something to scroll
    await page.goto('/packages');
    const filters = page.locator('.page-filters');
    const lineOpacity = () => filters.evaluate((el) => getComputedStyle(el, '::after').opacity);
    // the line below them only shows once they stick
    expect(await lineOpacity()).toBe('0');
    await page.mouse.wheel(0, 2000);

    await expect.poll(lineOpacity).toBe('1');
    await expect(page.getByRole('searchbox', { name: 'Search' })).toBeInViewport();
    await expect(page.getByRole('heading', { name: 'Packages across all projects' })).toBeInViewport();
    // the line reaches beyond the page edges, but must not make the page scroll sideways
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(1280);
});
