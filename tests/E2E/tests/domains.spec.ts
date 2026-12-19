import { expect, test } from '../fixtures';

test('a long domain list is expanded on demand and fits the phone width', async ({ page, createProject }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    const project = await createProject('e2e-domains');
    const domains = Array.from({ length: 59 }, (_, i) => `a-rather-long-subdomain-name-${i}.of-a-multisite.example.test`);
    const response = await page.request.post('/api/v1/sites/report', {
        headers: { Authorization: `Bearer ${project.token}` },
        data: { coreVersion: '13.4.20', phpVersion: '8.3.14', dbVersion: '10.11.9-MariaDB', domains: [...domains, 'e2e-domains.example.test'] },
    });
    expect(response.status()).toBe(202);

    await page.goto(project.url);
    const cell = page.getByRole('row', { name: /^Domains \(60\)/ }).getByRole('cell').last();
    const links = cell.getByRole('link');
    await expect(links).toHaveCount(3);
    await expect(links.first()).toHaveAttribute('href', 'https://e2e-domains.example.test');

    await cell.getByText('57 more domains').click();
    await expect(links).toHaveCount(60);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow).toBe(0);
    // the card scrolls nothing sideways either
    expect(await cell.evaluate((el) => el.scrollWidth - el.clientWidth)).toBe(0);
});
