import { expect, test } from '../fixtures';

// relies on the demo seed and its snapshot, with the breaking commits of its packages in the notes
test('a printed calculation stays within the page', async ({ page }) => {
    await page.goto('/?q=Kundenportal');
    await page.locator('#projects-results tbody a').first().click();
    await page.waitForURL(/\/projects\/\d+$/);
    await page.goto(`${page.url()}/calculations/new?target=14`);
    await page.getByLabel('Your name or initials').fill('E2E');
    await page.getByRole('button', { name: 'Save as new version' }).click();
    await page.waitForURL(/calculations\/\d+/);

    await page.emulateMedia({ media: 'print' });
    // A4 with 1 cm margins
    await page.setViewportSize({ width: 718, height: 1000 });
    const table = page.locator('#upgrade-packages');
    expect(await table.evaluate((element) => Math.round(element.getBoundingClientRect().right))).toBeLessThanOrEqual(718);
    await expect(table.getByRole('columnheader', { name: 'Minimum' })).toBeHidden();
});
