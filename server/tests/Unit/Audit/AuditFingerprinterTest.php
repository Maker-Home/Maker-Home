<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Services\Audit\AuditFingerprinter;
use PHPUnit\Framework\TestCase;

/**
 * An entry's fingerprint is the same however the database hands its columns back, and changes with any
 * chained column.
 */
final class AuditFingerprinterTest extends TestCase
{
    /** The fingerprint the code before the rename gave the entry of the case below, when its columns said kind. */
    private const string FINGERPRINT_BEFORE_THE_RENAME = '9789bc753bebaaa23f050b4b7a26fe4b41f6ded103449efc441dae3a738575cc';

    public function test_an_entry_as_inserted_and_as_read_back_has_one_fingerprint(): void
    {
        $fingerprinter = new AuditFingerprinter;
        $inserted = $this->row();
        $moment = (new \DateTimeImmutable($inserted['created_at']))->setTimezone(new \DateTimeZone('+05:00'));
        $readBack = (object) array_merge($inserted, [
            'sequence' => '7',
            'created_at' => rtrim($moment->format('Y-m-d H:i:s.u'), '0').'+05',
            'changes' => '[{"field": "displayName", "after": "x", "auditClass": "ordinary"}]',
        ]);

        $this->assertSame($fingerprinter->fingerprint($inserted), $fingerprinter->fingerprint($readBack));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fingerprinter->fingerprint($inserted));
    }

    public function test_every_chained_column_changes_the_fingerprint(): void
    {
        $fingerprinter = new AuditFingerprinter;
        $original = $fingerprinter->fingerprint($this->row());
        foreach (AuditFingerprinter::CHAINED as $column) {
            $changed = $this->row();
            $changed[$column] = match ($column) {
                'sequence' => 8,
                'created_at' => (new \DateTimeImmutable($changed['created_at']))->modify('+1 second')->format('Y-m-d H:i:s.uP'),
                'changes' => '[]',
                default => 'changed',
            };
            $this->assertNotSame($original, $fingerprinter->fingerprint($changed), $column);
        }
    }

    public function test_a_column_added_later_is_chained_only_where_it_holds_a_value(): void
    {
        $fingerprinter = new AuditFingerprinter;
        $before = $fingerprinter->fingerprint($this->row());
        foreach (AuditFingerprinter::CHAINED_WHEN_SET as $column) {
            $empty = [...$this->row(), $column => null];
            $set = [...$this->row(), $column => 'Session000000000000001'];
            $other = [...$this->row(), $column => 'Session000000000000002'];

            $this->assertSame($before, $fingerprinter->fingerprint($empty), "An entry written before {$column} keeps its fingerprint.");
            $this->assertNotSame($before, $fingerprinter->fingerprint($set), $column);
            $this->assertNotSame($fingerprinter->fingerprint($set), $fingerprinter->fingerprint($other), $column);
        }
    }

    public function test_an_entry_fingerprinted_before_the_columns_said_type_still_verifies_under_either_name(): void
    {
        $fingerprinter = new AuditFingerprinter;
        $row = [...$this->row(), 'created_at' => (new \DateTimeImmutable('@1000000000.5'))->format('Y-m-d H:i:s.uP')];
        $asWritten = [];
        foreach ($row as $column => $value) {
            $asWritten[AuditFingerprinter::HASHED_AS[$column] ?? $column] = $value;
        }

        $this->assertSame(self::FINGERPRINT_BEFORE_THE_RENAME, $fingerprinter->fingerprint($row), 'Read back under the new names.');
        $this->assertSame(self::FINGERPRINT_BEFORE_THE_RENAME, $fingerprinter->fingerprint($asWritten), 'Written under the old names, as on a fresh install before the rename.');
    }

    public function test_a_missing_column_is_refused(): void
    {
        $row = $this->row();
        unset($row['previous_fingerprint']);

        $this->expectException(\InvalidArgumentException::class);
        (new AuditFingerprinter)->fingerprint($row);
    }

    /**
     * An entry's chained columns as the writer inserts them.
     *
     * @return array<string, mixed>
     */
    private function row(): array
    {
        $row = array_fill_keys(AuditFingerprinter::CHAINED, null);
        $created = (new \DateTimeImmutable('today 04:05:06.5', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP');

        return array_merge($row, [
            'public_id' => 'Entry00000000000000001',
            'sequence' => 7,
            'created_at' => $created,
            'type' => 'change',
            'action' => 'created',
            'actor_origin' => 'job',
            'actor_type' => 'system',
            'cause' => 'renewalDue',
            'credential_type' => 'none',
            'record_type' => 'thing',
            'record_public_id' => 'Thing00000000000000001',
            'record_table' => 'things',
            'changes' => '[{"field":"displayName","auditClass":"ordinary","after":"x"}]',
            'address_vouched_by' => 'none',
            'previous_fingerprint' => AuditFingerprinter::GENESIS,
        ]);
    }
}
