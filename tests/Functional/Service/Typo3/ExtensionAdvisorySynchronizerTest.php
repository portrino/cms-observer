<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service\Typo3;

use App\Entity\Typo3\ExtensionAdvisory;
use App\Repository\Typo3\ExtensionAdvisoryRepository;
use App\Service\Typo3\ExtensionAdvisorySynchronizer;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ExtensionAdvisorySynchronizerTest extends KernelTestCase
{
    #[DataProvider('detailPages')]
    public function testReadsTheDetailPageWhateverItsInlineMarkup(string $listItems, string $extensionKey, string $affectedVersions, string $severity): void
    {
        $url = 'https://news.typo3.com/security/advisory/typo3-ext-sa-2099-001';
        $feed = '<?xml version="1.0"?><rss><channel><item><title>TYPO3-EXT-SA-2099-001: Broken Access Control</title><link>'.$url.'</link><pubDate>Tue, 15 Dec 2099 10:00:00 +0100</pubDate></item></channel></rss>';
        $page = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><ul><li><strong>Component Type:</strong> Third party extension (not part of the core)</li>'.$listItems.'</ul><p>CVE-2099-1234</p></body></html>';

        $repository = static::getContainer()->get(ExtensionAdvisoryRepository::class);
        $synchronizer = new ExtensionAdvisorySynchronizer(
            new MockHttpClient(static fn (string $method, string $requested): MockResponse => new MockResponse($requested === $url ? $page : $feed)),
            static::getContainer()->get(EntityManagerInterface::class),
            $repository,
            new NullLogger(),
        );

        self::assertSame(['synced' => 1, 'unreadable' => []], $synchronizer->sync());

        $advisory = $repository->findOneByAdvisoryId('TYPO3-EXT-SA-2099-001');
        self::assertInstanceOf(ExtensionAdvisory::class, $advisory);
        self::assertSame($extensionKey, $advisory->getExtensionKey());
        self::assertSame($affectedVersions, $advisory->getAffectedVersionsRaw());
        self::assertSame($severity, $advisory->getSeverity());
        self::assertSame('CVE-2099-1234', $advisory->getCveIds());
    }

    /**
     * The markups news.typo3.com has used so far.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function detailPages(): iterable
    {
        yield 'labels in spans, stray quote after the key' => [
            '<li><span>Component: </span><a href="#"><span>"powermail" (powermail)"</span></a></li><li><span>Affected Versions: 10.9.2 and below,&nbsp;11.0.0 - 12.6.0</span></li><li><span>Severity: Critical</span></li>',
            'powermail', '10.9.2 and below, 11.0.0 - 12.6.0', 'Critical',
        ];
        yield 'bold labels, values in spans, curly quote' => [
            '<li><strong>Component:</strong><span> </span><a href="#"><span>“Form log" (formlog)</span></a><span>&nbsp;</span></li><li><strong>Affected Versions:</strong><span> 2.4.10 and below, 2.5.0 - 2.6.2</span></li><li><strong>Severity:</strong><span> Medium</span></li>',
            'formlog', '2.4.10 and below, 2.5.0 - 2.6.2', 'Medium',
        ];
        yield 'component without any inline markup' => [
            '<li>Component: <a href="#">"TCA API" (tca_api)</a></li><li><strong>Affected Versions:</strong><span> 2.3.0 and below</span></li><li><strong>Severity:</strong><span> High</span></li>',
            'tca_api', '2.3.0 and below', 'High',
        ];
        yield 'bold labels, plain values' => [
            '<li><strong>Component:</strong> <a href="#">"News system" (news)</a></li><li><strong>Affected Versions:</strong> 9.4.1 and below, 13.0.0-13.0.2</li><li><strong>Severity:</strong> Medium</li>',
            'news', '9.4.1 and below, 13.0.0-13.0.2', 'Medium',
        ];
    }
}
