<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCardDigestKey;
use App\Services\AccessCards\AccessCardNumbers;
use App\Services\AccessCards\AccessCards;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\Audit\Actor;
use Illuminate\Support\Facades\DB;

/**
 * `mh access card-clashes` (docs/design.md ACC-4, ACC-6): it lists, in pairs by their ids, the cards
 * assigned now whose numbers are one number once leading zeros and the case of letters are ignored, each
 * beside the card of that number assigned first, whether or not their digests are in the one form yet; a
 * card unassigned is no clash. It writes nothing and never prints a number, a digest or whose a card is.
 */
final class CardClashesCommandTest extends AccessCardsTestCase
{
    public function test_with_no_clash_it_says_so_and_with_one_it_lists_the_pair(): void
    {
        $this->cardOf($this->people->person());
        $this->cardOf($this->people->person());
        [$exit, $output] = $this->runCommand('mh:access:card-clashes');
        $this->assertSame([0, 'No two access cards assigned now have the same number.'], [$exit, trim($output)]);

        $base = 'q'.strtolower($this->newNumber());
        $holders = [$this->people->person(), $this->people->person()];
        $first = $this->madeBefore($holders[0], '000'.$base);
        $second = $this->madeBefore($holders[1], strtoupper($base));
        $rows = DB::table('access_cards')->whereIn('id', [$first->id, $second->id])->orderBy('id')->get()->all();
        try {
            [$exit, $output] = $this->runCommand('mh:access:card-clashes');

            $this->assertSame(0, $exit);
            $this->assertSame([[$first->public_id, $second->public_id]], $this->pairsIn($output));
            $this->assertNothingSecretIn($output, $base, [$first, $second], $holders);
            $this->assertEquals($rows, DB::table('access_cards')->whereIn('id', [$first->id, $second->id])->orderBy('id')->get()->all(), 'It writes nothing.');
        } finally {
            $this->app->make(AccessCards::class)->unassign($second);
        }
        [, $output] = $this->runCommand('mh:access:card-clashes');
        $this->assertSame([], $this->pairsIn($output), 'A card unassigned is no clash.');
    }

    public function test_three_cards_of_one_number_are_two_pairs_each_beside_the_card_assigned_first(): void
    {
        $base = 'q'.strtolower($this->newNumber());
        $holders = [$this->people->person(), $this->people->person(), $this->people->person()];
        $first = $this->madeBefore($holders[0], '000'.$base);
        $second = $this->madeBefore($holders[1], strtoupper($base));
        $third = $this->madeBefore($holders[2], '0'.$base);
        try {
            [$exit, $output] = $this->runCommand('mh:access:card-clashes');

            $this->assertSame(0, $exit);
            $this->assertSame([[$first->public_id, $second->public_id], [$first->public_id, $third->public_id]], $this->pairsIn($output));
            $this->assertNothingSecretIn($output, $base, [$first, $second, $third], $holders);
        } finally {
            $this->app->make(AccessCards::class)->unassign($second);
            $this->app->make(AccessCards::class)->unassign($third);
        }
    }

    /**
     * The pairs a run printed, each line after the first a pair of ids.
     *
     * @param  string  $output  What the run printed.
     * @return list<list<string>>
     */
    private function pairsIn(string $output): array
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $output)), static fn (string $line): bool => $line !== ''));
        if (count($lines) === 1 && str_starts_with($lines[0], 'No two')) {
            return [];
        }
        $this->assertStringContainsString('have the same number', $lines[0]);

        return array_map(static fn (string $line): array => explode(' ', $line), array_slice($lines, 1));
    }

    /**
     * That a run's output holds no number, in any case or padding, no digest, and nothing of the holders.
     *
     * @param  string  $output  What the run printed.
     * @param  string  $base  The number shared, in its one form but for the case of its letters.
     * @param  list<AccessCard>  $cards  The cards.
     * @param  list<Person>  $holders  Whose they are.
     */
    private function assertNothingSecretIn(string $output, string $base, array $cards, array $holders): void
    {
        $this->assertStringNotContainsStringIgnoringCase(substr($base, 1), $output, 'No number.');
        $numbers = $this->app->make(AccessCardNumbers::class);
        foreach ([$numbers->digestOf($base), ...array_map(static fn (AccessCard $card): string => (string) DB::table('access_cards')->where('id', $card->id)->value('number_digest'), $cards)] as $digest) {
            $this->assertStringNotContainsString($digest, $output, 'No digest.');
        }
        foreach ($holders as $holder) {
            $this->assertStringNotContainsString($holder->public_id, $output, 'Not whose.');
            $this->assertStringNotContainsString($holder->display_name, $output);
        }
    }

    /**
     * A card assigned to a person as a card was before its number was matched in its one form: its digest
     * made of the number exactly as it was typed.
     *
     * @param  Person  $person  Whose it is.
     * @param  string  $typed  Its number, as it was typed.
     */
    private function madeBefore(Person $person, string $typed): AccessCard
    {
        $card = $this->cardOf($person, 'z'.strtolower($this->newNumber()));
        $number = AccessCardNumber::parse($typed);
        $this->assertNotNull($number);
        $card->number_digest = hash_hmac('sha256', $typed, $this->app->make(AccessCardDigestKey::class)->key());
        $card->encrypted_number = $this->app->make(AccessCardNumbers::class)->encrypt($number);
        $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'test:cardMadeBefore'), static function () use ($card): void {
            DB::transaction(static fn (): bool => $card->save());
        });

        return $this->stored(AccessCard::class)->whereKey($card->id)->sole();
    }
}
