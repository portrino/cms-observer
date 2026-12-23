import { test, expect } from '../fixtures';

test('rows of a calculation can be added and removed before saving', async ({ page, createProject }) => {
    const project = await createProject('e2e-upgrade');
    const token = await page.locator('.alert-warning code').innerText();

    // a report makes the project a TYPO3 13 site with one extension
    const response = await page.request.post('/api/v1/sites/report', {
        headers: { Authorization: `Bearer ${token}` },
        data: {
            coreVersion: '13.4.20', phpVersion: '8.3.14', dbVersion: '10.11.19-MariaDB',
            domains: ['e2e-upgrade.example.test'],
            packages: [{ name: 'news', type: 'extension', title: 'News', version: '12.3.1', active: true }],
        },
    });
    expect(response.status()).toBe(202);

    await page.goto(project.url);
    await page.getByRole('button', { name: 'More actions' }).click();
    await page.getByRole('link', { name: 'Upgrade calculations' }).click();
    await page.getByLabel(/New calculation from TYPO3/).selectOption('14');
    await page.getByRole('button', { name: 'Start' }).click();
    await page.waitForURL(/calculations\/new/);

    // on a phone only the tables scroll sideways, not the page
    await page.setViewportSize({ width: 390, height: 844 });
    await page.reload();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), 'page overflow on a phone').toBe(0);
    await page.setViewportSize({ width: 1280, height: 720 });
    await page.reload();

    const positions = page.locator('#upgrade-positions tbody tr');
    // Core, PHP, Third-party packages, Custom packages, Testing; the package sums can't be removed
    const label = (row) => positions.nth(row).locator('input[name$="[label]"]');
    await expect(positions).toHaveCount(5);
    await expect(positions.nth(2).getByRole('button', { name: 'Remove row' })).toHaveCount(0);
    await positions.nth(1).getByRole('button', { name: 'Remove row' }).click();
    await expect(positions).toHaveCount(4);
    // by keyboard, then back and to the top by dragging
    await positions.nth(3).getByRole('button', { name: /Move row/ }).press('ArrowUp');
    await expect(label(2)).toHaveValue(/^Testing/);
    await positions.nth(2).getByRole('button', { name: /Move row/ }).dragTo(positions.nth(3), { targetPosition: { x: 10, y: 30 } });
    await expect(label(3)).toHaveValue(/^Testing/);
    await positions.nth(3).getByRole('button', { name: /Move row/ }).dragTo(positions.nth(0), { targetPosition: { x: 10, y: 2 } });
    await expect(label(0)).toHaveValue(/^Testing/);
    await expect(label(2)).toHaveValue('Third-party packages');

    const optional = page.locator('#upgrade-calculation-form .card').filter({ has: page.locator('#upgrade-optional') });
    await optional.getByRole('button', { name: 'Add row' }).click();
    await optional.getByRole('button', { name: 'Add row' }).click();
    const optionalRows = page.locator('#upgrade-optional tbody tr');
    await optionalRows.nth(0).locator('input[name$="[label]"]').fill('Content blocks migration');
    await optionalRows.nth(0).locator('input[name$="[maxHours]"]').fill('8');
    await optionalRows.nth(1).getByRole('button', { name: 'Remove row' }).click();

    // at 1600 px with the sidebar open, no section scrolls sideways, and the row actions
    // line up with "Add row" in the card header
    await page.setViewportSize({ width: 1600, height: 1000 });
    for (const section of ['positions', 'packages', 'optional']) {
        const card = page.locator('#upgrade-calculation-form .card').filter({ has: page.locator(`#upgrade-${section}`) });
        const overflow = await card.locator('.table-responsive').evaluate((body) => body.scrollWidth - body.clientWidth);
        expect(overflow, `sideways scrolling of ${section}`).toBe(0);
        const addRow = await card.getByRole('button', { name: 'Add row' }).boundingBox();
        const remove = await card.getByRole('button', { name: 'Remove row' }).first().boundingBox();
        expect(Math.round(remove!.x + remove!.width), `remove button of ${section}`).toBe(Math.round(addRow!.x + addRow!.width));
        const input = await card.locator('tbody .form-control-sm').first().boundingBox();
        expect(remove!.height, `remove button of ${section} as high as the inputs`).toBe(input!.height);
    }

    // collapsed when the settings have default rates, as the demo seed's do
    if (await page.locator('#upgradePricing .accordion-button.collapsed').count()) {
        await page.locator('#upgradePricing .accordion-button').click();
    }
    await page.getByLabel('Hourly rate (EUR)').fill('100');
    await page.getByLabel('Project management (%)').fill('10');
    await page.getByLabel('Your name or initials').fill('E2E');
    // notes are edited in a dialog, the row shows their first line in their color
    const packageRow = page.locator('#upgrade-packages tbody tr').first();
    await packageRow.getByRole('button', { name: 'Edit notes' }).click();
    const dialog = page.getByRole('dialog', { name: 'Notes' });
    // a Markdown editor: typed like a user, with the bold button of its toolbar
    const editor = dialog.locator('.CodeMirror');
    // a package row starts with notes and a color from its TER versions; start from scratch
    await dialog.getByLabel('Color').selectOption('');
    await editor.click();
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.press('Delete');
    await page.keyboard.type('Breaking changes');
    await editor.press('Enter');
    await dialog.getByRole('button', { name: 'Bold' }).click();
    await page.keyboard.type('See the changelog of 13.0');
    // the preview ends with its own button, then the editor takes input again
    const previewButton = dialog.getByRole('button', { name: 'Preview' });
    await expect(previewButton.locator('svg')).toBeVisible();
    await previewButton.click();
    await expect(dialog.locator('.editor-preview-active strong')).toHaveText('See the changelog of 13.0');
    await previewButton.click();
    await editor.click();
    await page.keyboard.press('End');
    await page.keyboard.type('!');
    await expect(editor).toContainText('13.0**!', { useInnerText: true });
    await page.keyboard.press('Backspace');
    const textareaBackground = () => editor.evaluate((element) => getComputedStyle(element).backgroundColor);
    const uncolored = await textareaBackground();
    await dialog.getByLabel('Color').selectOption('warning');
    expect(await textareaBackground(), 'the editor takes the chosen color').not.toBe(uncolored);
    expect(await dialog.getByLabel('Color').evaluate((select) => getComputedStyle(select).backgroundColor), 'the dropdown stays neutral').toBe(uncolored);
    await dialog.getByRole('button', { name: 'Apply' }).click();
    await expect(dialog).toBeHidden();
    const preview = packageRow.getByRole('button', { name: 'Edit notes' });
    await expect(preview).toHaveText('Breaking changes');
    await expect(preview).toHaveClass(/upgrade-note-warning/);

    // the package sums among the positions follow the hours of their section
    await packageRow.locator('input[name$="[maxHours]"]').fill('3');
    await expect(page.getByLabel('Max hours of Third-party packages')).toHaveValue('3.00');
    await expect(page.getByLabel('Min hours of Third-party packages')).toHaveValue('3.00');

    // a package row moves to the other package section and back, its hours with it; not to the positions
    const ownRows = page.locator('#upgrade-own-packages tbody tr');
    const ownCard = page.locator('#upgrade-calculation-form .card').filter({ has: page.locator('#upgrade-own-packages') });
    const handle = (rows) => rows.first().getByRole('button', { name: /Move row/ });
    const packageRows = page.locator('#upgrade-packages tbody tr');
    await expect(ownRows).toHaveCount(0);
    await handle(packageRows).dragTo(positions.nth(0));
    await expect(packageRows).toHaveCount(1);
    await handle(packageRows).dragTo(ownCard.locator('thead'));
    await expect(ownRows).toHaveCount(1);
    await expect(packageRows).toHaveCount(0);
    await expect(page.getByLabel('Max hours of Custom packages')).toHaveValue('3.00');
    await expect(page.getByLabel('Max hours of Third-party packages')).toHaveValue('0.00');
    await handle(ownRows).press('ArrowUp');
    await expect(packageRows).toHaveCount(1);
    await expect(handle(packageRows)).toBeFocused();
    await handle(packageRows).press('ArrowDown');
    await expect(ownRows).toHaveCount(1);
    const names = await ownRows.locator('[name]').evaluateAll((fields) => fields.map((field) => field.getAttribute('name')));
    expect(names.filter((name) => !name!.startsWith('upgrade_calculation_version[own-packages]['))).toEqual([]);

    // pricing applies to the whole calculation: it comes before all sections
    const pricing = await page.locator('#upgradePricing').boundingBox();
    const firstSection = await page.locator('#upgrade-positions').boundingBox();
    expect(pricing!.y, 'pricing above the positions').toBeLessThan(firstSection!.y);

    // "Final version?" sits right of the save button, on its line
    const final = await page.getByLabel('Final version?').boundingBox();
    const save = await page.getByRole('button', { name: 'Save as new version' }).boundingBox();
    expect(Math.abs((final!.y + final!.height / 2) - (save!.y + save!.height / 2))).toBeLessThan(4);
    expect(final!.x).toBeGreaterThan(save!.x + save!.width);
    const hint = await page.getByText('Marks the version sent to the customer').boundingBox();
    expect(hint!.x, 'hint right of the checkbox').toBeGreaterThan(final!.x + final!.width);
    expect(Math.abs((hint!.y + hint!.height / 2) - (save!.y + save!.height / 2)), 'hint on the line of the save button').toBeLessThan(6);

    await page.getByRole('button', { name: 'Save as new version' }).click();

    await expect(page.locator('#upgrade-positions tbody tr')).toHaveCount(4);
    await expect(page.locator('#upgrade-positions tbody tr').first()).toContainText('Testing');
    await expect(page.locator('#upgrade-optional')).toContainText('Content blocks migration');
    await expect(page.locator('#upgradeTotals')).toContainText('Optional, incl. project management');
    await expect(page.locator('#upgrade-own-packages')).toContainText('news');
    await expect(page.locator('#upgrade-own-packages td.table-warning strong')).toHaveText('See the changelog of 13.0');

    // refreshing is an option of the edit button
    await page.getByRole('button', { name: 'More ways to edit' }).click();
    await expect(page.getByRole('link', { name: 'Refresh from report' })).toBeVisible();
    await page.keyboard.press('Escape');
    const edit = await page.getByRole('link', { name: 'Edit', exact: true }).boundingBox();
    const toggle = await page.getByRole('button', { name: 'More ways to edit' }).boundingBox();
    // Bootstrap's button group overlaps the borders by 1px
    expect(Math.abs(toggle!.x - (edit!.x + edit!.width)), 'split button: the toggle sits right next to "Edit"').toBeLessThanOrEqual(1);

    // printed like paper: white, no page padding, cards without frame, the changelog as a table
    await page.emulateMedia({ media: 'print' });
    const printed = await page.evaluate(() => {
        const card = getComputedStyle(document.querySelector('#upgradeTotals').closest('.card'));
        return {
            body: getComputedStyle(document.body).backgroundColor,
            main: getComputedStyle(document.querySelector('.app-main')).padding,
            card: [card.boxShadow, card.borderTopLeftRadius, card.borderTopWidth],
            changelog: getComputedStyle(document.querySelector('#upgradeChangelog')).display,
            sidebar: getComputedStyle(document.querySelector('.sidebar')).display,
        };
    });
    expect(printed).toEqual({ body: 'rgb(255, 255, 255)', main: '0px', card: ['none', '0px', '0px'], changelog: 'table', sidebar: 'none' });
    // the head names the project; the version is only listed in the changelog
    await expect(page.locator('#upgradeProject')).toBeVisible();
    await expect(page.locator('#upgradeProject')).toContainText(project.name);
    await expect(page.getByText(/^\s*Version of /)).toBeHidden();
    await expect(page.locator('#upgrade-own-packages').getByRole('columnheader', { name: 'By' })).toBeHidden();
    await page.emulateMedia({ media: 'screen' });
});

