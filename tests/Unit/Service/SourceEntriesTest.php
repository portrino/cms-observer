<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\SourceEntries;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SourceEntriesTest extends TestCase
{
    public function testSkipsAndLogsSingleUnreadableEntries(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::anything(), ['count' => 1, 'source' => 'the source']);

        self::assertSame(['a' => 1, 'c' => 3], new SourceEntries($logger)->readable('the source', ['a' => 1, 'b' => null, 'c' => 3], is_int(...)));
    }

    public function testStopsAndLogsWhenNoneIsReadable(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $this->expectException(\UnexpectedValueException::class);
        new SourceEntries($logger)->readable('the source', [null], is_int(...));
    }
}
