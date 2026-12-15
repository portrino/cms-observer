<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;

/**
 * Checks the entries of a source (a release or advisory API) for the fields a rating depends on.
 * A field missing in single entries is a glitch, so only they are skipped. Missing in all of
 * them, the format has changed: the sync stops before it overwrites good data, as otherwise
 * e.g. every insecure version would silently turn secure.
 */
class SourceEntries
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @template TKey of array-key
     * @template T
     *
     * @param array<TKey, T>    $entries
     * @param callable(T): bool $isReadable
     *
     * @return array<TKey, T>
     *
     * @throws \UnexpectedValueException if none is readable
     */
    public function readable(string $source, array $entries, callable $isReadable): array
    {
        $readable = array_filter($entries, $isReadable);
        if ([] === $readable) {
            // here too: a caller may go on with its next entry
            $this->logger->error('No readable entry in the response of {source}', ['source' => $source]);
            throw new \UnexpectedValueException(sprintf('No readable entry in the response of %s, did its format change? The known data is kept.', $source));
        }
        if (count($readable) < count($entries)) {
            // an error, not a warning: in production the log only keeps warnings that precede an error
            $this->logger->error('Skipped {count} unreadable entries of {source}', ['count' => count($entries) - count($readable), 'source' => $source]);
        }

        return $readable;
    }
}
