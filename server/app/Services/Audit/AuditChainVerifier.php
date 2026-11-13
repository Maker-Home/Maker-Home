<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Support\Audit\ChainVerdict;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Walks the trail's chain from its first entry and reports the first broken link (docs/design.md AUD-6).
 *
 * Each entry must stand at the next place, carry the fingerprint of the entry before it, and carry its
 * own fingerprint as its columns give it now. So an entry changed shows at that entry, an entry removed
 * shows as the place it left empty, and two entries swapped show at the first. What a walk of the trail
 * alone cannot show is entries removed from the end, since nothing comes after them: the copy kept off
 * the server is the answer to that, by comparing its last place and fingerprint with the trail's.
 *
 * It reads a few hundred entries at a time, so the whole trail is never held in memory.
 */
final readonly class AuditChainVerifier
{
    /** How many entries are read at a time. */
    private const int CHUNK = 500;

    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  AuditFingerprinter  $fingerprinter  Remakes each fingerprint.
     * @param  int  $chunk  How many entries are read at a time.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private AuditFingerprinter $fingerprinter,
        private int $chunk = self::CHUNK,
    ) {}

    /**
     * Walk the whole chain.
     *
     * @throws \JsonException When an entry's changes are not JSON.
     */
    public function verify(): ChainVerdict
    {
        $expected = 1;
        $previous = AuditFingerprinter::GENESIS;
        $checked = 0;
        $connection = $this->connections->connection();
        do {
            $rows = $connection->table(WriteGuard::AUDIT_ENTRIES)
                ->where('sequence', '>=', $expected)->orderBy('sequence')->limit($this->chunk)->get();
            foreach ($rows as $row) {
                /** @var object{sequence: int|string, previous_fingerprint: string, fingerprint: string} $row */
                $checked++;
                $sequence = (int) $row->sequence;
                if ($sequence !== $expected) {
                    return new ChainVerdict($checked, $expected, "The entry at place {$expected} is missing.");
                }
                if (! hash_equals($previous, $row->previous_fingerprint)) {
                    return new ChainVerdict($checked, $sequence, "The entry at place {$sequence} does not follow the one before it.");
                }
                try {
                    $remade = $this->fingerprinter->fingerprint($row);
                } catch (\InvalidArgumentException) {
                    return new ChainVerdict($checked, $sequence, "The entry at place {$sequence} cannot be read.");
                }
                if (! hash_equals($remade, $row->fingerprint)) {
                    return new ChainVerdict($checked, $sequence, "The entry at place {$sequence} was changed after it was written.");
                }
                $previous = $row->fingerprint;
                $expected++;
            }
        } while ($rows->count() === $this->chunk);

        return new ChainVerdict($checked);
    }
}
