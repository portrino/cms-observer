<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Typo3;

use App\Entity\CmsType;
use App\Entity\Site;
use App\Entity\SitePackage;
use App\Entity\Typo3\ExtensionAdvisory;
use App\Repository\Typo3\ExtensionAdvisoryRepository;
use App\Service\SecurityNotifier;
use App\Service\Typo3\SitePackageAdvisoryEvaluator;
use PHPUnit\Framework\TestCase;

class SitePackageAdvisoryEvaluatorTest extends TestCase
{
    // Regression: version_compare() sorts "dev-main" below every version, so "x and below" matched
    public function testABranchMatchesNoAdvisory(): void
    {
        $advisory = self::createStub(ExtensionAdvisory::class);
        $advisory->method('getAffectedVersionsRaw')->willReturn('10.9.2 and below');
        $repository = self::createStub(ExtensionAdvisoryRepository::class);
        $repository->method('findByExtensionKey')->willReturn([$advisory]);
        $notifier = $this->createMock(SecurityNotifier::class);
        $notifier->expects(self::once())->method('addFinding');

        $site = new Site('Example', CmsType::Typo3, 'https://example.test', 'token-hash');
        $release = new SitePackage($site, 'powermail', 'Powermail', '10.9.2', true);
        $branch = new SitePackage($site, 'powermail', 'Powermail', 'dev-main', true);
        $branch->setMatchedTypo3Advisory($advisory); // from an earlier run

        new SitePackageAdvisoryEvaluator($repository, $notifier)->evaluateAll([$release, $branch]);

        self::assertSame($advisory, $release->getMatchedTypo3Advisory());
        self::assertNull($branch->getMatchedTypo3Advisory());
    }
}
