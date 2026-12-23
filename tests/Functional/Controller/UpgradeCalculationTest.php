<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Dto\UpgradeItem;
use App\Entity\CmsType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Entity\Typo3\CoreRelease as Typo3CoreRelease;
use App\Entity\Typo3\PackagistVersion;
use App\Entity\Typo3\ReleaseType;
use App\Entity\Typo3\TerExtensionVersion;
use App\Entity\UpgradeCalculation;
use App\Entity\UpgradeCalculationVersion;
use App\Entity\UpgradeItemStatus;
use App\Entity\UpgradeSection;
use App\Entity\Wordpress\CoreRelease as WordpressCoreRelease;
use App\Service\UpgradeCalculationDrafter;
use App\Tests\Functional\CreatesUserTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;

class UpgradeCalculationTest extends WebTestCase
{
    use CreatesUserTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTPS' => 'on']);
        $this->client->loginUser($this->createUser('upgrade@example.test', 'Upgrade Tester', 'password'));
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testCreatesACalculationFromTheLatestReport(): void
    {
        $site = $this->typo3Site();

        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="target"] option[value="14"]');

        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        self::assertResponseIsSuccessful();
        self::assertInputValueSame('upgrade_calculation_version[packages][0][label]', 'georgringer/news');
        self::assertInputValueSame('upgrade_calculation_version[packages][0][package]', 'news');
        self::assertInputValueSame('upgrade_calculation_version[packages][0][targetVersion]', '14.0.0');
        self::assertInputValueSame('upgrade_calculation_version[hourlyRate]', '');
        self::assertSelectorNotExists('#upgradePricing .accordion-button.collapsed', 'pricing is open while still to fill in');

        $form = $crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[positions][0][minHours]' => '4',
            'upgrade_calculation_version[positions][0][maxHours]' => '4',
            'upgrade_calculation_version[packages][0][minHours]' => '1',
            'upgrade_calculation_version[packages][0][maxHours]' => '2',
            'upgrade_calculation_version[packages][0][notes]' => 'Breaking changes, see changelog',
            'upgrade_calculation_version[packages][0][noteLevel]' => 'warning',
            'upgrade_calculation_version[hourlyRate]' => '100',
            'upgrade_calculation_version[managementPercent]' => '10',
            'upgrade_calculation_version[author]' => 'JD',
            'upgrade_calculation_version[note]' => 'First draft',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->client->followRedirect();

        self::assertSelectorTextContains('#upgradeTotals', '7.00 h', 'sums with the maximum effort');
        self::assertSelectorTextContains('#upgradeTotals', '€700.00');
        self::assertSelectorTextContains('#upgrade-packages td span.no-print', '1.00–2.00 h', 'the range of a row as a hint on screen');
        self::assertSelectorTextSame('#upgrade-packages td span.print-only', '2.00 h');
        self::assertSelectorTextContains('#upgrade-packages td.table-warning', 'Breaking changes, see changelog');
        self::assertSelectorTextContains('#upgrade-packages td.table-info', '14.0.0', 'a target for both majors is highlighted');
        self::assertSelectorTextContains('#upgradeBeforehand', '2.00 h');
        self::assertSelectorTextContains('#upgrade-positions tr.upgrade-sum-row', 'Third-party packages', 'the package section among the positions');
        self::assertSelectorTextContains('#upgrade-positions tr.upgrade-sum-row', '€200.00');
        self::assertSelectorTextContains('#upgradeChangelog', 'First draft');
        self::assertSelectorTextContains('#upgradeVersions', 'JD');
        self::assertSelectorTextSame('.topbar-title', 'Upgrade TYPO3 13 → 14 Upgrade Project', 'names the upgrade and the project');

