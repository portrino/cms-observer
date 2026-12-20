import { expect, test } from '../fixtures';

for (const [cms, project] of [['TYPO3', 'Kundenportal'], ['WordPress', 'Bergblick Tourismus – Shop']] as const) {
    test(`the columns line up in the server and the package table of a ${cms} project`, async ({ page }) => {
        await page.setViewportSize({ width: 1600, height: 900 });
        await page.goto(`/?q=${encodeURIComponent(project)}`);
        await page.locator('#projects-results tbody a').first().click();
        await page.waitForURL(/\/projects\/\d+$/);
        await page.goto(`${page.url()}/upgrade-check`);

        const columns = (table: string) => page.locator(`${table} th`).evaluateAll((cells) => cells.map((cell) => Math.round(cell.getBoundingClientRect().left)));
        const server = await columns('#upgradeCheckServer');
        expect(server.length).toBeGreaterThan(2);
        expect(await columns('#upgradeCheck')).toEqual(server);

        const overflowing = await page.locator('.upgrade-check-table td').evaluateAll((cells) => cells.filter((cell) => cell.scrollWidth > cell.clientWidth).map((cell) => cell.textContent?.trim()));
        expect(overflowing).toEqual([]);
    });
}
