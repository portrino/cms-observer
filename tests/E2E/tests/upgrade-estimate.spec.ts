import { expect, test } from '../fixtures';

// relies on the TER versions of news in the demo snapshot
test('the estimate of a package in another project can be taken over', async ({ page, createProject }) => {
    await page.setViewportSize({ width: 1600, height: 1000 });
    const report = (project, host: string) => page.request.post('/api/v1/sites/report', {
        headers: { Authorization: `Bearer ${project.token}` },
        data: {
            coreVersion: '13.4.20', phpVersion: '8.3.14', dbVersion: '10.11.19-MariaDB', domains: [host],
            packages: [{ name: 'news', type: 'extension', title: 'News', version: '12.3.1', active: true }],
        },
    });
    const newsRow = page.locator('#upgrade-packages tbody tr').filter({ has: page.locator('input[value="georgringer/news"]') });

    const estimated = await createProject('e2e-estimate-source');
    expect((await report(estimated, 'e2e-estimate-source.example.test')).status()).toBe(202);
    await page.goto(`${estimated.url}/calculations/new?target=14`);
    await newsRow.locator('input[name$="[minHours]"]').fill('3');
    await newsRow.locator('input[name$="[maxHours]"]').fill('5');
    await newsRow.getByRole('button', { name: 'Edit notes' }).click();
    const dialog = page.getByRole('dialog', { name: 'Notes' });
    await dialog.getByLabel('Color').selectOption('danger');
    await dialog.locator('.CodeMirror').click();
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.type('Templates of the list view');
    await dialog.getByRole('button', { name: 'Apply' }).click();
    await page.getByLabel('Your name or initials').fill('JD');
    await page.getByRole('button', { name: 'Save as new version' }).click();
    await expect(page).toHaveURL(/calculations\/\d+/);

    const project = await createProject('e2e-estimate');
    expect((await report(project, 'e2e-estimate.example.test')).status()).toBe(202);
    await page.goto(`${project.url}/calculations/new?target=14`);
    const hint = newsRow.locator('.upgrade-estimate');
    // the parallel run of the other color scheme may have saved the same estimate a moment later
    await expect(hint).toContainText(/Estimate from\s+e2e-estimate-source-\d+:\s+3–5 h/);

    // across the whole row below its fields, without scrolling sideways at 1600 px or on a phone
    const box = async (locator) => (await locator.boundingBox())!;
    const [hintBox, minHours, label, notesField] = await Promise.all([hint, newsRow.locator('input[name$="[minHours]"]'), newsRow.locator('input[name$="[label]"]'), newsRow.getByRole('button', { name: 'Edit notes' })].map(box));
    // closer to its own fields than to the next row
    const rowBox = await box(newsRow);
    const above = hintBox.y - (minHours.y + minHours.height);
    expect(above, 'below the fields').toBeGreaterThanOrEqual(0);
    expect(above, 'close to the fields').toBeLessThanOrEqual(3);
    expect(rowBox.y + rowBox.height - (hintBox.y + hintBox.height), 'room to the next row').toBeGreaterThanOrEqual(7);
    expect(Math.round(hintBox.x), 'from the package field').toBe(Math.round(label.x));
    expect(Math.round(hintBox.x + hintBox.width), 'up to the notes field').toBe(Math.round(notesField.x + notesField.width));
    expect(await hint.getByRole('button', { name: 'Compare and take over' }).evaluate((button) => button.scrollWidth - button.clientWidth), 'the button as wide as its text').toBe(0);
    const card = page.locator('#upgrade-calculation-form .card').filter({ has: page.locator('#upgrade-packages') });
    expect(await card.locator('.table-responsive').evaluate((body) => body.scrollWidth - body.clientWidth), 'sideways scrolling of the packages').toBe(0);
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), 'page overflow on a phone').toBe(0);
    await page.setViewportSize({ width: 1600, height: 1000 });

    // the dialog compares, and only "Take over" in it changes the row
    const compare = page.getByRole('dialog', { name: /Compare and take over/ });
    await hint.getByRole('button', { name: 'Compare and take over' }).click();
    await expect(compare).toContainText('georgringer/news');
    const field = (name: string) => compare.locator(`tr[data-field="${name}"]`);
    await expect(field('notes').locator('td').nth(1)).toHaveText('Templates of the list view');
    await expect(field('notes')).toHaveClass(/upgrade-estimate-differs/);
    await expect(field('installedVersion'), 'same version in both').not.toHaveClass(/upgrade-estimate-differs/);
    await compare.getByRole('button', { name: 'Cancel' }).click();
    await expect(compare).toBeHidden();
    await expect(newsRow.locator('input[name$="[maxHours]"]')).not.toHaveValue('5');

    const notes = newsRow.getByRole('button', { name: 'Edit notes' });
    const ownNotes = await notes.textContent();
    await hint.getByRole('button', { name: 'Compare and take over' }).click();
    await compare.getByRole('button', { name: 'Take over hours only' }).click();
    await expect(compare).toBeHidden();
    await expect(hint).toHaveCount(0);
    await expect(newsRow.locator('input[name$="[minHours]"]')).toHaveValue('3');
    await expect(newsRow.locator('input[name$="[maxHours]"]')).toHaveValue('5');
    await expect(notes).toHaveText(ownNotes!);
    // the sums follow, as if typed
    await expect(page.getByLabel('Max hours of Third-party packages')).toHaveValue('5.00');

    // nothing saved: the hint is back, this time with the notes
    await page.reload();
    await hint.getByRole('button', { name: 'Compare and take over' }).click();
    await compare.getByRole('button', { name: 'Take over hours + notes' }).click();
    await expect(compare).toBeHidden();
    await expect(newsRow.locator('input[name$="[maxHours]"]')).toHaveValue('5');
    await expect(notes).toHaveText('Templates of the list view');
    await expect(notes).toHaveClass(/upgrade-note-danger/);
});