        // the same calculation in German: texts, the sum row's label and the currency format follow the reader
        $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'de');
        $this->client->request('GET', $this->client->getRequest()->getUri());
        self::assertSelectorTextContains('#upgradeTotals', "700,00\u{a0}€");
        self::assertSelectorTextContains('#upgradeTotals', 'Projektmanagement (10 %)');
        self::assertSelectorTextContains('#upgrade-positions tr.upgrade-sum-row', 'Drittanbieter-Pakete');
        self::assertDoesNotMatchRegularExpression('/\bcalculation\.[a-z_.-]+/', (string) $this->client->getResponse()->getContent(), 'untranslated key');
        $this->client->clickLink('Bearbeiten');
        self::assertSelectorTextContains('#upgrade-calculation-form', 'Als neue Version speichern');
        self::assertSelectorExists('#upgrade-positions input[value="Drittanbieter-Pakete"]', 'the sum row is named in the reader\'s language');
        self::assertDoesNotMatchRegularExpression('/\bcalculation\.[a-z_.-]+/', (string) $this->client->getResponse()->getContent(), 'untranslated key on the edit page');

        $version = $this->calculationOf($site)?->getLatestVersion();
        self::assertNotNull($version);
        $news = $version->getItems(UpgradeSection::Packages)[0];
        self::assertSame(UpgradeItemStatus::UpdateFirst, $news->status);
        self::assertSame(2.0, $news->maxHours);
    }

    public function testSavingCreatesANewVersionAndKeepsTheOldOne(): void
    {
        $site = $this->typo3Site();
        $this->createCalculation($site, 'JD');
        $calculation = $this->calculationOf($site);
        self::assertNotNull($calculation);
        $first = $calculation->getLatestVersion();

        $crawler = $this->client->request('GET', '/calculations/'.$calculation->getId().'/edit');
        self::assertSelectorTextSame('.topbar-title', 'Edit calculation: Upgrade TYPO3 13 → 14 Upgrade Project');
        self::assertInputValueSame('upgrade_calculation_version[hourlyRate]', '100.00');
        self::assertSelectorTextContains('#upgradePricing .accordion-button.collapsed', '100.00 EUR/h, project management 10 %');
        $this->client->submit($crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[hourlyRate]' => '90',
            'upgrade_calculation_version[author]' => 'PM',
            'upgrade_calculation_version[final]' => true,
        ]));
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $calculation = $this->entityManager->find(UpgradeCalculation::class, $calculation->getId()) ?? self::fail('The calculation is gone.');
        self::assertCount(2, $calculation->getVersions());

        $this->client->request('GET', '/projects/'.$site->getId().'/calculations');
        self::assertSelectorTextSame('#upgradeCalculations .badge-count[title="Saved versions"]', '2');

        $this->client->request('GET', '/calculations/'.$calculation->getId());
        $this->client->clickLink('Compare with previous');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#compareSettings', 'Hourly rate (EUR): 100.00 → 90.00');
        self::assertSelectorTextContains('#compareSettings', 'Final version: no → yes');

        $this->client->request('GET', '/calculations/'.$calculation->getId().'/compare?to='.$first?->getId());
        self::assertResponseStatusCodeSame(404, 'the first version has no previous one');
        [$latest, $old] = $calculation->getVersions();
        self::assertSame(['PM', 90.0, true], [$latest->getAuthor(), $latest->getHourlyRate(), $latest->isFinal()]);
        self::assertSame(['JD', 100.0, false], [$old->getAuthor(), $old->getHourlyRate(), $old->isFinal()]);
        self::assertSame($first?->getId(), $old->getId());

        $this->client->request('GET', '/calculations/'.$calculation->getId().'?version='.$old->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.upgrade-calculation', 'Older version');
    }

    public function testAuthorAndRateAreRequired(): void
    {
        $site = $this->typo3Site();

        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        $this->client->submit($crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[packages][0][minHours]' => '3',
            'upgrade_calculation_version[packages][0][maxHours]' => '2',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#upgrade-calculation-form', 'The maximum must not be below the minimum.');
        self::assertNull($this->calculationOf($site));
    }

    public function testASingleEffortCountsAsMinAndMax(): void
    {
        $site = $this->typo3Site();

        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        $this->client->submit($crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[positions][0][minHours]' => '4',
            'upgrade_calculation_version[positions][1][maxHours]' => '2',
            'upgrade_calculation_version[hourlyRate]' => '100',
            'upgrade_calculation_version[managementPercent]' => '0',
            'upgrade_calculation_version[author]' => 'JD',
        ]));
        $this->client->followRedirect();

        self::assertSelectorTextContains('#upgradeTotals', '6.00 h');
        [$core, $php] = $this->calculationOf($site)?->getLatestVersion()?->getItems(UpgradeSection::Positions) ?? [];
        self::assertSame([4.0, 4.0, 2.0, 2.0], [$core->minHours, $core->maxHours, $php->minHours, $php->maxHours]);
    }

    public function testARowWithHoursButNoLabelIsReportedInsteadOfDropped(): void
    {
        $site = $this->typo3Site();

        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        $this->client->submit($crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[positions][0][label]' => '',
            'upgrade_calculation_version[positions][0][maxHours]' => '4',
            'upgrade_calculation_version[hourlyRate]' => '100',
            'upgrade_calculation_version[managementPercent]' => '10',
            'upgrade_calculation_version[author]' => 'JD',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->calculationOf($site));
    }

    public function testNewPackageRowsStartAsCheckManually(): void
    {
        $site = $this->typo3Site();

        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');

        self::assertStringContainsString('<option value="manual" selected>', $crawler->filter('#upgrade-packages + template')->html());
    }

    public function testRowsAreSavedInTheirMovedOrder(): void
    {
        $site = $this->typo3Site();

        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        $this->client->submit($crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[positions][0][position]' => '4',
            'upgrade_calculation_version[positions][1][position]' => '0',
            'upgrade_calculation_version[positions][2][position]' => '1',
            'upgrade_calculation_version[positions][3][position]' => '2',
            'upgrade_calculation_version[positions][4][position]' => '3',
            'upgrade_calculation_version[hourlyRate]' => '100',
            'upgrade_calculation_version[managementPercent]' => '10',
            'upgrade_calculation_version[author]' => 'JD',
        ]));
        self::assertResponseRedirects();

        $labels = array_map(static fn (UpgradeItem $item): string => $item->label, $this->calculationOf($site)?->getLatestVersion()?->getItems(UpgradeSection::Positions) ?? []);
        self::assertSame(['PHP version upgrade', 'Third-party packages', 'Custom packages', 'Testing, code reviews and deployments', 'Core upgrade'], $labels);
    }

    public function testRateComesFromTheProjectsLastCalculationElseFromTheSettings(): void
    {
        $crawler = $this->client->request('GET', '/settings/planning');
        self::assertSelectorExists('.sidebar-user a[href="/settings"]', 'in the user menu');
        $this->client->submit($crawler->selectButton('Save')->form([
            'agency_settings[defaultHourlyRate]' => '95',
            'agency_settings[defaultManagementPercent]' => '12',
        ]));
        self::assertResponseRedirects('/settings/planning');

        $site = $this->typo3Site();
        $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        self::assertInputValueSame('upgrade_calculation_version[hourlyRate]', '95.00');
        self::assertInputValueSame('upgrade_calculation_version[managementPercent]', '12');
        self::assertSelectorExists('#upgradePricing .accordion-button.collapsed', 'prefilled pricing is collapsed');

        $this->createCalculation($site, 'JD');
        $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        self::assertInputValueSame('upgrade_calculation_version[hourlyRate]', '100.00');
    }

    public function testOnlyTheAgencysOwnPackagesAreCustomPackages(): void
    {
        $crawler = $this->client->request('GET', '/settings/planning');
        $this->client->submit($crawler->selectButton('Save')->form(['agency_settings[packagistVendors]' => 'not a vendor!']));
        self::assertSelectorTextContains('.invalid-feedback', 'Enter Composer vendor names like "portrino"');
        $crawler = $this->client->submit($crawler->selectButton('Save')->form(['agency_settings[packagistVendors]' => ' Portrino ,acme']));
        self::assertResponseRedirects('/settings/planning');
        $this->client->followRedirect();
        self::assertInputValueSame('agency_settings[packagistVendors]', 'portrino, acme');

        $site = $this->typo3Site();
        $this->entityManager->persist(new SitePackage($site, 'px_dbsequencer', 'DB Sequencer', '1.0.0', true, 'portrino/px_dbsequencer'));
        $this->entityManager->persist(new SitePackage($site, 'http2', 'HTTP/2', '4.1.0', true, 'b13/http2'));
        $this->entityManager->persist(new SitePackage($site, 'acme_site', 'Site package', 'dev-main', true, 'acme/site'));
        $this->entityManager->persist(new SitePackage($site, 'other_site', 'Site package', 'dev-main', true, 'other/site'));
        $this->entityManager->persist(new PackagistVersion('portrino/px_dbsequencer', '1.0.0', null, [13]));
        $this->entityManager->persist(new PackagistVersion('b13/http2', '4.1.0', null, [13, 14]));
        $this->entityManager->flush();

        $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');

        self::assertSelectorExists('#upgrade-own-packages input[value="portrino/px_dbsequencer"]', 'the agency upgrades it, though it is on Packagist');
        self::assertSelectorExists('#upgrade-own-packages tr:has(input[value="portrino/px_dbsequencer"]) option[value="blocker"]:checked', 'judged by its versions all the same');
        self::assertSelectorExists('#upgrade-packages input[value="b13/http2"]');
        self::assertSelectorExists('#upgrade-own-packages input[value="acme/site"]', 'unpublished, but of an agency vendor');
        self::assertSelectorExists('#upgrade-packages input[value="other/site"]', 'unpublished, but not of an agency vendor');
    }

    public function testShowsTheTimelineOfTheUpgrade(): void
    {
        $site = $this->typo3Site();
        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        $this->client->submit($crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[headerNotes]' => 'Scheduled for March',
            'upgrade_calculation_version[hourlyRate]' => '100',
            'upgrade_calculation_version[managementPercent]' => '10',
            'upgrade_calculation_version[author]' => 'PM',
        ]));
        $this->client->followRedirect();

        self::assertSelectorTextContains('#upgradeTimeline', 'TYPO3 13 receives free core updates until December 2027.');
        self::assertSelectorTextContains('#upgradeTimeline', 'From January 2028 on, core updates need a paid extended support (ELTS) license, available until December 2030.');
        self::assertSelectorTextContains('#upgradeTimeline', 'TYPO3 14 receives free core updates until June 2029.');
        self::assertSelectorExists('#upgradeTimeline svg rect.upgrade-roadmap-extended');
        self::assertSelectorTextContains('#upgradeTimeline svg rect.upgrade-roadmap-development title', 'until Oct 15, 2024', 'sprint releases until the LTS');
        self::assertSelectorTextContains('#upgradeTimeline svg rect.upgrade-roadmap-regular title', 'until Jul 1, 2026', 'priority bugfixes: the last 1.5 years');
        self::assertSelectorExists('#upgradeTimeline svg line.upgrade-roadmap-tick');
        self::assertSelectorTextContains('#upgradeHeaderNotes', 'Scheduled for March', 'in the head, below the changelog');

        $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        self::assertSelectorTextSame('textarea[name="upgrade_calculation_version[headerNotes]"]', '', 'the schedule belongs to the other calculation');
    }

    public function testNotesAreRenderedAsSafeMarkdown(): void
    {
        $site = $this->typo3Site();
        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        $this->client->submit($crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[packages][0][notes]' => "**Breaking**\n- one\n- two\n<script>alert(1)</script>\n\n[x](javascript:alert(1)) [ok](https://typo3.org)",
            'upgrade_calculation_version[remarks]' => "License costs\nnot included",
            'upgrade_calculation_version[hourlyRate]' => '100',
            'upgrade_calculation_version[managementPercent]' => '10',
            'upgrade_calculation_version[author]' => 'PM',
        ]));
        $crawler = $this->client->followRedirect();

        $notes = $crawler->filter('#upgrade-packages td.upgrade-notes')->html();
        self::assertStringContainsString('<strong>Breaking</strong>', $notes);
        self::assertStringContainsString('<li>two</li>', $notes);
        self::assertStringNotContainsString('<script>', $notes, 'HTML is escaped');
        self::assertStringNotContainsString('href="javascript:', $notes, 'unsafe links are removed');
        self::assertStringContainsString('<a href="https://typo3.org">ok</a>', $notes);
        self::assertStringContainsString("License costs<br>\nnot included", $crawler->filter('.upgrade-calculation .card-footer')->html(), 'a line break stays one');
    }

    public function testRefreshBringsThePackagesUpToTheLatestReport(): void
    {
        $site = $this->typo3Site();
        $this->entityManager->persist(new SitePackage($site, 'powermail', 'Powermail', '10.0.0', true, 'in2code/powermail'));
        $this->entityManager->persist(new SitePackage($site, 'gone_ext', 'Gone', '1.0.0', true));
        $this->entityManager->persist(new SitePackage($site, 'stays_ext', 'Stays', '1.0.0', true));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        $this->client->submit($crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[packages][1][maxHours]' => '3',
            'upgrade_calculation_version[packages][1][notes]' => 'See changelog',
            'upgrade_calculation_version[packages][2][status]' => 'replace', // powermail, after gone_ext and news; not in TER here
            'upgrade_calculation_version[packages][3][maxHours]' => '5', // stays_ext
            'upgrade_calculation_version[packages][3][notes]' => 'Own fork',
            'upgrade_calculation_version[hourlyRate]' => '100',
            'upgrade_calculation_version[managementPercent]' => '10',
            'upgrade_calculation_version[author]' => 'JD',
        ]));
        $calculation = $this->calculationOf($site);
        self::assertNotNull($calculation);

        // later report: news updated, one extension gone, a new one installed
        $this->entityManager = $this->currentEntityManager();
        $packages = $this->entityManager->getRepository(SitePackage::class);
        $packages->findOneBy(['site' => $site->getId(), 'name' => 'news'])?->update('News', '14.0.0', true, 'georgringer/news');
        $this->entityManager->remove($packages->findOneBy(['site' => $site->getId(), 'name' => 'gone_ext']) ?? throw new \LogicException());
        $this->entityManager->persist(new SitePackage($this->entityManager->find(Site::class, $site->getId()) ?? throw new \LogicException(), 'new_ext', 'New', '2.0.0', true));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/calculations/'.$calculation->getId().'/refresh');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.topbar-title', 'Refresh calculation: Upgrade TYPO3 13 → 14');
        $changes = $crawler->filter('#upgradeRefreshChanges')->text();
        self::assertStringContainsString('georgringer/news: installed 12.3.1 → 14.0.0, to-do Update before core → Compatible', $changes);
        self::assertStringContainsString('to-do Update before core → Compatible', $changes);
        self::assertStringContainsString('gone_ext: not installed anymore, left out', $changes);
        self::assertStringContainsString('new_ext: newly installed, added', $changes);
        self::assertStringNotContainsString('powermail', $changes, 'the "Replace" decision is kept');
        $highlighted = $crawler->filter('tr.upgrade-changed-row input[name$="[label]"]')->each(static fn (Crawler $input): string => (string) $input->attr('value'));
        self::assertSame(['georgringer/news', 'new_ext'], $highlighted, 'the changed and the added row');

        // the changed rows show what they were, and someone checks them before saving
        self::assertSelectorExists('tr.upgrade-changed-row template[data-note-field="previous"]', 'the notes of news before');
        self::assertSelectorTextContains('tr.upgrade-changed-row .upgrade-previous-hours', 'before: 3');
        $this->client->submit($crawler->selectButton('Save as new version')->form(['upgrade_calculation_version[author]' => 'PM']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('tr.upgrade-changed-row .invalid-feedback', 'Check the changed row before saving.');

        $form = $this->client->getCrawler()->selectButton('Save as new version')->form(['upgrade_calculation_version[author]' => 'PM']);
        $this->tickReviewed($form);
        $this->client->submit($form);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $latest = $this->entityManager->find(UpgradeCalculation::class, $calculation->getId())?->getLatestVersion();
        self::assertStringStartsWith('Refreshed from the', (string) $latest?->getNote());
        $packages = [];
        foreach ($latest?->getItems() ?? [] as $item) {
            if (null !== $item->package) {
                $packages[$item->package] = [$item->installedVersion, $item->status, $item->maxHours, $item->notes];
            }
        }
        self::assertSame(['14.0.0', UpgradeItemStatus::Compatible, 0.0, 'Latest compatible version already in use'], $packages['news'], 'judged anew: updated to the latest compatible version');
        self::assertSame(UpgradeItemStatus::Replace, $packages['powermail'][1]);
        self::assertSame(['1.0.0', UpgradeItemStatus::Manual, 5.0, 'Own fork'], $packages['stays_ext'], 'an unchanged row keeps what was entered');
        self::assertArrayNotHasKey('gone_ext', $packages);
        self::assertSame(UpgradeItemStatus::Manual, $packages['new_ext'][1]);
    }

    public function testACompatiblePackageIsOnlyUpdatedToANewMajor(): void
    {
        $site = $this->typo3Site();
        // both are compatible: one is a major behind, the other just a few patch releases
        $this->entityManager->persist(new SitePackage($site, 'a_behind', 'Behind', '3.2.0', true, 'acme/behind'));
        $this->entityManager->persist(new SitePackage($site, 'b_current', 'Current', '4.1.0', true, 'acme/current'));
        foreach (['acme/behind', 'acme/current'] as $name) {
            foreach (['0.9.0' => [13, 14], '3.0.0' => [13], '3.1.9' => [13, 14], '3.2.0' => [13, 14], '4.1.0' => [13, 14], '4.1.4' => [13, 14]] as $version => $majors) {
                $this->entityManager->persist(new PackagistVersion($name, $version, null, $majors));
            }
        }
        $this->entityManager->flush();

        $form = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14')->selectButton('Save as new version')->form();
        $rows = array_column($form->getPhpValues()['upgrade_calculation_version']['packages'], null, 'package');

        $of = static fn (string $package): array => array_intersect_key($rows[$package], array_flip(['status', 'minVersion', 'targetVersion', 'maxHours', 'notes']));
        self::assertEquals(['status' => 'compatible', 'minVersion' => '3.1.9', 'targetVersion' => '4.1.4', 'maxHours' => '', 'notes' => "Attention! Big version jump\n\n- Possibly breaking changes\n- Install/upgrade and test"], $of('a_behind'), 'the update is still to estimate');
        self::assertEquals(['status' => 'compatible', 'minVersion' => '3.1.9', 'targetVersion' => '4.1.4', 'maxHours' => '0.00', 'notes' => 'No update needed, at most the latest release of this major version.'], $of('b_current'));
    }

    public function testPreviewShowsTheFormWithoutSavingIt(): void
    {
        $site = $this->typo3Site();
        $versions = fn (): int => $this->entityManager->getRepository(UpgradeCalculationVersion::class)->count();

        $preview = function (string $url, array $values): Crawler {
            $form = $this->client->request('GET', $url)->selectButton('Preview')->form();
            $form->setValues($values);

            return $this->client->submit($form);
        };
        $new = '/projects/'.$site->getId().'/calculations/new?target=14';
        $values = ['upgrade_calculation_version[hourlyRate]' => '100', 'upgrade_calculation_version[managementPercent]' => '10'];

        // a calculation that doesn't exist yet, without an author
        $preview($new, $values + ['upgrade_calculation_version[positions][0][maxHours]' => '7']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#upgrade-positions tbody tr', '€700.00');
        self::assertSame(0, $versions());
        self::assertSame(0, $this->entityManager->getRepository(UpgradeCalculation::class)->count());

        // wrong hours are reported with their row
        $preview($new, $values + ['upgrade_calculation_version[positions][0][label]' => 'Core', 'upgrade_calculation_version[positions][0][minHours]' => '8', 'upgrade_calculation_version[positions][0][maxHours]' => '7']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('#previewErrors', 'Core: The maximum must not be below the minimum.');

        // an existing one: the changelog ends with the version being edited
        $this->createCalculation($site, 'JD');
        $calculation = $this->entityManager->getRepository(UpgradeCalculation::class)->findOneBy([]);
        self::assertNotNull($calculation);
        $saved = $versions();
        $crawler = $preview('/calculations/'.$calculation->getId().'/edit', ['upgrade_calculation_version[note]' => 'Not saved']);
        self::assertResponseIsSuccessful();
        self::assertCount($saved + 1, $crawler->filter('#upgradeChangelog tbody tr'));
        self::assertStringContainsString('Not saved', $crawler->filter('#upgradeChangelog tbody tr')->last()->text());
        self::assertSame($saved, $versions());
    }

    public function testWhoDoesARowIsOnlyShownInOldVersions(): void
    {
        $site = $this->typo3Site();
        $this->entityManager->persist($calculation = new UpgradeCalculation($site, 13, 14));
        $this->entityManager->persist(new UpgradeCalculationVersion(
            calculation: $calculation, author: 'PM', hourlyRate: 100, managementPercent: 10, final: false,
            items: [new UpgradeItem(UpgradeSection::Positions, 'Core upgrade', assignee: 'Junior')],
            note: null, remarks: null,
        ));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $this->client->request('GET', '/calculations/'.$calculation->getId());
        self::assertSelectorTextContains('#upgrade-positions tbody', 'Junior');

        $crawler = $this->client->request('GET', '/calculations/'.$calculation->getId().'/edit');
        $this->client->submit($crawler->selectButton('Save as new version')->form(['upgrade_calculation_version[author]' => 'PM']));
        $this->client->followRedirect();
        self::assertSelectorTextContains('#upgrade-positions tbody', 'Core upgrade');
        self::assertSelectorTextNotContains('#upgrade-positions tbody', 'Junior');
    }

    public function testOffersTheEstimateOfAThirdPartyPackageFromAnotherProject(): void
    {
        $site = $this->typo3Site();
        $news = static::getContainer()->get(UpgradeCalculationDrafter::class)->packageItems($site, 14)[0];
        $estimate = static fn (UpgradeSection $section, float $hours, ?string $notes): UpgradeItem => new UpgradeItem(
            $section, 'News', $news->package, $news->packageType, '11.0.0', '14.0.0', UpgradeItemStatus::Update, $hours, $hours + 2, $notes,
        );
        $this->otherCalculation('Own Package Project', 14, $estimate(UpgradeSection::OwnPackages, 9, 'Own package'));
        $this->otherCalculation('Later Major Project', 15, $estimate(UpgradeSection::Packages, 8, 'Later major'));

        $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        self::assertSelectorNotExists('.upgrade-estimate', 'neither a custom package nor another major');

        $other = $this->otherCalculation('Shop Project', 14, $estimate(UpgradeSection::Packages, 3, 'Templates of the list view'), final: true);
        $this->otherCalculation('Draft Project', 14, $estimate(UpgradeSection::Packages, 1, null));
        $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        self::assertSelectorTextSame('#upgrade-packages .upgrade-estimate-text', 'Estimate from Shop Project: 3–5 h (11.0.0 → 14.0.0) · 1 more', 'a final one before a newer draft');
        self::assertSelectorCount(2, '#upgrade-packages .upgrade-estimate template[data-estimate]');
        self::assertSelectorExists('#upgrade-packages template[data-estimate]:first-of-type[data-project="Shop Project"][data-url="/calculations/'.$other->getCalculation()->getId().'?version='.$other->getId().'"]');
        self::assertSelectorTextContains('#upgrade-packages template[data-estimate]:first-of-type', 'Templates of the list view');

        $this->createCalculation($site, 'PM');
        $calculation = $this->calculationOf($site);
        $crawler = $this->client->request('GET', '/calculations/'.$calculation?->getId().'/edit');
        self::assertSelectorExists('#upgrade-packages .upgrade-estimate', 'also when editing');

        // the hours of the final one taken over, but not its notes: only the draft is left to offer
        $form = $crawler->selectButton('Save as new version')->form(['upgrade_calculation_version[author]' => 'PM']);
        $hours = $crawler->filter('#upgrade-packages input[name$="[minHours]"]')->attr('name');
        $form[(string) $hours] = '3';
        $form[str_replace('[minHours]', '[maxHours]', (string) $hours)] = '5';
        $this->client->submit($form);
        $this->client->request('GET', '/calculations/'.$calculation?->getId().'/edit');
        self::assertSelectorTextSame('#upgrade-packages .upgrade-estimate-text', 'Estimate from Draft Project: 1–3 h (11.0.0 → 14.0.0)');
    }

    private function otherCalculation(string $name, int $targetMajor, UpgradeItem $item, bool $final = false): UpgradeCalculationVersion
    {
        $site = new Site($name, CmsType::Typo3, 'https://'.strtolower(strtr($name, ' ', '-')).'.test', 'hash-'.$name);
        $this->entityManager->persist($site);
        $this->entityManager->persist($calculation = new UpgradeCalculation($site, 13, $targetMajor));
        $this->entityManager->persist($version = new UpgradeCalculationVersion(
            calculation: $calculation, author: 'PM', hourlyRate: 100, managementPercent: 10, final: $final, items: [$item], note: null, remarks: null,
        ));
        $this->entityManager->flush();

        return $version;
    }

    public function testRefreshLeavesRowsInTheirSection(): void
    {
        $site = $this->typo3Site();
        $this->entityManager->persist(new SitePackage($site, 'acme_ext', 'Acme', '1.0.0', true, 'acme/acme-ext'));
        $this->entityManager->persist(new PackagistVersion('acme/acme-ext', '1.0.0', null, [13]));
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        $form = $crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[hourlyRate]' => '100',
            'upgrade_calculation_version[managementPercent]' => '10',
            'upgrade_calculation_version[author]' => 'JD',
        ]);
        // news is dragged to the custom packages, as form_collection_controller.js renames its fields
        $values = $form->getPhpValues();
        $rows = &$values['upgrade_calculation_version'];
        self::assertSame(['acme_ext', 'news'], array_column($rows['packages'], 'package'));
        $rows['packages'][0] = ['notes' => 'Ask Acme', 'maxHours' => '4'] + $rows['packages'][0];
        $rows['own-packages'][7] = ['notes' => 'Our fork', 'maxHours' => '3'] + $rows['packages'][1];
        unset($rows['packages'][1]);
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects();
        $calculation = $this->calculationOf($site);

        // since then the vendor of the other one became the agency's
        $crawler = $this->client->request('GET', '/settings/planning');
        $this->client->submit($crawler->selectButton('Save')->form(['agency_settings[packagistVendors]' => 'acme']));

        $this->client->request('GET', '/calculations/'.$calculation?->getId().'/refresh');

        self::assertSelectorNotExists('tr.upgrade-changed-row', 'nothing but the section would differ');
        self::assertInputValueSame('upgrade_calculation_version[own-packages][0][package]', 'news');
        self::assertInputValueSame('upgrade_calculation_version[own-packages][0][notes]', 'Our fork');
        self::assertInputValueSame('upgrade_calculation_version[packages][0][package]', 'acme_ext');
        self::assertInputValueSame('upgrade_calculation_version[packages][0][notes]', 'Ask Acme');
    }

    public function testUnknownTargetIsNotFound(): void
    {
        $site = $this->typo3Site();

        $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=12');

        self::assertResponseStatusCodeSame(404);
    }

    public function testWordpressProjectsCanBeCalculatedToo(): void
    {
        $site = new Site('WP Upgrade', CmsType::WordPress, 'https://wp-upgrade.test', 'hash-wp-upgrade');
        $site->recordReport('6.7.1', '8.3.14', '10.11.19-MariaDB');
        $this->entityManager->persist($site);
        $this->entityManager->persist(new SitePackage($site, 'akismet', 'Akismet', '5.3', true));
        $this->entityManager->persist(new WordpressCoreRelease('7.0', '7.0.1', false, null));
        $this->entityManager->flush();

        $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=7');

        self::assertResponseIsSuccessful();
        self::assertInputValueSame('upgrade_calculation_version[packages][0][package]', 'akismet');
        self::assertSelectorExists('select[name="upgrade_calculation_version[packages][0][status]"] option[value="manual"][selected]');

        $crawler = $this->client->getCrawler();
        $this->client->submit($crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[hourlyRate]' => '100',
            'upgrade_calculation_version[managementPercent]' => '10',
            'upgrade_calculation_version[author]' => 'PM',
        ]));
        $this->client->followRedirect();
        self::assertSelectorNotExists('#upgradeTimeline', 'no support cycles for WordPress');
    }

    public function testDeletingAProjectDeletesItsCalculations(): void
    {
        $site = $this->typo3Site();
        $this->createCalculation($site, 'JD');
        $siteId = $site->getId();

        $crawler = $this->client->request('GET', '/projects/'.$siteId.'/edit');
        $this->client->request('POST', '/projects/'.$siteId.'/delete', [
            'confirmation' => 'Upgrade Project',
            '_token' => (string) $crawler->filter('form[action$="/delete"] input[name="_token"]')->attr('value'),
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        self::assertSame(0, $this->entityManager->getRepository(UpgradeCalculation::class)->count([]));
    }

    private function typo3Site(): Site
    {
        $site = new Site('Upgrade Project', CmsType::Typo3, 'https://upgrade.test', 'hash-upgrade');
        $site->recordReport('13.4.20', '8.3.14', '10.11.19-MariaDB');
        $this->entityManager->persist($site);
        $this->entityManager->persist(new SitePackage($site, 'news', 'News', '12.3.1', true, 'georgringer/news'));
        $this->entityManager->persist(new Typo3CoreRelease(
            version: '13.4.20',
            releaseDate: new \DateTimeImmutable('2025-11-11'),
            type: ReleaseType::Regular,
            latestVersion: '13.4.20',
            isActive: true,
            insecure: false,
            maintainedUntil: new \DateTimeImmutable('2027-12-31'),
            eltsUntil: new \DateTimeImmutable('2030-12-31'),
            ltsReleaseDate: new \DateTimeImmutable('2024-10-15'),
        ));
        $this->entityManager->persist(new Typo3CoreRelease(
            version: '13.0.0',
            releaseDate: new \DateTimeImmutable('2024-01-30'),
            type: ReleaseType::Regular,
            latestVersion: '13.4.20',
            isActive: true,
            insecure: false,
            maintainedUntil: new \DateTimeImmutable('2027-12-31'),
            eltsUntil: new \DateTimeImmutable('2030-12-31'),
            ltsReleaseDate: new \DateTimeImmutable('2024-10-15'),
        ));
        $this->entityManager->persist(new Typo3CoreRelease(
            version: '14.0.0',
            releaseDate: new \DateTimeImmutable('2025-11-25'),
            type: ReleaseType::Regular,
            latestVersion: '14.0.0',
            isActive: true,
            insecure: false,
            maintainedUntil: new \DateTimeImmutable('2029-06-30'),
            eltsUntil: new \DateTimeImmutable('2032-06-30'),
        ));
        foreach (['12.3.1' => '12, 13', '14.0.0' => '13, 14'] as $version => $majors) {
            $this->entityManager->persist(new TerExtensionVersion(
                extensionKey: 'news',
                version: $version,
                title: 'News',
                insecure: false,
                description: null,
                uploadComment: null,
                state: 'stable',
                typo3Versions: $majors,
                uploadDate: null,
            ));
        }
        $this->entityManager->flush();

        return $site;
    }

    private function createCalculation(Site $site, string $author): void
    {
        $crawler = $this->client->request('GET', '/projects/'.$site->getId().'/calculations/new?target=14');
        $this->client->submit($crawler->selectButton('Save as new version')->form([
            'upgrade_calculation_version[hourlyRate]' => '100',
            'upgrade_calculation_version[managementPercent]' => '10',
            'upgrade_calculation_version[author]' => $author,
        ]));
        self::assertResponseRedirects();
    }

    /**
     * Each request of the client reboots the kernel, which resets the entity manager of the
     * previous container: changes after a request go through the current one.
     */
    private function currentEntityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function calculationOf(Site $site): ?UpgradeCalculation
    {
        return $this->entityManager->getRepository(UpgradeCalculation::class)->findOneBy(['site' => $site]);
    }

    /**
     * The package wasn't updated, but GitHub found breaking commits since: the row gets the
     * fresh notes and is checked before saving.
     */
    public function testRefreshTakesNewFindingsForTheSameVersions(): void
    {
        $site = $this->typo3Site();
        $this->entityManager->persist(new SitePackage($site, 'http2', 'HTTP/2', '3.0.0', true, 'b13/http2'));
        $this->entityManager->persist(new PackagistVersion('b13/http2', '3.0.0', null, [13]));
        $this->entityManager->persist(new PackagistVersion('b13/http2', '4.0.0', null, [13, 14]));
        $this->entityManager->flush();
        $this->createCalculation($site, 'JD');
        $calculation = $this->calculationOf($site) ?? throw new \LogicException('No calculation saved');

        $this->entityManager = $this->currentEntityManager();
        $this->entityManager->getRepository(PackagistVersion::class)->findOneBy(['packageName' => 'b13/http2', 'version' => '4.0.0'])
            ?->recordBreakingCommits([['sha' => 'aaa', 'subject' => '!!![TASK] change requirements', 'url' => 'https://github.com/b13/http2/commit/aaa']]);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/calculations/'.$calculation->getId().'/refresh');

        self::assertStringContainsString('b13/http2: new notes', $crawler->filter('#upgradeRefreshChanges')->text());
        self::assertSelectorExists('tr.upgrade-changed-row input[value="b13/http2"]');
        self::assertStringContainsString('change requirements', (string) $crawler->filter('tr.upgrade-changed-row input[name$="[notes]"]')->attr('value'));
        self::assertSelectorNotExists('tr.upgrade-changed-row input[value="georgringer/news"]', 'nothing new for news');

        $form = $crawler->selectButton('Save as new version')->form(['upgrade_calculation_version[author]' => 'PM']);
        $this->tickReviewed($form);
        $this->client->submit($form);
        self::assertResponseRedirects();
    }

    /**
     * Notes are saved in the language of whoever drafts them: another language alone is nothing new.
     */
    public function testARefreshInAnotherLanguageChangesNothing(): void
    {
        $site = $this->typo3Site();
        $this->entityManager->persist(new SitePackage($site, 'http2', 'HTTP/2', '3.0.0', true, 'b13/http2'));
        $this->entityManager->persist(new PackagistVersion('b13/http2', '3.0.0', null, [13]));
        $this->entityManager->persist(new PackagistVersion('b13/http2', '4.0.0', null, [13, 14]));
        $this->entityManager->flush();
        $this->createCalculation($site, 'JD');
        $calculation = $this->calculationOf($site) ?? throw new \LogicException('No calculation saved');

        $crawler = $this->client->request('GET', '/settings/appearance');
        $this->client->submit($crawler->filter('#appearance-form')->form(['appearance[locale]' => 'de']));
        $crawler = $this->client->request('GET', '/calculations/'.$calculation->getId().'/refresh');

        self::assertSelectorExists('html[lang="de"]');
        self::assertSelectorNotExists('tr.upgrade-changed-row');
        self::assertStringContainsString('Install/upgrade and test', (string) $crawler->filter('input[value="b13/http2"]')->closest('tr')?->filter('input[name$="[notes]"]')->attr('value'), 'the notes as they were written');
    }

    private function tickReviewed(Form $form): void
    {
        foreach ($this->client->getCrawler()->filter('tr.upgrade-changed-row input[type="checkbox"][name$="[reviewed]"]')->each(static fn (Crawler $checkbox): string => (string) $checkbox->attr('name')) as $name) {
            $field = $form[$name];
            if ($field instanceof ChoiceFormField) {
                $field->tick();
            }
        }
    }
}
