<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\StorageInterface;
use App\Contracts\Capabilities\StorageObject;
use App\Contracts\Capabilities\StoredObject;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\StorageAbility;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `storageInterface` contract (INT-5, `docs/reference/pluginsAndHooks.md`, SEC-17): a
 * plugin's own test extends it. An object it keeps is held whole under its name, as its size and
 * checksum say, and given back byte for byte; putting it again stores nothing new; putting other bytes
 * under the name replaces them; it says whether it holds one; removing one leaves it not held and not
 * found; a name or a location that would reach outside its store, or that is not a plain path of
 * segments by any spelling (an encoded dot, a backslash, an empty segment, a closing slash, a closing line
 * feed), is refused as invalidArgument by every call and nothing is kept; and, where it declares it, it lists what it holds in byte order, a page at a time. Its own test
 * answers without throwing. Every name is a fresh one, so a store that keeps what earlier tests put still
 * passes.
 */
abstract class StorageInterfaceConformance extends TestCase
{
    use DetailCases;

    /**
     * The plugin under test, for what it says of itself.
     */
    #[\Override]
    protected function reportingPlugin(): object
    {
        return $this->plugin();
    }

    /**
     * A plugin to try.
     */
    abstract protected function plugin(): StorageInterface;

    /**
     * The abilities its manifest declares.
     *
     * @return list<StorageAbility>
     */
    abstract protected function abilities(): array;

    public function test_its_own_test_says_what_it_found_or_why_it_could_not_test(): void
    {
        $outcome = $this->plugin()->selfTest();

        $this->assertNotSame('', trim($outcome instanceof Refusal ? $outcome->message : $outcome->detail), 'It says what it found, or why it could not test.');
    }

    public function test_an_object_is_held_whole_given_back_byte_for_byte_and_stored_once(): void
    {
        $plugin = $this->plugin();
        $bytes = random_bytes(200_000);
        $object = $this->object($this->freshName('whole'), $bytes);

        $entry = $plugin->put($object);
        $again = $plugin->put($this->object($object->path, $bytes));

        $this->assertInstanceOf(StoredObject::class, $entry);
        $this->assertSame([strlen($bytes), hash('sha256', $bytes)], [$entry->sizeBytes, $entry->sha256]);
        $this->assertInstanceOf(StoredObject::class, $again);
        $this->assertSame($entry->path, $again->path);
        $this->assertTrue($plugin->exists($entry));
        $this->assertSame($bytes, $this->read($plugin->readStream($entry)));
    }

    public function test_other_bytes_put_under_a_name_replace_what_it_held(): void
    {
        $plugin = $this->plugin();
        $name = $this->freshName('replaced');
        $first = $plugin->put($this->object($name, 'the first bytes'));

        $second = $plugin->put($this->object($name, 'the second bytes'));

        $this->assertInstanceOf(StoredObject::class, $first);
        $this->assertInstanceOf(StoredObject::class, $second);
        $this->assertSame('the second bytes', $this->read($plugin->readStream($second)));
    }

    public function test_an_empty_object_is_kept_too(): void
    {
        $plugin = $this->plugin();

        $entry = $plugin->put($this->object($this->freshName('empty'), ''));

        $this->assertInstanceOf(StoredObject::class, $entry);
        $this->assertSame(0, $entry->sizeBytes);
        $this->assertSame('', $this->read($plugin->readStream($entry)));
    }

    public function test_a_removed_object_is_not_held_and_not_found(): void
    {
        $plugin = $this->plugin();
        $entry = $plugin->put($this->object($this->freshName('removed'), 'bytes'));
        $this->assertInstanceOf(StoredObject::class, $entry);

        $removed = $plugin->delete($entry);

        $this->assertTrue($removed);
        $this->assertFalse($plugin->exists($entry));
        $this->assertSame(RefusalCode::NotFound, $this->codeOf($plugin->readStream($entry)));
        $this->assertSame(RefusalCode::NotFound, $this->codeOf($plugin->delete($entry)));
    }

    public function test_a_name_or_a_location_that_climbs_out_is_refused_and_nothing_is_kept(): void
    {
        $plugin = $this->plugin();
        $outside = '../'.$this->freshName('outside');
        $climbing = ['../'.$this->freshName('climbing'), $this->freshName('deep').'/../../'.$this->freshName('out'), '/'.$this->freshName('rooted'), $this->freshName('dot').'/./x', '.hidden'];

        foreach ($climbing as $name) {
            $this->assertSame(RefusalCode::InvalidArgument, $this->codeOf($plugin->put($this->object($name, 'bytes'))), $name);
        }
        $entry = new StoredObject($outside, 5, hash('sha256', 'bytes'));
        $this->assertSame(RefusalCode::InvalidArgument, $this->codeOf($plugin->readStream($entry)));
        $this->assertSame(RefusalCode::InvalidArgument, $this->codeOf($plugin->exists($entry)));
        $this->assertSame(RefusalCode::InvalidArgument, $this->codeOf($plugin->delete($entry)));
    }

