<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\People\ChildrenPendingSignIn;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Imports\ImportLinkType;
use App\Models\AccessCards\AccessCard;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCardNumbers;
use App\Services\AccessCards\AccessCards;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;
use App\Support\Api\PageRequest;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\Support\AccessCards\ScriptedChildrenPendingSignIn;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * The import brings the first and the second access card each person's record names, through the access cards part,
 * taking nothing from anyone, and a card's number is a secret (MIG-2, ACC-6, ACC-18).
 *
 * Every number here is made up: it holds letters, which no card of the organization carries. The tests marked slow are
 * out of the default run: `mh test phpunit integration --group slow`.
 */
final class ImportAccessCardsTest extends ImportsTestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
    }

    public function test_a_first_and_a_second_card_are_brought_for_a_person_made_and_a_second_run_changes_nothing(): void
    {
        $source = $this->source();
        [$first, $second] = [self::number(), self::number()];
        $this->held->hold($source->name(), self::personRecord('c1', 'Cedar Sample', [ImportFields::ACCESS_CARD => $first, ImportFields::SECOND_ACCESS_CARD => $second]));

        $run = $this->importFrom($source);

        $this->assertNull($run->failure);
        $person = $this->person($source, 'c1');
        $cards = $this->cardsOf($person);
        $this->assertCount(2, $cards);
        $numbers = $this->app->make(AccessCardNumbers::class);
        $this->assertTrue($numbers->numberOf($cards[0])->text() === $first && $numbers->numberOf($cards[1])->text() === $second, 'Each card reads back as the number brought, the first then the second.');
        $link = $this->linkOf($source, 'c1');
        foreach ($cards as $card) {
            $this->assertSame([AccessCards::DEFAULT_NAME, $link->id, null, null, null], [$card->name, $card->import_link_id, $card->assigned_by_person_id, $card->assigned_by_integration_key_id, $card->unassigned_at]);
        }
        $this->assertContains(['access cards', 2, 2], $this->comparison($run));
        $this->assertSame([], $this->differencesOf($run));
        $this->assertFalse(TableText::anyHolds(['hook_outbox', 'messages'], $cards[0]->public_id) || TableText::anyHolds(['hook_outbox', 'messages'], $cards[1]->public_id), 'The import announces no card and tells nobody.');

        $again = $this->importFrom($source);

        $this->assertSame([0, 0, 1], [$again->madeCount, $again->changedCount, $again->unchangedCount], 'A second run brings nothing again.');
        $this->assertCount(2, $this->cardsOf($person));
        $this->assertContains(['access cards', 2, 2], $this->comparison($again));
    }

    public function test_cards_are_brought_for_a_person_linked_already_and_one_number_in_both_fields_is_one_card(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('c2', 'Clover Sample'));
        $this->importFrom($source);
        $person = $this->person($source, 'c2');
        $this->assertSame([], $this->cardsOf($person));
        $number = self::number();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('c2', 'Clover Sample', [ImportFields::ACCESS_CARD => $number, ImportFields::SECOND_ACCESS_CARD => '000'.$number]));

        $run = $this->importFrom($source);

        $this->assertSame(1, $run->changedCount, 'Bringing a card changes the person.');
        $this->assertCount(1, $this->cardsOf($person), 'The same number twice, with leading zeros or not, is one card.');
        $this->assertContains(['access cards', 1, 1], $this->comparison($run));
    }

    public function test_a_card_assigned_to_another_person_here_is_left_with_them_and_listed(): void
    {
        $source = $this->source();
        $number = self::number();
        $holder = $this->people->person();
        $this->assignHere($holder, $number);
        $this->held->hold($source->name(), self::personRecord('c3', 'Cress Sample', [ImportFields::SECOND_ACCESS_CARD => $number]));

        $run = $this->importFrom($source);

        $person = $this->person($source, 'c3');
        $this->assertSame([], $this->cardsOf($person));
        $this->assertCount(1, $this->cardsOf($holder), 'Nobody loses a card to an import.');
        $this->assertSame([['people', 'c3', 'Their second access card is assigned to another person here, so it is not assigned to them.', $person->id]], $this->differencesOf($run));
        $this->assertContains(['access cards', 1, 0], $this->comparison($run));
    }

    public function test_a_card_unassigned_here_after_it_was_brought_is_not_brought_back(): void
    {
        $source = $this->source();
        $number = self::number();
        $this->held->hold($source->name(), self::personRecord('c4', 'Cumin Sample', [ImportFields::ACCESS_CARD => $number]));
        $this->importFrom($source);
        $person = $this->person($source, 'c4');
        $brought = $this->cardsOf($person)[0];
        DB::transaction(fn (): AccessCard => $this->app->make(AccessCards::class)->unassign($brought));

        $run = $this->importFrom($source);

        $this->assertSame(1, $this->stored(AccessCard::class)->where('person_id', $person->id)->count(), 'No card is assigned again.');
        $this->assertNotNull($this->stored(AccessCard::class)->whereKey($brought->id)->value('unassigned_at'));
        $this->assertSame([['people', 'c4', 'Their first access card was unassigned from them here, so it is not assigned again.', $person->id]], $this->differencesOf($run));
        $this->assertSame(1, $run->unchangedCount);
    }

    public function test_a_child_who_has_never_signed_in_is_given_no_card_and_is_listed(): void
    {
        $source = $this->source();
        $children = new ScriptedChildrenPendingSignIn;
        $this->swap(ChildrenPendingSignIn::class, $children);
        $this->app->forgetInstance(AccessCards::class);
        $this->held->hold($source->name(), self::personRecord('c5', 'Chive Sample'));
        $this->importFrom($source);
        $person = $this->person($source, 'c5');
        $children->awaiting = [$person->public_id];
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('c5', 'Chive Sample', [ImportFields::ACCESS_CARD => self::number()]));

        $run = $this->importFrom($source);

        $this->assertSame([], $this->cardsOf($person));
        $this->assertSame([['people', 'c5', 'Their first access card is not assigned: they have not set up their own way to sign in yet.', $person->id]], $this->differencesOf($run));
    }

    public function test_a_value_that_is_no_card_number_is_not_brought_and_is_listed(): void
    {
        $source = $this->source();
        $number = self::number();
        $this->held->hold($source->name(), self::personRecord('c6', 'Caraway Sample', [ImportFields::ACCESS_CARD => 'ZZ-'.$number, ImportFields::SECOND_ACCESS_CARD => '   ']));

        $run = $this->importFrom($source);

        $person = $this->person($source, 'c6');
        $this->assertSame(1, $run->madeCount, 'The person is still placed.');
        $this->assertSame([], $this->cardsOf($person), 'An empty field names no card.');
        $this->assertSame([['people', 'c6', 'Their first access card field at the source does not hold a card number, so no card is brought from it. A card number is letters and digits only, or a facility code and a card number joined by a dash.', $person->id]], $this->differencesOf($run));
        $this->assertSame([['field' => ImportFields::ACCESS_CARD, 'source' => 'ZZ-'.$number, 'here' => null]], $this->entryOf($run, 'people', 'c6')->differences, 'The line carries the value as the source gives it, for an admin to correct there.');
        $this->assertContains(['access cards', 1, 0], $this->comparison($run));
    }

    public function test_a_card_the_source_no_longer_names_stays_assigned_and_is_listed(): void
    {
        $source = $this->source();
        $old = self::number();
        $this->held->hold($source->name(), self::personRecord('c7', 'Coriander Sample', [ImportFields::ACCESS_CARD => $old]));
        $this->importFrom($source);
        $person = $this->person($source, 'c7');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('c7', 'Coriander Sample', [ImportFields::ACCESS_CARD => '']));

        $run = $this->importFrom($source);

        $cards = $this->cardsOf($person);
        $this->assertTrue(count($cards) === 1 && $cards[0]->unassigned_at === null, 'A field left empty unassigns nothing.');
        $this->assertSame([['people', 'c7', 'The source no longer names an access card the import brought for them. It stays assigned here.', $person->id]], $this->differencesOf($run));
        $this->assertSame(["Unassign it in the Access section of the person's page if it is no longer theirs", 'here'], $this->stepOf($run, 'people', 'c7'));
    }

    public function test_a_changed_number_replaces_the_card_the_import_brought_from_that_field(): void
    {
        $source = $this->source();
        [$first, $second] = [self::number(), self::number()];
        $this->held->hold($source->name(), self::personRecord('r1', 'Rue Sample', [ImportFields::ACCESS_CARD => $first, ImportFields::SECOND_ACCESS_CARD => $second]));
        $this->importFrom($source);
        $person = $this->person($source, 'r1');
        $replaced = 'Their first access card changed at the source, so the card the import brought from it before is unassigned here as replaced.';

        foreach ([[self::number(), $second, $replaced], [self::number(), $second, $replaced]] as $change => [$newFirst, $newSecond, $words]) {
            $this->held->clear($source->name());
            $this->held->hold($source->name(), self::personRecord('r1', 'Rue Sample', [ImportFields::ACCESS_CARD => $newFirst, ImportFields::SECOND_ACCESS_CARD => $newSecond]));
            $run = $this->importFrom($source);

            $this->assertSame([['people', 'r1', $words, $person->id]], $this->differencesOf($run), "Change {$change} of the first card.");
            $this->assertSame(2, $this->stored(AccessCard::class)->where('person_id', $person->id)->whereNull('unassigned_at')->count(), 'The person holds the two cards the source names, and no more.');
            $this->assertSame(1, $run->changedCount);
        }
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('r1', 'Rue Sample', [ImportFields::ACCESS_CARD => $newFirst, ImportFields::SECOND_ACCESS_CARD => self::number()]));

        $run = $this->importFrom($source);

        $this->assertSame([['people', 'r1', 'Their second access card changed at the source, so the card the import brought from it before is unassigned here as replaced.', $person->id]], $this->differencesOf($run));
        $this->assertSame(2, $this->stored(AccessCard::class)->where('person_id', $person->id)->whereNull('unassigned_at')->count());
        $this->assertSame(5, $this->stored(AccessCard::class)->where('person_id', $person->id)->count(), 'Each card replaced is unassigned, never deleted.');
    }

    public function test_a_new_number_assigned_to_another_person_here_leaves_the_card_brought_before_assigned(): void
    {
        $source = $this->source();
        $new = self::number();
        $this->assignHere($this->people->person(), $new);

        [$run, $person, $before] = $this->changeFirstCard($source, 'v1', $new);

        $this->assertNull($this->stored(AccessCard::class)->whereKey($before->id)->value('unassigned_at'), 'A refused new number leaves the card as it was.');
        $this->assertSame([['people', 'v1', 'Their first access card is assigned to another person here, so it is not assigned to them.', $person->id]], $this->differencesOf($run));
    }

    public function test_a_new_number_another_record_names_first_leaves_the_card_brought_before_assigned(): void
    {
        $source = $this->source();
        $new = self::number();

        [$run, $person, $before] = $this->changeFirstCard($source, 'v2', $new, self::personRecord('v0', 'Vetch Sample', [ImportFields::ACCESS_CARD => $new]));

        $this->assertNull($this->stored(AccessCard::class)->whereKey($before->id)->value('unassigned_at'), 'A refused new number leaves the card as it was.');
        $this->assertSame([['people', 'v2', 'Another record at the source names their first access card too, so it is not assigned to them. Two records there name one card.', $person->id]], $this->differencesOf($run));
    }

    public function test_a_new_number_once_unassigned_from_the_person_leaves_the_card_brought_before_assigned(): void
    {
        $source = $this->source();
        $new = self::number();
        $this->held->hold($source->name(), self::personRecord('v3', 'Violet Sample', [ImportFields::ACCESS_CARD => self::number()]));
        $this->importFrom($source);
        $person = $this->person($source, 'v3');
        $this->assignHere($person, $new);
        $cards = $this->cardsOf($person);
        DB::transaction(fn (): AccessCard => $this->app->make(AccessCards::class)->unassign($cards[1]));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('v3', 'Violet Sample', [ImportFields::ACCESS_CARD => $new]));

        $run = $this->importFrom($source);

        $this->assertNull($this->stored(AccessCard::class)->whereKey($cards[0]->id)->value('unassigned_at'), 'A refused new number leaves the card as it was.');
        $this->assertSame([['people', 'v3', 'Their first access card was unassigned from them here, so it is not assigned again.', $person->id]], $this->differencesOf($run));
    }

    public function test_a_card_changed_here_by_an_admin_is_left_alone_when_the_source_changes_its_number(): void
    {
        $source = $this->source();
        $number = self::number();
        $this->held->hold($source->name(), self::personRecord('r2', 'Rocket Sample', [ImportFields::ACCESS_CARD => $number]));
        $this->importFrom($source);
        $person = $this->person($source, 'r2');
        DB::transaction(fn (): AccessCard => $this->app->make(AccessCards::class)->unassign($this->cardsOf($person)[0]));
        $this->assignHere($person, $number);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('r2', 'Rocket Sample', [ImportFields::ACCESS_CARD => self::number()]));

        $run = $this->importFrom($source);

        $byHand = $this->stored(AccessCard::class)->where('person_id', $person->id)->whereNull('import_link_id')->sole();
        $this->assertNull($byHand->unassigned_at, 'A card assigned by hand is never unassigned by a run.');
        $this->assertSame(2, $this->stored(AccessCard::class)->where('person_id', $person->id)->whereNull('unassigned_at')->count(), 'The new number is brought beside it.');
        $this->assertSame([['people', 'r2', 'Their first access card changed at the source. The card it named before was assigned here by hand, so it stays assigned.', $person->id]], $this->differencesOf($run));
        $this->assertSame(["Unassign it in the Access section of the person's page if it is no longer theirs", 'here'], $this->stepOf($run, 'people', 'r2'));
    }

    public function test_two_records_that_name_one_card_bring_it_to_the_first_read_and_list_the_other_as_a_clash_at_the_source(): void
    {
        $source = $this->source();
        $number = self::number();
        $this->held->hold($source->name(), self::personRecord('d1', 'Dill Sample', [ImportFields::ACCESS_CARD => $number]), self::personRecord('d2', 'Dock Sample', [ImportFields::SECOND_ACCESS_CARD => $number]));

        $run = $this->importFrom($source);

        $this->assertCount(1, $this->cardsOf($this->person($source, 'd1')));
        $other = $this->person($source, 'd2');
        $this->assertSame([], $this->cardsOf($other));
        $this->assertSame([['people', 'd2', 'Another record at the source names their second access card too, so it is not assigned to them. Two records there name one card.', $other->id]], $this->differencesOf($run));
        $this->assertSame([['field' => ImportFields::SECOND_ACCESS_CARD, 'source' => $number, 'here' => null]], $this->entryOf($run, 'people', 'd2')->differences, 'The line carries the number the two records name.');
        $this->assertContains(['access cards', 2, 1], $this->comparison($run));
    }

    public function test_of_a_person_merged_from_two_records_only_the_link_that_stands_brings_cards(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('m1', 'Mallow Sample', [ImportFields::ACCESS_CARD => self::number()]), self::personRecord('m2', 'Myrtle Sample', [ImportFields::ACCESS_CARD => self::number()]));
        $this->importFrom($source);
        $kept = $this->person($source, 'm1');
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $this->person($source, 'm2')));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('m1', 'Mallow Sample', [ImportFields::ACCESS_CARD => $this->numberOfFirstCard($kept)]), self::personRecord('m2', 'Myrtle Sample', [ImportFields::ACCESS_CARD => self::number()]));

        $this->importFrom($source);

        $cards = $this->cardsOf($kept);
        $this->assertCount(2, $cards, 'Both cards moved with the merge, and the other record brings no new one.');
        $this->assertSame([null, null], [$cards[0]->unassigned_at, $cards[1]->unassigned_at], 'And the other record unassigns nothing.');
    }

    public function test_a_card_unassigned_then_assigned_by_hand_to_another_and_unassigned_again_is_not_brought_back(): void
    {
        $source = $this->source();
        $number = self::number();
        $this->held->hold($source->name(), self::personRecord('u1', 'Uva Sample', [ImportFields::ACCESS_CARD => $number]));
        $this->importFrom($source);
        $person = $this->person($source, 'u1');
        $cards = $this->app->make(AccessCards::class);
        DB::transaction(fn (): AccessCard => $cards->unassign($this->cardsOf($person)[0]));
        $other = $this->people->person();
        $this->assignHere($other, $number);
        DB::transaction(fn (): AccessCard => $cards->unassign($this->cardsOf($other)[0]));

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(AccessCard::class)->whereIn('person_id', [$person->id, $other->id])->whereNull('unassigned_at')->count());
        $this->assertSame([['people', 'u1', 'Their first access card was unassigned from them here, so it is not assigned again.', $person->id]], $this->differencesOf($run));
    }

    public function test_a_childs_second_card_is_not_assigned_and_is_listed(): void
    {
        $source = $this->source();
        $children = new ScriptedChildrenPendingSignIn;
        $this->swap(ChildrenPendingSignIn::class, $children);
        $this->held->hold($source->name(), self::personRecord('k1', 'Kale Sample'));
        $this->importFrom($source);
        $child = $this->person($source, 'k1');
        $children->awaiting = [$child->public_id];
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('k1', 'Kale Sample', [ImportFields::SECOND_ACCESS_CARD => self::number()]));

        $run = $this->importFrom($source);

        $this->assertSame([], $this->cardsOf($child));
        $this->assertSame([['people', 'k1', 'Their second access card is not assigned: they have not set up their own way to sign in yet.', $child->id]], $this->differencesOf($run));
    }

    public function test_a_dry_run_never_holds_the_lock_an_admins_assign_takes_and_lists_and_counts_as_the_real_run_after_it(): void
    {
        $source = $this->source();
        $taken = self::number();
        $this->assignHere($this->people->person(), $taken);
        $plain = [self::personRecord('y1', 'Yarrow Sample'), self::personRecord('y2', 'Yew Sample'), self::personRecord('y3', 'Yucca Sample')];
        $this->held->hold($source->name(), ...$plain);
        $this->importFrom($source);
        $shared = self::number();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('y1', 'Yarrow Sample', [ImportFields::ACCESS_CARD => $shared]), self::personRecord('y2', 'Yew Sample', [ImportFields::ACCESS_CARD => self::number(), ImportFields::SECOND_ACCESS_CARD => $shared]), self::personRecord('y3', 'Yucca Sample', [ImportFields::ACCESS_CARD => $taken]));
        $free = [];
        $this->swap(ChildrenPendingSignIn::class, new class($free, $this->otherConnection()) implements ChildrenPendingSignIn
        {
            /**
             * @param  list<bool>  $free  Whether an admin's assign could take the cards' lock, at each ask.
             * @param  \PDO  $other  Another connection, standing in for an admin's request.
             */
            public function __construct(public array &$free, private \PDO $other) {}

            /**
             * Nobody awaits it; at each ask, whether another request could take the cards' lock now.
             *
             * @param  Person  $person  The person.
             */
            #[\Override]
            public function isPendingSignIn(Person $person): bool
            {
                $this->other->beginTransaction();
                $asked = $this->other->query("SELECT CASE WHEN pg_try_advisory_xact_lock(hashtextextended('".AccessCards::LOCK."', 0)) THEN 1 ELSE 0 END");
                $this->free[] = $asked !== false && (int) $asked->fetchColumn() === 1;
                $this->other->rollBack();

                return false;
            }
        });

        $dry = $this->importFrom($source, true);

        $this->assertGreaterThan(1, count($free), 'The lock was asked for after a card would have been assigned.');
        $this->assertNotContains(false, $free, 'An admin\'s assign is never kept waiting by a dry run.');
        $dryLists = $this->differencesOf($dry);
        $dryCounts = $this->comparison($dry);
        $this->assertSame(0, $this->stored(AccessCard::class)->whereIn('person_id', [$this->person($source, 'y1')->id, $this->person($source, 'y2')->id])->count());

        $real = $this->importFrom($source);

        $this->assertSame($dryLists, $this->differencesOf($real), 'A dry run lists what the real run does.');
        $this->assertSame($dryCounts, $this->comparison($real), 'And counts it the same.');
        $this->assertContains(['access cards', 4, 2], $this->comparison($real));
    }

    public function test_a_person_who_signs_in_here_is_brought_their_card(): void
    {
        $source = $this->source();
        $person = $this->signsInHere();
        $email = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->value;
        $this->held->hold($source->name(), self::personRecord('c8', 'Cicely Sample', [ImportFields::EMAIL => $email, ImportFields::ACCESS_CARD => self::number()]));

        $run = $this->importFrom($source);

        $this->assertSame($person->id, $this->person($source, 'c8')->id);
        $this->assertSame(1, $run->refusedCount, 'Their details are their own.');
        $this->assertCount(1, $this->cardsOf($person), 'Their card is brought all the same.');
    }

    public function test_a_dry_run_brings_no_card_and_counts_what_it_would(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('c9', 'Catmint Sample', [ImportFields::ACCESS_CARD => self::number()]));
        $before = $this->stored(AccessCard::class)->count();

        $run = $this->importFrom($source, true);

        $this->assertSame($before, $this->stored(AccessCard::class)->count());
        $this->assertContains(['access cards', 1, 1], $this->comparison($run));
    }

    #[Group('slow')]
    public function test_a_cards_number_is_in_a_runs_lists_only_in_the_lines_about_its_card_and_it_and_its_digest_are_nowhere_else_of_a_run(): void
    {
        $source = $this->source();
        $numbers = [self::number(), self::number(), self::number(), self::number()];
        [$brought, $taken, $unreadable, $later] = $numbers;
        $this->assignHere($this->people->person(), $taken);
        $this->held->hold($source->name(), self::personRecord('s1', 'Saffron Sample', [ImportFields::ACCESS_CARD => $brought, ImportFields::SECOND_ACCESS_CARD => $taken]), self::personRecord('s2', 'Sumac Sample', [ImportFields::ACCESS_CARD => $unreadable.'!']));
        $first = $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('s1', 'Saffron Sample', [ImportFields::ACCESS_CARD => $later]), self::personRecord('s2', 'Sumac Sample', [ImportFields::ACCESS_CARD => $unreadable.'!']));
        $dry = $this->importFrom($source, true);
        $run = $this->importFrom($source);
        [, $reader] = $this->signedIn([Permission::SystemImportRunView]);
        $answers = '';
        $answeredLines = [];
        foreach ([$first, $dry, $run] as $each) {
            $answers .= $this->callOperation('GET', '/api/v1/importRuns/'.$each->publicId->value, headers: $reader)->assertStatus(200)->getContent();
            $answeredLines = [...$answeredLines, ...(array) $this->callOperation('GET', '/api/v1/importRuns/'.$each->publicId->value.'/unplacedRecords', headers: $reader)->assertStatus(200)->json('items')];
        }

        $this->assertNull($run->failure);
        $this->assertTrue($this->log->has('info', 'Access card assigned'), 'The log the search reads was written.');
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR);
        $kept = json_encode([$this->comparison($first), $this->comparison($dry), $this->comparison($run), $first->failure, $dry->failure, $run->failure], JSON_THROW_ON_ERROR);
        $lines = [...$this->linesOf($first), ...$this->linesOf($dry), ...$this->linesOf($run)];
        $aboutCards = static fn (array $one): bool => in_array($one['field'], ImportFields::ACCESS_CARDS, true);
        $inside = json_encode(array_map(static fn (UnplacedEntry $line): array => array_values(array_filter($line->differences, $aboutCards)), $lines), JSON_THROW_ON_ERROR);
        $outside = json_encode([
            array_map(static fn (UnplacedEntry $line): array => [$line->type, $line->sourceReference, $line->reason, $line->name, $line->step, array_values(array_filter($line->differences, static fn (array $one): bool => ! $aboutCards($one)))], $lines),
            array_map(static fn (mixed $item): array => [...(array) $item, 'differences' => array_values(array_filter((array) ((array) $item)['differences'], static fn (array $one): bool => ! $aboutCards($one)))], $answeredLines),
        ], JSON_THROW_ON_ERROR);
        $tables = array_values(array_diff(DB::table('information_schema.tables')->whereRaw('table_schema = current_schema()')->where('table_type', 'BASE TABLE')->orderBy('table_name')
            ->pluck('table_name')->map(static fn (mixed $name): string => (string) $name)->all(), ['access_cards', 'import_unplaced_records']));
        $digests = $this->app->make(AccessCardNumbers::class);
        foreach ($numbers as $number) {
            $digest = $digests->digestOf($number);
            $this->assertTrue(str_contains($inside, $number), 'A line about the card carries its number, for an admin to correct at the source.');
            foreach ([$number, $digest] as $secret) {
                $this->assertFalse(str_contains($logged, $secret), 'No log line holds a card\'s number or its digest.');
                $this->assertFalse(str_contains($kept, $secret), 'No comparison or failure of a run holds a card\'s number or its digest.');
                $this->assertFalse(str_contains($outside, $secret), 'No line holds a card\'s number but in the differences of a line about that card.');
                $this->assertFalse(str_contains($answers, $secret), 'No answer of a run\'s read holds a card\'s number or its digest.');
                $this->assertFalse(TableText::anyHolds($tables, $secret), 'No table but the cards\' own and the runs\' lists, the audit trail and the hooks included, holds a card\'s number or its digest.');
            }
            $this->assertFalse(str_contains($inside, $digest) || TableText::anyHolds(['import_unplaced_records'], $digest), 'No line holds a card\'s digest.');
        }
        $this->assertFalse(TableText::anyHolds(['access_cards'], $brought), 'The cards\' own row holds no number in the clear.');
        $this->assertTrue(TableText::anyHolds(['access_cards'], $digests->digestOf($brought)), 'The search finds the digest where it is kept.');
        $this->assertFalse(str_contains(print_r(self::personRecord('s1', 'Saffron Sample', [ImportFields::ACCESS_CARD => $brought]), true), $brought), 'A dump of a record hides its card.');
    }

    /**
     * Every line a run listed, as the run's list reads them.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return list<UnplacedEntry>
     */
    private function linesOf(ImportRunRecord $run): array
    {
        $page = $this->runs()->unplacedPage($run, new PageRequest(null, PageRequest::MAXIMUM_LIMIT));
        $this->assertNotInstanceOf(Refusal::class, $page);
        $this->assertNull($page->nextCursor, 'One page holds the lines.');

        return $page->items;
    }

    /**
     * A made-up card number, of the test's own: it holds letters, which no card of the organization carries.
     */
    private static function number(): string
    {
        return 'ZZTEST'.strtoupper(bin2hex(random_bytes(6)));
    }

    /**
     * Bring a person a first card, then run again with the record naming a new number there, after any
     * records read before it.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the person's record.
     * @param  string  $new  The new number.
     * @param  ImportedRecord  ...$before  Records read before the person's in the second run.
     * @return array{0: ImportRunRecord, 1: Person, 2: AccessCard} The second run, the person, and the card brought first.
     */
    private function changeFirstCard(InstalledPlugin $source, string $externalId, string $new, ImportedRecord ...$before): array
    {
        $this->held->hold($source->name(), self::personRecord($externalId, 'Vervain Sample', [ImportFields::ACCESS_CARD => self::number()]));
        $this->importFrom($source);
        $person = $this->person($source, $externalId);
        $card = $this->cardsOf($person)[0];
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...[...$before, self::personRecord($externalId, 'Vervain Sample', [ImportFields::ACCESS_CARD => $new])]);

        return [$this->importFrom($source), $person, $card];
    }

    /**
     * The number of a person's first card, read back from its row, for a source to name again.
     *
     * @param  Person  $person  The person.
     */
    private function numberOfFirstCard(Person $person): string
    {
        return $this->app->make(AccessCardNumbers::class)->numberOf($this->cardsOf($person)[0])->text();
    }

    /**
     * Assign a card here, as an admin's assign does.
     *
     * @param  Person  $person  Whose it is to be.
     * @param  string  $number  Its number.
     */
    private function assignHere(Person $person, string $number): void
    {
        $parsed = AccessCardNumber::parse($number);
        $this->assertNotNull($parsed);
        $this->assertInstanceOf(AccessCard::class, $this->app->make(AccessCards::class)->assign($person, $parsed, 'Sample card', null, ActedBy::system()));
    }

    /**
     * A person's cards, assigned or not, the oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<AccessCard>
     */
    private function cardsOf(Person $person): array
    {
        return array_values($this->stored(AccessCard::class)->where('person_id', $person->id)->orderBy('id')->get()->all());
    }

    /**
     * The link of a source's record of a person.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function linkOf(InstalledPlugin $source, string $externalId): ImportLink
    {
        return $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->where('source_reference', $externalId)->sole();
    }

    /**
     * The person a source's record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function person(InstalledPlugin $source, string $externalId): Person
    {
        return $this->stored(Person::class)->whereKey($this->linkOf($source, $externalId)->localId())->sole();
    }
}