// relies on the TER versions of news and pagelist in the demo snapshot: their notes differ in length
test('the columns of both package sections line up', async ({ page, createProject }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    const project = await createProject('e2e-upgrade-columns');
    expect((await page.request.post('/api/v1/sites/report', {
        headers: { Authorization: `Bearer ${project.token}` },
        data: {
            coreVersion: '13.4.20', phpVersion: '8.3.14', dbVersion: '10.11.19-MariaDB', domains: ['e2e-upgrade-columns.example.test'],
            packages: [
                { name: 'news', type: 'extension', title: 'News', version: '12.3.1', active: true },
                { name: 'pagelist', type: 'extension', title: 'Page List', version: '3.8.0', active: true },
            ],
        },
    })).status()).toBe(202);
    await page.goto(`${project.url}/calculations/new?target=14`);
    // the last third-party package moves down into the custom packages
    await page.locator('#upgrade-packages tbody tr').last().getByRole('button', { name: /Move row/ }).press('ArrowDown');
    await expect(page.locator('#upgrade-own-packages tbody tr')).toHaveCount(1);

    const edges = (section: string) => page.locator(`#upgrade-${section} thead th`).evaluateAll((cells) => cells.map((cell) => Math.round(cell.getBoundingClientRect().x)));
    expect(await edges('own-packages')).toEqual(await edges('packages'));
});