    public function test_a_name_that_climbs_out_by_another_spelling_is_refused_everywhere_and_nothing_is_kept(): void
    {
        $plugin = $this->plugin();
        $stem = 'spelled'.bin2hex(random_bytes(6));
        $spellings = ["{$stem}/%2e%2e/x", "%2e%2e%2f{$stem}", "{$stem}\\..\\x", "{$stem}//b", "{$stem}/", "{$stem}/..", "{$stem}/x\n", "{$stem}/x\r", "{$stem}/x "];
        $before = in_array(StorageAbility::Lists, $this->abilities(), true) ? $plugin->list(null, 100_000) : null;

        foreach ($spellings as $name) {
            $this->assertSame(RefusalCode::InvalidArgument, $this->codeOf($plugin->put($this->object($name, 'bytes'))), json_encode($name, JSON_THROW_ON_ERROR));
            $entry = new StoredObject($name, 5, hash('sha256', 'bytes'));
            $this->assertSame(RefusalCode::InvalidArgument, $this->codeOf($plugin->readStream($entry)), json_encode($name, JSON_THROW_ON_ERROR));
            $this->assertSame(RefusalCode::InvalidArgument, $this->codeOf($plugin->exists($entry)), json_encode($name, JSON_THROW_ON_ERROR));
            $this->assertSame(RefusalCode::InvalidArgument, $this->codeOf($plugin->delete($entry)), json_encode($name, JSON_THROW_ON_ERROR));
        }
        foreach (["{$stem}/x", "{$stem}/b", $stem] as $plain) {
            $this->assertFalse($plugin->exists(new StoredObject($plain, 5, hash('sha256', 'bytes'))), "Nothing was kept under {$plain}.");
        }
        if ($before !== null) {
            $this->assertSame($before, $plugin->list(null, 100_000), 'A refused put kept nothing anywhere the store lists.');
        }
    }

    public function test_what_it_declares_it_lists_in_byte_order_a_page_at_a_time(): void
    {
        if (! in_array(StorageAbility::Lists, $this->abilities(), true)) {
            $this->expectNotToPerformAssertions();

            return;
        }
        $plugin = $this->plugin();
        $stem = $this->freshName('listed');
        $names = [$stem.'/b', $stem.'/a/c', $stem.'/a/b'];
        foreach ($names as $name) {
            $this->assertInstanceOf(StoredObject::class, $plugin->put($this->object($name, $name)));
        }
        $sorted = $names;
        sort($sorted, SORT_STRING);

        $all = $plugin->list(null, 10_000);
        $this->assertIsArray($all);
        $page = $plugin->list($sorted[0], 1);

        $this->assertSame($sorted, array_values(array_filter($all, static fn (string $location): bool => str_starts_with($location, $stem.'/'))));
        $this->assertSame([$sorted[1]], $page, 'A page begins after the location given and holds no more than asked.');
    }

    /**
     * A fresh name, of one segment or several.
     *
     * @param  string  $stem  Its stem.
     */
    protected function freshName(string $stem): string
    {
        return $stem.bin2hex(random_bytes(6)).'/'.bin2hex(random_bytes(4));
    }

    /**
     * An object of some bytes, in a stream of its own.
     *
     * @param  string  $name  Its name.
     * @param  string  $bytes  What it holds.
     */
    protected function object(string $name, string $bytes): StorageObject
    {
        $stream = new \SplFileObject('php://temp', 'w+b');
        $stream->fwrite($bytes);
        $stream->rewind();

        return new StorageObject($name, $stream, strlen($bytes), hash('sha256', $bytes));
    }

    /**
     * Everything a stream holds, from its start.
     *
     * @param  \SplFileObject|Refusal  $opened  What opening gave.
     */
    private function read(\SplFileObject|Refusal $opened): string
    {
        $this->assertInstanceOf(\SplFileObject::class, $opened);
        $opened->rewind();
        $bytes = '';
        while (! $opened->eof()) {
            $bytes .= (string) $opened->fread(65536);
        }

        return $bytes;
    }

    /**
     * The code of an answer that must be a refusal.
     *
     * @param  StoredObject|\SplFileObject|bool|Refusal  $result  The answer.
     */
    private function codeOf(StoredObject|\SplFileObject|bool|Refusal $result): RefusalCode
    {
        $this->assertInstanceOf(Refusal::class, $result);

        return $result->code;
    }
}
