<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\Services\Admin\KeptFields;
use Carbon\CarbonImmutable;
use Illuminate\Encryption\Encrypter;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedClock;

/**
 * The fields of a kept form, apart from the session entry (App\Services\Admin\KeptFields): kept under a
 * key until the form's end, encrypted, named on disk by the end and a digest and never by the key, read
 * only before the end, replaced and forgotten by key, and every run-out one removed by any sweep.
 */
final class KeptFieldsTest extends TestCase
{
    private const string KEY = 'aRandomStateTheFormWaitsUnder0001';

    private string $folder;

    private FixedClock $clock;

    private Encrypter $encrypter;

    public function test_fields_kept_are_read_back_until_their_end_and_never_after(): void
    {
        $fields = $this->fields();

        $fields->keep(self::KEY, ['value' => 'aTypedValue4242', 'list' => ['a', 'b']], $this->now() + 60);

        $this->assertSame(['value' => 'aTypedValue4242', 'list' => ['a', 'b']], $fields->read(self::KEY));
        $this->clock->advance(60);
        $this->assertNull($fields->read(self::KEY), 'At its end it is not read.');
        $this->assertSame([], $this->files(), 'And a read at its end removes it.');
    }

    public function test_an_entry_is_encrypted_and_named_by_its_end_and_a_digest_never_by_its_key(): void
    {
        $this->fields()->keep(self::KEY, ['value' => 'aTypedValue4242'], $this->now() + 60);

        $files = $this->files();
        $this->assertCount(1, $files);
        $this->assertStringNotContainsString(self::KEY, basename($files[0]));
        $this->assertStringStartsWith(($this->now() + 60).'-', basename($files[0]));
        $this->assertStringNotContainsString('aTypedValue4242', (string) file_get_contents($files[0]));
    }

    public function test_keeping_again_under_a_key_replaces_and_forgetting_removes(): void
    {
        $fields = $this->fields();
        $fields->keep(self::KEY, ['value' => 'first'], $this->now() + 60);
        $fields->keep('anotherKey', ['value' => 'other'], $this->now() + 60);

        $fields->keep(self::KEY, ['value' => 'second'], $this->now() + 120);

        $this->assertSame(['value' => 'second'], $fields->read(self::KEY));
        $this->assertCount(2, $this->files());
        $fields->forget(self::KEY);
        $this->assertNull($fields->read(self::KEY));
        $this->assertSame(['value' => 'other'], $fields->read('anotherKey'), 'Another key is left as it was.');
    }

    public function test_a_sweep_removes_every_entry_whose_end_has_come_whoever_kept_it(): void
    {
        $fields = $this->fields();
        $fields->keep('oneBrowser', ['value' => 'a'], $this->now() + 30);
        $fields->keep('anotherBrowser', ['value' => 'b'], $this->now() + 90);
        file_put_contents($this->folder.'/notAnEntry.txt', 'left alone');
        $this->clock->advance(31);

        $fields->sweep();

        $this->assertCount(2, $this->files(), 'The one not run out and the file that is no entry stay.');
        $this->assertNull($fields->read('oneBrowser'));
        $this->assertSame(['value' => 'b'], $fields->read('anotherBrowser'));
    }

    public function test_an_entry_another_key_wrote_does_not_read_and_nothing_kept_is_none(): void
    {
        $this->fields()->keep(self::KEY, ['value' => 'a'], $this->now() + 60);

        $this->assertNull((new KeptFields(new Encrypter(random_bytes(32), 'AES-256-CBC'), $this->clock, $this->folder))->read(self::KEY));
        $this->assertNull($this->fields()->read('nothingUnderThisKey'));
        $this->fields()->sweep();
        (new KeptFields($this->encrypter, $this->clock, $this->folder.'/notMadeYet'))->sweep();
        $this->assertNull((new KeptFields($this->encrypter, $this->clock, $this->folder.'/notMadeYet'))->read(self::KEY));
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/keptFields-'.bin2hex(random_bytes(6));
        $this->clock = new FixedClock(CarbonImmutable::now());
        $this->encrypter = new Encrypter(random_bytes(32), 'AES-256-CBC');
    }

    /**
     * The store, on the test's folder, key and clock.
     */
    private function fields(): KeptFields
    {
        return new KeptFields($this->encrypter, $this->clock, $this->folder);
    }

    /**
     * The time now on the test's clock.
     */
    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /**
     * The files in the test's folder.
     *
     * @return list<string>
     */
    private function files(): array
    {
        return glob($this->folder.'/*') ?: [];
    }
}
