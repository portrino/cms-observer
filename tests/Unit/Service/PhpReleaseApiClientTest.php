<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\PhpReleaseApiClient;
use App\Service\SourceEntries;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class PhpReleaseApiClientTest extends TestCase
{
    public function testReturnsNewestSecurityTaggedRelease(): void
    {
        // shape as returned by https://www.php.net/releases/index.php?json&version=8.4
        $client = new PhpReleaseApiClient(new MockHttpClient(new JsonMockResponse([
            '8.4.26' => ['date' => '24 Sep 2026', 'tags' => ['security']],
            '8.4.28' => ['date' => '20 Nov 2026', 'tags' => ['']],
            '8.4.27' => ['date' => '21 Oct 2026', 'tags' => ['security']],
            '8.4.25' => ['date' => '27 Aug 2026', 'tags' => ['']],
        ])), new SourceEntries(new NullLogger()));

        self::assertSame('8.4.27', $client->fetchLatestSecurityVersion('8.4'));
    }

    public function testReturnsNullWithoutAnySecurityRelease(): void
    {
        $client = new PhpReleaseApiClient(new MockHttpClient(new JsonMockResponse([
            '8.5.0' => ['date' => '20 Nov 2025', 'tags' => []],
        ])), new SourceEntries(new NullLogger()));

        self::assertNull($client->fetchLatestSecurityVersion('8.5'));
    }

    public function testStopsWithoutTagsButNotForAnUnknownCycle(): void
    {
        $client = new PhpReleaseApiClient(new MockHttpClient([
            new JsonMockResponse(['error' => 'Unknown version']),
            new JsonMockResponse(['8.4.26' => ['date' => '24 Sep 2026']]),
        ]), new SourceEntries(new NullLogger()));

        self::assertNull($client->fetchLatestSecurityVersion('9.9'));

        $this->expectException(\UnexpectedValueException::class);
        $client->fetchLatestSecurityVersion('8.4');
    }
}
