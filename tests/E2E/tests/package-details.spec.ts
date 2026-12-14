import { expect, test } from '../fixtures';

// relies on the WordPress.org data of the demo snapshot: wordpress-seo has a description of several thousand characters
test('package details cut a long description and show every source link with an icon', async ({ page, createProject }) => {
    await page.setViewportSize({ width: 1600, height: 900 });
    const project = await createProject('e2e-package-details', 'WordPress');
    const response = await page.request.post('/api/v1/sites/report', {
        headers: { Authorization: `Bearer ${project.token}` },
        data: {
            coreVersion: '6.8.1', phpVersion: '8.3.14', dbVersion: '10.11.9-MariaDB', domains: ['e2e-package-details.example.test'],
            packages: [{ name: 'wordpress-seo', title: 'Yoast SEO', version: '25.0', active: true, composerName: 'wpackagist-plugin/wordpress-seo', type: 'plugin' }],
        },
    });
    expect(response.status()).toBe(202);

    await page.goto(project.url);
    await page.getByRole('button', { name: /wordpress-seo/ }).click();
    const details = page.locator('.accordion-collapse.show');

    const description = details.locator('.package-description');
    await expect(description).toBeVisible();
    const clamp = await description.evaluate((el) => ({
        height: el.clientHeight,
        fullHeight: el.scrollHeight,
        lineHeight: parseFloat(getComputedStyle(el).lineHeight),
    }));
    expect(clamp.height).toBeLessThanOrEqual(3 * clamp.lineHeight + 1);
    expect(clamp.fullHeight).toBeGreaterThan(clamp.height);

    await expect(details.locator('.package-meta dt')).toHaveText(['Composer', 'Links']);
    await expect(details.locator('.package-meta dd code')).toHaveText('wpackagist-plugin/wordpress-seo');
    const links = details.locator('.package-links a');
    await expect(links).toHaveText(['WordPress.org', 'Repository']);
    for (const link of await links.all()) {
        await expect(link.locator('svg')).toHaveCount(1);
    }
});

// relies on the Wordfence data of the demo snapshot: wordpress-seo 1.0 is affected by several known vulnerabilities
test('package details list the known vulnerabilities in an alert above the version table', async ({ page, createProject }) => {
    await page.setViewportSize({ width: 1600, height: 900 });
    const project = await createProject('e2e-package-vulnerability', 'WordPress');
    const response = await page.request.post('/api/v1/sites/report', {
        headers: { Authorization: `Bearer ${project.token}` },
        data: {
            coreVersion: '6.8.1', phpVersion: '8.3.14', dbVersion: '10.11.9-MariaDB', domains: ['e2e-package-vulnerability.example.test'],
            packages: [{ name: 'wordpress-seo', title: 'Yoast SEO', version: '1.0', active: true, type: 'plugin' }],
        },
    });
    expect(response.status()).toBe(202);

    await page.goto(project.url);
    await page.getByRole('button', { name: /wordpress-seo/ }).click();
    const details = page.locator('.accordion-collapse.show');

    // one alert listing every vulnerability, each linked to its record
    const alert = details.locator('.alert-danger');
    await expect(alert).toBeVisible();
    const links = alert.locator('li a.alert-link');
    expect(await links.count()).toBeGreaterThan(1);
    for (const link of await links.all()) {
        await expect(link.locator('svg')).toHaveCount(1);
    }
    await expect(alert).toContainText('CVSS');
    const alertBottom = (await alert.boundingBox())!.y + (await alert.boundingBox())!.height;
    expect(alertBottom).toBeLessThanOrEqual((await details.locator('table').boundingBox())!.y);
});

// relies on the Packagist data of the demo snapshot: verbb/formie 3.1.25 has a critical advisory and newer versions for Craft 5
test('Craft CMS package details show the required Craft as a badge', async ({ page, createProject }) => {
    await page.setViewportSize({ width: 1600, height: 900 });
    const project = await createProject('e2e-package-craft', 'Craft CMS');
    const response = await page.request.post('/api/v1/sites/report', {
        headers: { Authorization: `Bearer ${project.token}` },
        data: {
            coreVersion: '5.8.0', phpVersion: '8.3.14', dbVersion: '8.0.40', dbPlatform: 'mysql', domains: ['e2e-package-craft.example.test'],
            packages: [{ name: 'formie', title: 'Formie', version: '3.1.25', active: true, composerName: 'verbb/formie', type: 'plugin' }],
        },
    });
    expect(response.status()).toBe(202);

    await page.goto(project.url);
    await page.getByRole('button', { name: /formie/ }).click();
    const details = page.locator('.accordion-collapse.show');

    await expect(details.locator('.alert-danger')).toBeVisible();
    const compatibility = details.locator('tbody td:nth-child(3)');
    await expect(compatibility.first().locator('.badge.text-bg-success')).toHaveText(/^\d+\.\d+\+$/);
    await expect(compatibility.filter({ hasText: 'Craft CMS' })).toHaveCount(0);
});
