<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFactReporter;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\StorageEntry;
use App\Contracts\Capabilities\StorageInterface;
use App\Contracts\Capabilities\StorageObject;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * A working storage plugin in memory (docs/design.md INT-5, section 6.2): it keeps each object's bytes
 * under its name, gives them back, lists them in byte order and removes them, and refuses a name that is
 * not a plain path of segments, as a real store must.
 */
final class FakeStoragePlugin implements PluginFactReporter, StorageInterface
{
    /** One segment of a name, as the conformance suite holds every plugin to. */
    private const string SEGMENT = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/';

    /** @var array<string, string> What it holds, by location. */
    private array $held = [];

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'The fake store is ready.');
    }

    /**
     * Keep an object's bytes.
     *
     * @param  StorageObject  $object  The object.
     */
    #[\Override]
    public function put(StorageObject $object): StorageEntry|Refusal
    {
        if (! self::plain($object->name)) {
            return self::outside();
        }
        $object->content->rewind();
        $bytes = '';
        while (! $object->content->eof()) {
            $bytes .= (string) $object->content->fread(65536);
        }
        if (strlen($bytes) !== $object->sizeBytes || hash('sha256', $bytes) !== $object->sha256) {
            return new Refusal(RefusalCode::Unavailable, 'The copy does not match the file it was made from.', 'The fake store checks what it is given.');
        }
        $this->held[$object->name] = $bytes;

        return new StorageEntry($object->name, $object->sizeBytes, $object->sha256);
    }

    /**
     * Give a held object's bytes back as a stream.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function open(StorageEntry $entry): \SplFileObject|Refusal
    {
        if (! self::plain($entry->location)) {
            return self::outside();
        }
        if (! isset($this->held[$entry->location])) {
            return StandardRefusals::notFound();
        }
        $stream = new \SplFileObject('php://temp', 'w+b');
        $stream->fwrite($this->held[$entry->location]);
        $stream->rewind();

        return $stream;
    }

    /**
     * Whether it holds an object.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function holds(StorageEntry $entry): bool|Refusal
    {
        return self::plain($entry->location) ? isset($this->held[$entry->location]) : self::outside();
    }

    /**
     * Remove a held object.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function remove(StorageEntry $entry): true|Refusal
    {
        if (! self::plain($entry->location)) {
            return self::outside();
        }
        if (! isset($this->held[$entry->location])) {
            return StandardRefusals::notFound();
        }
        unset($this->held[$entry->location]);

        return true;
    }

    /**
     * The locations it holds, in byte order, a page at a time.
     *
     * @param  ?string  $after  The last location of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function held(?string $after, int $limit): array
    {
        $locations = array_map(strval(...), array_keys($this->held));
        usort($locations, strcmp(...));
        $locations = array_values(array_filter($locations, static fn (string $location): bool => $after === null || strcmp($location, $after) > 0));

        return array_slice($locations, 0, max(0, $limit));
    }

    /**
     * Whether a name is a plain path of segments.
     *
     * @param  string  $name  The name.
     */
    private static function plain(string $name): bool
    {
        foreach (explode('/', $name) as $segment) {
            if (preg_match(self::SEGMENT, $segment) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The refusal of a name outside the store.
     */
    private static function outside(): Refusal
    {
        return new Refusal(RefusalCode::Malformed, 'That name would reach outside the store.', 'A name is a plain path of segments.');
    }

    /**
     * It says one line of itself, as a plugin that declares it may.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function facts(): array
    {
        return [new PluginFact('Type', 'A fake store in memory')];
    }

    /**
     * None: it meets no problem with its settings that it keeps.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        return [];
    }
}
