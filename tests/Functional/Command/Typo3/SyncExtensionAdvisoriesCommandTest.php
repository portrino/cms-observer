<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command\Typo3;

use App\Command\IncompleteSyncException;
use App\Command\Typo3\SyncExtensionAdvisoriesCommand;
use App\Entity\CmsType;
use App\Entity\PackageType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Repository\SitePackageRepository;
use App\Repository\Typo3\ExtensionAdvisoryRepository;
use App\Service\SecurityNotifier;
use App\Service\Typo3\ExtensionAdvisorySynchronizer;
use App\Service\Typo3\SitePackageAdvisoryEvaluator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class SyncExtensionAdvisoriesCommandTest extends KernelTestCase
{
    private const string URL = 'https://news.typo3.com/security/advisory/';

    public function testAFewUnreadableAdvisoriesAreSkippedButMoreFailTheRun(): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $site = new Site('News Site', CmsType::Typo3, 'https://news.test', 'hash-news');
        $site->recordReport('13.4.2', '8.3.0', '10.11.0');
        $entityManager->persist($site);
        $entityManager->persist($news = new SitePackage($site, 'news', 'News system', '13.0.2', true, null, PackageType::Typo3CmsExtension));
        $entityManager->persist($mail = new SitePackage($site, 'mail', 'Mail', '3.0.0', true, null, PackageType::Typo3CmsExtension));
        $entityManager->flush();

        $pages = [
            'TYPO3-EXT-SA-2099-001' => new MockResponse('', ['http_code' => 500]),
            'TYPO3-EXT-SA-2099-002' => '<p>Another page layout</p>',
            'TYPO3-EXT-SA-2099-003' => '<li>Component: "News system" (news)</li><li>Affected Versions: 13.0.0-13.0.2</li>',
        ];
        self::assertSame(Command::SUCCESS, new CommandTester($this->command($pages))->execute([]));
        $entityManager->refresh($news);
        self::assertSame('TYPO3-EXT-SA-2099-003', $news->getMatchedTypo3Advisory()?->getAdvisoryId());

        $pages['TYPO3-EXT-SA-2099-001'] = '<p>Another page layout</p>';
        $pages['TYPO3-EXT-SA-2099-004'] = '<li>Component: "Shop" (shop)</li><li>Affected Versions: every version of 3.x</li>';
        $pages['TYPO3-EXT-SA-2099-005'] = '<li>Component: "Mail" (mail)</li><li>Affected Versions: 3.0.0</li>';
        $tester = new CommandTester($this->command($pages));
        // the second run too: 004 is stored by then, but still can't be matched
        foreach (['first run', 'second run'] as $run) {
            try {
                $tester->execute([]);
                self::fail('The '.$run.' must fail.');
            } catch (IncompleteSyncException $exception) {
                self::assertStringContainsString('TYPO3-EXT-SA-2099-001, TYPO3-EXT-SA-2099-002, TYPO3-EXT-SA-2099-004', $exception->getMessage(), $run);
            }
        }
        $entityManager->refresh($mail);
        self::assertSame('TYPO3-EXT-SA-2099-005', $mail->getMatchedTypo3Advisory()?->getAdvisoryId(), 'the readable ones still apply');
    }

    #[TestWith(['<rss><channel></channel></rss>'])]
    #[TestWith(['<html><body>Moved</body></html>'])]
    #[TestWith(['not XML'])]
    public function testFailsWithoutAnyAdvisoryInTheFeed(string $feed): void
    {
        $this->expectExceptionMessageIsOrContains('did its format change?');

        new CommandTester($this->command([], $feed))->execute([]);
    }

    /**
     * @param array<string, string|MockResponse> $pages body or response by advisory id
     */
    private function command(array $pages, ?string $feed = null): SyncExtensionAdvisoriesCommand
    {
        $items = '';
        foreach (array_keys($pages) as $id) {
            $items .= '<item><title>'.$id.': Broken Access Control</title><link>'.self::URL.$id.'</link><pubDate>Tue, 15 Dec 2099 10:00:00 +0100</pubDate></item>';
        }
        $http = new MockHttpClient(static function (string $method, string $url) use ($pages, $feed, $items): MockResponse {
            $response = $pages[str_replace(self::URL, '', $url)] ?? $feed ?? '<rss><channel>'.$items.'</channel></rss>';

            return $response instanceof MockResponse ? $response : new MockResponse($response);
        });
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);

        return new SyncExtensionAdvisoriesCommand(
            new ExtensionAdvisorySynchronizer($http, $entityManager, $container->get(ExtensionAdvisoryRepository::class), new NullLogger()),
            $container->get(SitePackageAdvisoryEvaluator::class),
            $container->get(SitePackageRepository::class),
            $entityManager,
            $container->get(SecurityNotifier::class),
        );
    }
}
