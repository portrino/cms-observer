import { expect, test } from '../fixtures';

// relies on the demo seed and its snapshot
test('a calculation can be previewed as printed before it is saved', async ({ page }) => {
    await page.goto('/?q=Kundenportal');
    await page.locator('#projects-results tbody a').first().click();
    await page.waitForURL(/\/projects\/\d+$/);
    await page.goto(`${page.url()}/calculations/new?target=14`);
    const url = page.url();

    const hours = page.locator('#upgrade-positions tbody tr').first().locator('input[name$="[maxHours]"]');
    const dialog = page.getByRole('dialog', { name: 'Preview' });
    const preview = page.frameLocator('iframe[name="upgrade-preview"]');
    const firstRow = preview.locator('#upgrade-positions tbody tr').first();

    // twice: the second one shows the new entry; no name is needed yet
    for (const value of ['7', '9']) {
        await hours.fill(value);
        await page.getByRole('button', { name: 'Preview' }).last().click();
        await expect(firstRow).toContainText(`${value}.00 h`);
        // on paper: light, no wider than the page, without the parts that aren't printed
        expect(await preview.locator('body').evaluate((body) => [getComputedStyle(body).backgroundColor, document.documentElement.scrollWidth - document.documentElement.clientWidth])).toEqual(['rgb(255, 255, 255)', 0]);
        expect(await preview.locator('#upgrade-packages').evaluate((table) => table.getBoundingClientRect().width)).toBeLessThanOrEqual(718);
        await expect(preview.locator('#upgradeProject')).toBeVisible();
        await expect(preview.getByRole('columnheader', { name: 'Minimum' })).toBeHidden();
        await dialog.getByRole('button', { name: 'Close' }).click();
        await expect(dialog).toBeHidden();
    }

    // the form is still there, and saving still works
    expect(page.url()).toBe(url);
    await expect(hours).toHaveValue('9');
    await page.getByLabel('Your name or initials').fill('E2E');
    await page.getByRole('button', { name: 'Save as new version' }).click();
    await page.waitForURL(/calculations\/\d+/);
    await expect(page.locator('#upgrade-positions tbody tr').first()).toContainText('9.00 h');
});
