<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Imports\HandLinks;
use App\Support\Imports\UndoneLinks;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;
use Tests\Support\Imports\ConcurrentHandLink;

/**
 * Two links by hand of one undone record to two people at the same moment (docs/design.md MIG-3, R229,
 * R253): each runs in a process of its own, released together from a gate, so their writes truly meet.
 * The ended row is read under a lock, so one links it and the other is answered that the record is linked
 * since, as a later link would be; the row leads to the person the first named.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoHandLinksAtOnceTest extends ImportsTestCase
{
    public function test_two_links_of_one_undone_record_at_once_link_it_once_and_answer_the_other_as_linked_since(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('a1', 'Raced Sample'));
        $this->importFrom($source);
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'a1')->sole();
        $wrong = $this->stored(Person::class)->whereKey($link->localId())->sole();
        $links = $this->app->make(HandLinks::class);
        $this->assertInstanceOf(UndoneLinks::class, $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $links->unlinkPerson($source, $wrong))));
        $first = $this->people->person();
        $second = $this->people->person();
        $gate = 'test.gate:handLinks-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->otherConnection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $runs = [];
        foreach ([$first, $second] as $person) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentHandLink::command($gate, $this->folders->root, $source->id->value, 'a1', $person->public_id)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $runs[] = [$process, $pipes];
        }
        foreach ($runs as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A link did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($runs as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A link failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }
        sort($outcomes);

        $this->assertSame(['linked', 'unknownReference'], $outcomes);
        $row = $this->stored(ImportLink::class)->whereKey($link->id)->sole();
        $this->assertNull($row->ended_at);
        $this->assertContains($row->person_id, [$first->id, $second->id], 'The row leads to the one person linked.');
    }
}
