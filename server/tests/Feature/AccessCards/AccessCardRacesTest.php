<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Models\AccessCards\AccessCard;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AccessCards\ConcurrentAccessCardWrite;

/**
 * Writes about access cards sent together (docs/design.md ACC-6, ACC-18): each runs in a process of its
 * own, released together from a gate, so they truly meet. One card assigned to two people at once is
 * assigned to one, and the other is told it is taken, whichever goes first. A replacement sent beside an
 * unassign of the card it replaces unassigns that card once, and the new card is assigned.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class AccessCardRacesTest extends AccessCardsTestCase
{
    public function test_one_card_assigned_to_two_people_at_once_is_assigned_to_one_and_the_other_is_told_it_is_taken(): void
    {
        $first = $this->people->person();
        $second = $this->people->person();
        $number = $this->newNumber();

        $responses = $this->runTogether([['assign', [$first->public_id, $number, '']], ['assign', [$second->public_id, $number, '']]]);

        $this->assertContains('accessCardTaken', $responses);
        $made = array_values(array_filter($responses, static fn (string $answer): bool => $answer !== 'accessCardTaken'));
        $this->assertCount(1, $made, implode(', ', $responses));
        $this->assertSame(1, $this->stored(AccessCard::class)->whereIn('person_id', [$first->id, $second->id])->count());
        $this->assertSame(1, $this->stored(AccessCard::class)->where('public_id', $made[0])->whereNull('unassigned_at')->count());
    }

    public function test_a_replacement_beside_an_unassign_of_the_card_it_replaces_unassigns_that_card_once(): void
    {
        $person = $this->people->person();
        $lost = $this->cardOf($person);

        [$replaced, $unassigned] = $this->runTogether([
            ['assign', [$person->public_id, $this->newNumber(), $lost->public_id]],
            ['unassign', [$person->public_id, $lost->public_id]],
        ]);

        $this->assertSame('unassigned', $unassigned);
        $this->assertSame(1, $this->stored(AccessCard::class)->where('public_id', $replaced)->whereNull('unassigned_at')->count(), 'The new card is assigned.');
        $this->assertNotNull($this->stored(AccessCard::class)->whereKey($lost->id)->value('unassigned_at'));
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'accessCard')->where('record_public_id', $lost->public_id)->where('action', 'updated')->count(), 'The card is unassigned once.');
        $this->assertSame(1, DB::table('hook_outbox')->where('name', 'accessCard.unassigned')->whereRaw("ids->>'accessCardId' = ?", [$lost->public_id])->count(), 'The person is told once.');
    }

    /**
     * Run several writes in processes of their own, released together, and give what each printed, in
     * the order they were given.
     *
     * @param  list<array{0: string, 1: list<string>}>  $writes  Each write and what it is given.
     * @return list<string>
     */
    private function runTogether(array $writes): array
    {
        $gate = 'test.gate:accessCardWrite-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($writes as [$write, $values]) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentAccessCardWrite::command($write, $values, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $responses = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $responses[] = $answer;
        }

        return $responses;
    }
}
