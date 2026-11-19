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
 * The cards assigned before a number was matched in its one form are brought to it (docs/design.md ACC-4,
 * ACC-6): each card's digest is made again from its number, and nothing else of the card changes, when it
 * was last changed included; a card whose digest is right already is not written, so run again it
 * changes nothing. Where two cards assigned now become one number, it stops before it writes anything and
 * says how many cards they are, and never a number. Until it has run a card made before is found by no
 * text; after it, whatever zeros lead the number and whatever case its letters have.
 */
final class AccessCardNumberFormMigrationTest extends AccessCardsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_19_672101_bring_each_access_cards_digest_to_the_numbers_one_form.php';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_each_cards_digest_is_made_again_from_its_number_and_run_again_it_changes_nothing(): void
    {
        $typed = '000q'.strtolower($this->newNumber());
        $holder = $this->people->person();
        $assigned = $this->madeBefore($holder, $typed);
        $unassignedTyped = '00R'.$this->newNumber();
        $unassigned = $this->madeBefore($this->people->person(), $unassignedTyped);
        $this->app->make(AccessCards::class)->unassign($unassigned);
        $unassignedBefore = $this->rowOf($unassigned);
        $right = $this->cardOf($this->people->person());
        $rightBefore = $this->rowOf($right);
        $before = $this->rowOf($assigned);
        $now = now()->toDateTimeImmutable();
        $cards = $this->app->make(AccessCards::class);
        $this->assertNull($cards->holderAt($typed, $now), 'Until it has run, a card made before is not found, as it was typed or otherwise.');
        $this->assertNull($cards->holderAt(substr($typed, 3), $now));
        $last = (int) DB::table('audit_entries')->max('id');

        $this->upgrade();

        $numbers = $this->app->make(AccessCardNumbers::class);
        $after = $this->rowOf($assigned);
        $this->assertSame($numbers->digestOf(substr($typed, 3)), $after['number_digest']);
        $this->assertSame(array_diff_key($before, ['number_digest' => true]), array_diff_key($after, ['number_digest' => true]), 'Nothing else of the card changed.');
        $this->assertSame($numbers->digestOf($unassignedTyped), $this->rowOf($unassigned)['number_digest'], 'An unassigned card is brought to the form too.');
        $this->assertSame(array_diff_key($unassignedBefore, ['number_digest' => true]), array_diff_key($this->rowOf($unassigned), ['number_digest' => true]));
        $this->assertSame($rightBefore, $this->rowOf($right), 'A card in the form already is left as it is.');
        $this->assertSame($typed, $this->numberOf($assigned), 'The number stays as it was typed.');
        foreach ([$typed, substr($typed, 3), strtoupper($typed)] as $n => $text) {
            $this->assertSame($holder->public_id, $cards->holderAt($text, $now)?->value, "After, scan {$n} finds the card.");
        }
        $entries = DB::table('audit_entries')->where('id', '>', $last)->get(['record_public_id', 'actor_type', 'cause']);
        $this->assertEqualsCanonicalizing([$assigned->public_id, $unassigned->public_id], $entries->pluck('record_public_id')->all(), 'Each card changed is on the audit path, once.');
        foreach ($entries as $entry) {
            $this->assertSame(['system', 'migration:accessCardNumberForm'], [$entry->actor_type, $entry->cause]);
        }

        $last = (int) DB::table('audit_entries')->max('id');
        $this->upgrade();
        $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it changes nothing.');
        $this->assertSame($after, $this->rowOf($assigned));
    }

    public function test_two_cards_assigned_now_that_become_one_number_stop_it_with_their_count_and_nothing_is_written(): void
    {
        $base = 'q'.strtolower($this->newNumber());
        $first = $this->madeBefore($this->people->person(), '000'.$base);
        $second = $this->madeBefore($this->people->person(), strtoupper($base));
        $pending = $this->madeBefore($this->people->person(), '00'.$this->newNumber());
        $rows = array_map($this->rowOf(...), [$first, $second, $pending]);
        $last = (int) DB::table('audit_entries')->max('id');

        try {
            try {
                $this->upgrade();
                $this->fail('Two cards that become one number were brought to the form.');
            } catch (\RuntimeException $stopped) {
                $this->assertSame('2 access cards assigned now have the same number as another once leading zeros and the case of letters are ignored. Nothing was changed. Unassign or replace each of them by hand, then run the upgrade again.', $stopped->getMessage());
            }
            $this->assertSame($rows, array_map($this->rowOf(...), [$first, $second, $pending]), 'Nothing was written, to these cards or to the one beside them.');
            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count());
        } finally {
            $this->app->make(AccessCards::class)->unassign($second);
        }

        $this->upgrade();
        $numbers = $this->app->make(AccessCardNumbers::class);
        $this->assertSame($numbers->digestOf($base), $this->rowOf($first)['number_digest'], 'Once one is unassigned by hand, it runs.');
        $this->assertSame($this->rowOf($first)['number_digest'], $this->rowOf($second)['number_digest'], 'The one unassigned is in the form too, and neither was merged or dropped.');
    }

    /**
     * Run the migration, in a transaction of its own, as the upgrade runs it.
     */
    private function upgrade(): void
    {
        DB::transaction(static function (): void {
            (require database_path(self::MIGRATION))->up();
        });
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

    /**
     * A card's row as it is stored now, every column.
     *
     * @param  AccessCard  $card  The card.
     * @return array<string, mixed>
     */
    private function rowOf(AccessCard $card): array
    {
        return (array) DB::table('access_cards')->where('id', $card->id)->sole();
    }

    /**
     * A card's number, read back from its row.
     *
     * @param  AccessCard  $card  The card.
     */
    private function numberOf(AccessCard $card): string
    {
        return $this->app->make(AccessCardNumbers::class)->numberOf($this->stored(AccessCard::class)->whereKey($card->id)->sole())->text();
    }
}
