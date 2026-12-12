<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\People\SignInAddressResult;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Services\Notifications\Receivers\SignInAddressChangeReceivers;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\SecurityNotices;
use App\Support\People\UpdateDetailsRequest;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\People\ChargedPeople;

/**
 * A person who signs in has one email address (docs/design.md MEM-21, SEC-14): their messages go to the
 * address they sign in with, or to a separate address for messages once its link confirmed it. A change
 * of the sign-in address moves the messages where they went to the old address, and leaves a separate
 * address and the import's address alone; a first sign-in address moves nothing; an undo always ends
 * with the messages on the restored address and removes any separate address; and `email` sent as none,
 * or as the sign-in address, puts the messages back on the sign-in address and never gives the sign-in
 * mark.
 */
final class OneEmailTest extends PeopleTestCase
{
    private SignInAddressRepository $signIns;

    private PersonRepository $records;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIns = $this->app->make(SignInAddressRepository::class);
        $this->records = $this->app->make(PersonRepository::class);
    }

    public function test_a_change_moves_the_messages_where_they_went_to_the_old_address_and_the_old_point_goes(): void
    {
        $person = $this->withOneEmail();
        $old = (string) $this->signIns->findForPerson($person)?->value;
        $this->hooks->announced = [];
        $new = $this->address();

        $this->assertSame(SignInAddressResult::Changed, $this->signIns->changeOwnAddress($person, $new));

        $point = $this->signIns->findForPerson($person);
        $this->assertSame($new, $point?->value);
        $this->assertTrue($point->for_messages);
        $this->assertSame($new, $this->records->getEmail($person)?->value);
        $this->assertSame([], $this->pointsAt($person, $old), 'The old point, left with no mark, is gone.');
        $this->assertSame([['signInAddress', 'email']], $this->changedFields());
        $this->assertSame($old, $this->latestChange($person)->previous_address, 'The record of the change keeps the old address.');
    }

    public function test_a_change_leaves_a_separate_address_where_it_is_confirmed_or_not(): void
    {
        foreach ([true, false] as $confirmed) {
            $person = $this->withOneEmail();
            $separate = $this->separate($person, $confirmed);
            $this->hooks->announced = [];

            $this->assertSame(SignInAddressResult::Changed, $this->signIns->changeOwnAddress($person, $this->address()));

            $this->assertSame($separate, $this->records->getMessageEmail($person)?->value);
            $this->assertFalse((bool) $this->records->getMessageEmail($person)->for_sign_in);
            $this->assertSame([['signInAddress']], $this->changedFields());
        }
    }

    public function test_a_change_to_the_persons_own_separate_address_makes_one_point_with_both_marks_confirmed(): void
    {
        $person = $this->withOneEmail();
        $old = (string) $this->signIns->findForPerson($person)?->value;
        $separate = $this->separate($person, false);

        $this->assertSame(SignInAddressResult::Changed, $this->signIns->changeOwnAddress($person, $separate));

        $points = $this->pointsAt($person, $separate);
        $this->assertCount(1, $points);
        $this->assertTrue($points[0]->for_sign_in);
        $this->assertTrue($points[0]->for_messages);
        $this->assertNotNull($points[0]->confirmed_at);
        $this->assertSame([], $this->pointsAt($person, $old));
    }

    public function test_an_address_another_person_signs_in_with_moves_no_mark(): void
    {
        $person = $this->withOneEmail();
        $old = $this->signIns->findForPerson($person);
        $taken = (string) $this->signIns->findForPerson($this->withOneEmail())?->value;
        $this->hooks->announced = [];

        $this->assertSame(SignInAddressResult::Taken, $this->signIns->changeOwnAddress($person, $taken));

        $kept = $this->stored(ContactPoint::class)->whereKey((int) $old?->id)->firstOrFail();
        $this->assertTrue($kept->for_sign_in);
        $this->assertTrue($kept->for_messages);
        $this->assertSame([], $this->pointsAt($person, $taken));
        $this->assertSame([], $this->hooks->announced);
    }

    public function test_a_first_sign_in_address_moves_no_message_mark_whether_given_or_given_by_an_admin(): void
    {
        $joined = $this->fixture->person();
        $onRecord = (string) $this->records->getMessageEmail($joined)?->value;
        $this->assertSame(SignInAddressResult::Changed, $this->signIns->setFirstAddress($joined, $this->address()));
        $this->assertSame($onRecord, $this->records->getMessageEmail($joined)?->value);

        $given = $this->fixture->person();
        $onRecord = (string) $this->records->getMessageEmail($given)?->value;
        $this->hooks->announced = [];
        $address = $this->address();
        $check = $this->signIns->recordIdCheck($given, 'Passport', ActedBy::person($this->fixture->person()), $address, false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);
        $this->assertSame(SignInAddressResult::Changed, $this->signIns->changeAddressForAnother($given, $address, $check));

        $this->assertSame($onRecord, $this->records->getMessageEmail($given)?->value, 'The address on record keeps the messages.');
        $told = array_map(static fn (NotificationTarget $target): ?string => $target->recipient->email, $this->noticeTargets($given));
        $this->assertContains($onRecord, $told, 'The address on record, confirmed or not, is told of the first sign-in address.');
        $this->assertFalse((bool) $this->records->getMessageEmail($given)?->for_sign_in);
        $this->assertSame([['signInAddress']], $this->changedFields());
    }

    public function test_under_the_imports_charge_a_change_leaves_the_messages_where_they_were(): void
    {
        $person = $this->withOneEmail();
        $old = (string) $this->signIns->findForPerson($person)?->value;
        $this->swap(ContactDetailsOwnership::class, new ChargedPeople([$person->id]));
        $this->hooks->announced = [];

        $this->assertSame(SignInAddressResult::Changed, $this->signIns->changeOwnAddress($person, $this->address()));

        $this->assertSame($old, $this->records->getMessageEmail($person)?->value);
        $this->assertFalse((bool) $this->records->getMessageEmail($person)->for_sign_in);
        $this->assertFalse($this->signIns->isMessageEmailFollowing($person));
        $this->assertSame([['signInAddress']], $this->changedFields());
    }

    public function test_an_admins_change_moves_the_messages_too(): void
    {
        $person = $this->withOneEmail();
        $old = (string) $this->signIns->findForPerson($person)?->value;
        $address = $this->address();
        $check = $this->signIns->recordIdCheck($person, 'Passport', ActedBy::person($this->fixture->person()), $address, false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);
        $this->hooks->announced = [];

        $this->assertSame(SignInAddressResult::Changed, $this->signIns->changeAddressForAnother($person, $address, $check));

        $this->assertSame($address, $this->records->getEmail($person)?->value);
        $this->assertSame([], $this->pointsAt($person, $old));
        $this->assertSame([['signInAddress', 'email']], $this->changedFields());
        $this->assertSame($old, $this->latestChange($person)->previous_address, 'The old address is told from the record of the change.');
    }

    public function test_an_undo_puts_both_marks_on_the_restored_address_and_leaves_no_point_on_the_one_it_replaces(): void
    {
        $person = $this->withOneEmail();
        $old = (string) $this->signIns->findForPerson($person)?->value;
        $new = $this->address();
        $this->signIns->changeOwnAddress($person, $new);
        $this->hooks->announced = [];

        $this->assertSame(SignInAddressResult::Changed, $this->signIns->undoOwnChange($person, $this->latestChange($person)));

        $restored = $this->pointsAt($person, $old);
        $this->assertCount(1, $restored);
        $this->assertTrue($restored[0]->for_sign_in);
        $this->assertTrue($restored[0]->for_messages);
        $this->assertSame([], $this->pointsAt($person, $new));
        $this->assertSame([['signInAddress', 'email']], $this->changedFields());
    }

    public function test_an_undo_removes_a_separate_address_added_before_the_change(): void
    {
        $person = $this->withOneEmail();
        $old = (string) $this->signIns->findForPerson($person)?->value;
        $separate = $this->separate($person, true);
        $this->signIns->changeOwnAddress($person, $this->address());
        $this->hooks->announced = [];

        $this->signIns->undoOwnChange($person, $this->latestChange($person));

        $this->assertSame([], $this->pointsAt($person, $separate));
        $this->assertSame($old, $this->records->getEmail($person)?->value);
        $this->assertSame($old, $this->records->getMessageEmail($person)?->value);
        $this->assertSame([['signInAddress', 'email']], $this->changedFields());
    }

    public function test_an_undo_removes_a_separate_address_added_after_the_change(): void
    {
        $person = $this->withOneEmail();
        $old = (string) $this->signIns->findForPerson($person)?->value;
        $new = $this->address();
        $this->signIns->changeOwnAddress($person, $new);
        $separate = $this->separate($person, true);

        $this->signIns->undoOwnChange($person, $this->latestChange($person));

        $this->assertSame([], $this->pointsAt($person, $separate));
        $this->assertSame([], $this->pointsAt($person, $new));
        $this->assertSame($old, $this->records->getEmail($person)?->value);
        $this->assertCount(1, $this->records->getContactPoints($person));
    }

    public function test_an_undo_waits_for_another_change_of_the_persons_contact_points(): void
    {
        $person = $this->withOneEmail();
        $this->signIns->changeOwnAddress($person, $this->address());
        $change = $this->latestChange($person);
        $other = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $other->beginTransaction();
        $other->prepare('SELECT id FROM people WHERE id = ? FOR NO KEY UPDATE')->execute([$person->id]);

        DB::beginTransaction();
        try {
            DB::statement("SET LOCAL lock_timeout = '200ms'");
            $this->signIns->undoOwnChange($person, $change);
            $this->fail('The undo did not wait for the person.');
        } catch (QueryException $waited) {
            $this->assertSame('55P03', $waited->getCode());
        } finally {
            DB::rollBack();
            $other->rollBack();
        }
    }

    public function test_email_as_none_or_as_the_sign_in_address_puts_the_messages_on_the_sign_in_address_and_removes_the_separate_one(): void
    {
        foreach ([null, 'upper'] as $sent) {
            $person = $this->withOneEmail();
            $signIn = (string) $this->signIns->findForPerson($person)?->value;
            $separate = $this->separate($person, true);
            $this->hooks->announced = [];

            $this->records->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: $sent === null ? null : strtoupper($signIn)));

            $this->assertSame([], $this->pointsAt($person, $separate));
            $point = $this->signIns->findForPerson($person);
            $this->assertSame($signIn, $point?->value, 'The sign-in address is not rewritten.');
            $this->assertTrue($point->for_messages);
            $this->assertSame($signIn, $this->records->getEmail($person)?->value);
            $this->assertSame([['email']], $this->changedFields());
        }
    }

    public function test_the_imports_word_confirms_a_sign_in_address_nobody_confirmed_with_nothing_announced(): void
    {
        $person = $this->fixture->person();
        $own = (string) $this->records->getMessageEmail($person)?->value;
        $this->assertSame(SignInAddressResult::Changed, $this->signIns->setFirstAddress($person, $own));
        $this->assertNull($this->signIns->findForPerson($person)?->confirmed_at);
        $this->hooks->announced = [];

        $this->records->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: strtoupper($own), emailConfirmed: true));

        $this->assertNotNull($this->signIns->findForPerson($person)?->confirmed_at, 'The source vouches for the address it gives (R120).');
        $this->assertSame([], $this->changedFields(), 'Nothing of the person is announced as changed.');
    }

    public function test_a_person_with_no_sign_in_never_gains_one_through_email_and_none_removes_their_address(): void
    {
        $person = $this->fixture->person();
        $taken = (string) $this->signIns->findForPerson($this->withOneEmail())?->value;

        $this->records->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: $taken));
        $this->assertNull($this->signIns->findForPerson($person));
        $this->assertFalse((bool) $this->records->getMessageEmail($person)?->for_sign_in);

        $this->records->updateDetails($person, new UpdateDetailsRequest(changesEmail: true));
        $this->assertNull($this->records->getEmail($person));
        $this->assertSame([], $this->records->getContactPoints($person));
    }

    public function test_a_typed_second_address_takes_the_messages_only_once_confirmed(): void
    {
        $person = $this->withOneEmail();
        $signIn = (string) $this->signIns->findForPerson($person)?->value;
        $separate = $this->separate($person, false);

        $this->assertSame($signIn, $this->records->getEmail($person)?->value);
        $this->assertSame($separate, $this->records->getMessageEmail($person)?->value);
        $this->assertSame([$person->id => $signIn], array_map(static fn (ContactPoint $point): string => $point->value, $this->records->getEmailsByPerson([$person])));

        $this->assertTrue($this->records->confirmEmail($person, $separate));
        $this->assertSame($separate, $this->records->getEmail($person)?->value);
        $this->assertSame([$person->id => $separate], array_map(static fn (ContactPoint $point): string => $point->value, $this->records->getEmailsByPerson([$person])));
    }

    public function test_a_person_with_no_sign_in_is_sent_at_their_address_unconfirmed(): void
    {
        $person = $this->fixture->person();
        $address = $this->records->getMessageEmail($person);

        $this->assertNull($address?->confirmed_at);
        $this->assertSame($address?->value, $this->records->getEmail($person)?->value);
    }

    /**
     * A person whose one email point carries both marks.
     */
    private function withOneEmail(): Person
    {
        $person = $this->fixture->person();
        $this->assertSame(SignInAddressResult::Changed, $this->signIns->changeOwnAddress($person, (string) $this->records->getMessageEmail($person)?->value));
        $point = $this->signIns->findForPerson($person);
        $this->assertTrue($point?->for_messages);

        return $person;
    }

    /**
     * Give a person a separate address for messages.
     *
     * @param  Person  $person  The person.
     * @param  bool  $confirmed  Whether its link was pressed.
     */
    private function separate(Person $person, bool $confirmed): string
    {
        $address = 'separate-'.bin2hex(random_bytes(5)).'@example.org';
        $this->records->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: $address));
        if ($confirmed) {
            $this->assertTrue($this->records->confirmEmail($person, $address));
        }

        return $address;
    }

    /**
     * The person's points at an address, ignoring case.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The address.
     * @return list<ContactPoint>
     */
    private function pointsAt(Person $person, string $address): array
    {
        return array_values($this->stored(ContactPoint::class)->where('person_id', $person->id)->whereRaw('lower(value) = lower(?)', [$address])->get()->all());
    }

    /**
     * The fields each `signInAddress.changed` or `person.updated` announced so far says changed.
     *
     * @return list<list<string>>
     */
    private function changedFields(): array
    {
        $fields = [];
        foreach ($this->hooks->announced as [$hook, , $changed]) {
            if ($hook === HookName::SignInAddressChanged || $hook === HookName::PersonUpdated) {
                $fields[] = $changed;
            }
        }

        return $fields;
    }

    /**
     * Whom the notice of the person's latest change of sign-in address goes to, as its receivers name them.
     *
     * @param  Person  $person  The person.
     * @return list<NotificationTarget>
     */
    private function noticeTargets(Person $person): array
    {
        $entry = array_values(array_filter(SecurityNotices::entries(), static fn (NotificationEntry $entry): bool => $entry->key === 'security.signInAddressChanged'))[0];
        $about = ['personId' => $person->public_id, 'signInAddressChangeId' => $this->latestChange($person)->public_id];
        $split = HookAnnouncement::split($about);
        $hook = new HookAnnouncement($this->app->make(PublicIdGenerator::class)->next(), HookName::SignInAddressChanged, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), $split['ids'], ['signInAddress'], $split['details'], null, null, null);

        return $this->app->make(SignInAddressChangeReceivers::class)->getTargets($entry, $hook);
    }

    /**
     * The person's latest change of sign-in address.
     *
     * @param  Person  $person  The person.
     */
    private function latestChange(Person $person): SignInAddressChange
    {
        $change = $this->signIns->findLatestChange($person);
        $this->assertInstanceOf(SignInAddressChange::class, $change);

        return $change;
    }

    /**
     * An address of this test's own.
     */
    private function address(): string
    {
        return 'moved-'.bin2hex(random_bytes(5)).'@example.org';
    }
}
