<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Services\Audit\WriteGuard;
use App\Support\Backups\BackupFailure;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\Backups\EncryptedBackupWriter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The copy of the audit trail that leaves the server (docs/design.md AUD-6, OPS-3): every entry, in
 * order, as one line of JSON each, its fingerprints included, encrypted as a backup is and sent where
 * the backups go.
 *
 * A walk of the trail's chain finds an entry changed or removed in the middle, and cannot find entries
 * removed from the end, since nothing comes after them. The copy answers that: the trail must still hold
 * the copy's last entry, at its place and with its fingerprint ({@see checkAgainstTrail()}). The values
 * kept apart from the entries (AUD-9) are not in the copy, so removing a person's details (AUD-8) leaves
 * nothing of them in it, and breaks nothing the comparison reads.
 */
final readonly class AuditTrailCopies
{
    /** How many entries are read at a time. */
    private const int CHUNK = 500;

    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Write every entry of the trail, as the connection sees it now, to an encrypted file.
     *
     * @param  EncryptedBackupWriter  $writer  The file.
     * @return array{entries: int, lastSequence: int, lastFingerprint: ?string} How many entries, and the
     *                                                                          last one's place and fingerprint; place 0 for an empty trail.
     *
     * @throws BackupFailure When the file cannot be written.
     * @throws \JsonException When an entry cannot be written as JSON.
     */
    public function write(EncryptedBackupWriter $writer): array
    {
        $connection = $this->connections->connection();
        $after = 0;
        $entries = 0;
        $fingerprint = null;
        do {
            $rows = $connection->table(WriteGuard::AUDIT_ENTRIES)->where('sequence', '>', $after)->orderBy('sequence')->limit(self::CHUNK)->get();
            $lines = '';
            foreach ($rows as $row) {
                $entry = (array) $row;
                unset($entry['id']);
                $lines .= json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
                $after = (int) (is_numeric($entry['sequence'] ?? null) ? $entry['sequence'] : 0);
                $fingerprint = is_string($entry['fingerprint'] ?? null) ? $entry['fingerprint'] : null;
                $entries++;
            }
            $writer->write($lines);
        } while ($rows->count() === self::CHUNK);

        return ['entries' => $entries, 'lastSequence' => $after, 'lastFingerprint' => $fingerprint];
    }

    /**
     * The last entry a copy holds, read through to its end, so a copy that does not decrypt whole fails.
     *
     * @param  EncryptedBackupReader  $reader  The copy.
     * @return array{entries: int, lastSequence: int, lastFingerprint: ?string}
     *
     * @throws BackupFailure When it does not decrypt, or a line is not an entry.
     */
    public function tailOf(EncryptedBackupReader $reader): array
    {
        $entries = 0;
        $last = null;
        $waiting = '';
        while (($bytes = $reader->next()) !== null) {
            $waiting .= $bytes;
            while (($end = strpos($waiting, "\n")) !== false) {
                $last = substr($waiting, 0, $end);
                $waiting = substr($waiting, $end + 1);
                $entries++;
            }
        }
        if ($waiting !== '') {
            throw new BackupFailure('The copy of the audit trail ends inside an entry.');
        }
        if ($last === null) {
            return ['entries' => 0, 'lastSequence' => 0, 'lastFingerprint' => null];
        }
        $entry = json_decode($last, true);
        if (! is_array($entry) || ! is_numeric($entry['sequence'] ?? null) || ! is_string($entry['fingerprint'] ?? null)) {
            throw new BackupFailure('The last line of the copy of the audit trail is not an entry.');
        }

        return ['entries' => $entries, 'lastSequence' => (int) $entry['sequence'], 'lastFingerprint' => $entry['fingerprint']];
    }

    /**
     * Whether a trail still holds a copy's last entry, at its place and with its fingerprint.
     *
     * @param  int  $sequence  The copy's last place; 0 for an empty copy.
     * @param  ?string  $fingerprint  The copy's last fingerprint.
     * @param  ?ConnectionInterface  $connection  The trail's database; the server's own when null.
     * @return ?string Null when it does; otherwise what is wrong, for an admin.
     */
    public function checkAgainstTrail(int $sequence, ?string $fingerprint, ?ConnectionInterface $connection = null): ?string
    {
        if ($sequence === 0) {
            return null;
        }
        $row = ($connection ?? $this->connections->connection())->table(WriteGuard::AUDIT_ENTRIES)->where('sequence', $sequence)->first(['fingerprint']);
        if ($row === null) {
            return "The audit trail no longer holds the entry at place {$sequence}, the last one its copy holds: entries were removed from its end.";
        }
        if (! is_string($row->fingerprint ?? null) || $fingerprint === null || ! hash_equals($fingerprint, $row->fingerprint)) {
            return "The audit trail's entry at place {$sequence} is not the one its copy holds there.";
        }

        return null;
    }
}
