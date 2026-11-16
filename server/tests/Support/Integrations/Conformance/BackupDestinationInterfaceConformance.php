<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Integrations\BackupDestinationAbility;
use App\Enums\Integrations\BackupType;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `backupDestinationInterface` contract (docs/design.md INT-5, OPS-34): a destination's
 * own test extends it. A backup it stores is held whole, as its checksum says; storing it again stores
 * nothing new; and, where it declares them, it gives the same bytes back, lists it and removes it. Its own
 * test answers without throwing. The files it reads are made in the run's own temp directory.
 */
abstract class BackupDestinationInterfaceConformance extends TestCase
{
    use FactCases;

    /**
     * The plugin under test, for what it says of itself.
     */
    #[\Override]
    protected function reportingPlugin(): object
    {
        return $this->destination();
    }

    /**
     * A destination to try, holding nothing yet.
     */
    abstract protected function destination(): BackupDestinationInterface;

    /**
     * The abilities its manifest declares.
     *
     * @return list<BackupDestinationAbility>
     */
    abstract protected function abilities(): array;

    public function test_its_own_test_says_what_it_found_or_why_it_could_not_test(): void
    {
        $outcome = $this->destination()->selfTest();

        $this->assertNotSame('', trim($outcome instanceof Refusal ? $outcome->message : $outcome->detail), 'It says what it found, or why it could not test.');
    }

    public function test_a_backup_is_held_whole_and_stored_once(): void
    {
        $destination = $this->destination();
        $backup = $this->backup('whole', random_bytes(4096));

        $stored = $destination->store($backup);
        $again = $destination->store($backup);

        $this->assertInstanceOf(StoredBackup::class, $stored);
        $this->assertSame([$backup->sizeBytes, $backup->sha256, BackupType::Database], [$stored->sizeBytes, $stored->sha256, $stored->type]);
        $this->assertInstanceOf(StoredBackup::class, $again);
        $this->assertSame($stored->location, $again->location);
    }

    public function test_what_it_declares_it_does_gives_back_lists_and_removes(): void
    {
        $destination = $this->destination();
        $bytes = random_bytes(2048);
        $stored = $destination->store($this->backup('declared', $bytes));
        $this->assertInstanceOf(StoredBackup::class, $stored);
        $abilities = $this->abilities();

        if (in_array(BackupDestinationAbility::GivesBack, $abilities, true)) {
            $to = $this->file('');
            $this->assertTrue($destination->giveBack($stored, $to));
            $this->assertSame($bytes, file_get_contents($to));
        }
        if (in_array(BackupDestinationAbility::Lists, $abilities, true)) {
            $listed = $destination->stored();
            $this->assertIsArray($listed);
            $this->assertContains($stored->name, array_map(static fn (StoredBackup $one): string => $one->name, $listed));
        }
        if (in_array(BackupDestinationAbility::Removes, $abilities, true)) {
            $this->assertTrue($destination->remove($stored));
            if (in_array(BackupDestinationAbility::Lists, $abilities, true)) {
                $listed = $destination->stored();
                $this->assertIsArray($listed);
                $this->assertNotContains($stored->name, array_map(static fn (StoredBackup $one): string => $one->name, $listed));
            }
        }
        $this->assertSame($bytes, (string) file_get_contents($this->file($bytes)));
    }

    /**
     * A backup of some bytes, in a file of its own.
     *
     * @param  string  $name  Its name's stem.
     * @param  string  $bytes  What it holds.
     */
    private function backup(string $name, string $bytes): BackupObject
    {
        return new BackupObject($name.'-'.bin2hex(random_bytes(6)).'.dump', BackupType::Database, $this->file($bytes), strlen($bytes), hash('sha256', $bytes));
    }

    /**
     * A file of the run's own, holding some bytes.
     *
     * @param  string  $bytes  What it holds.
     */
    private function file(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'backupConformance');
        $this->assertIsString($path);
        file_put_contents($path, $bytes);

        return $path;
    }
}
