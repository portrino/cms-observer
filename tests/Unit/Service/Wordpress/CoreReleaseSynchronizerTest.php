<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Wordpress;

use App\Repository\Wordpress\CoreReleaseRepository;
use App\Service\SourceEntries;
use App\Service\Wordpress\ApiClient;
use App\Service\Wordpress\CoreReleaseSynchronizer;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CoreReleaseSynchronizerTest extends TestCase
{
    /**
     * @param array<string, string> $statuses
     */
    #[TestWith([['6.9.1' => 'latest', '6.9' => 'insecure', '6.8.3' => 'outdated', '6.8.2' => 'odd'], 3])]
    #[TestWith([['6.9.1' => 'latest', '6.9' => 'vulnerable'], null])]
    #[TestWith([['6.9.1' => 'current', '6.9' => 'insecure'], null])]
    public function testSkipsAnOddStatusButStopsWhenTheFormatChanged(array $statuses, ?int $expected): void
    {
        $api = self::createStub(ApiClient::class);
        $api->method('getCoreReleaseStatuses')->willReturn($statuses);
        $synchronizer = new CoreReleaseSynchronizer($api, self::createStub(CoreReleaseRepository::class), self::createStub(EntityManagerInterface::class), new SourceEntries(new NullLogger()));

        if (null === $expected) {
            $this->expectException(\UnexpectedValueException::class);
        }
        self::assertSame($expected, $synchronizer->sync());
    }
}
