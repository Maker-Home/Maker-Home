<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\People\ContactPointType;
use App\Enums\People\SignInAddressOutcome;
use App\Models\People\ContactPoint;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Support\ActedBy;
use App\Support\People\DetailsChange;
use App\Support\Refusal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * One sign-in address per person, and no address shared by two people whatever its case (docs/design.md
 * D124, MEM-20); a change for another person records the ID seen and the old address is told (MEM-21).
 */
final class SignInAddressServiceTest extends PeopleTestCase
{
    private SignInAddresses $signIns;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIns = $this->app->make(SignInAddresses::class);
    }

    public function test_a_person_is_given_a_confirmed_sign_in_address(): void
    {
        $person = $this->fixture->person();
        $address = $this->address();

        $this->assertSame(SignInAddressOutcome::Changed, $this->signIns->changeOwn($person, $address));

        $point = $this->signIns->of($person);
        $this->assertInstanceOf(ContactPoint::class, $point);
        $this->assertSame($address, $point->value);
        $this->assertSame(ContactPointType::Email, $point->type);
        $this->assertNotNull($point->confirmed_at);
        $hooks = $this->announced(HookName::SignInAddressChanged);
        $change = $this->signIns->findChange((string) ($hooks[0]['signInAddressChangeId'] ?? ''));
        $this->assertInstanceOf(SignInAddressChange::class, $change);
        $this->assertSame([[
            'personId' => $person->public_id,
            'contactPointId' => $point->public_id,
            'signInAddressChangeId' => $change->public_id,
            'idCheckId' => null,
        ]], $hooks);
        $this->assertSame($person->id, $change->person_id);
        $this->assertNull($change->previous_address);
        $this->assertSame($address, $change->address);
    }

    public function test_an_address_another_person_signs_in_with_is_taken_whatever_its_case(): void
    {
        $first = $this->fixture->person();
        $second = $this->fixture->person();
        $address = $this->address();
        $this->signIns->changeOwn($first, $address);
        $this->hooks->announced = [];

        $this->assertSame(SignInAddressOutcome::Taken, $this->signIns->changeOwn($second, strtoupper($address)));
        $this->assertSame(SignInAddressOutcome::Taken, $this->signIns->changeOwn($second, ucfirst($address)));

        $this->assertNull($this->signIns->of($second));
        $this->assertTrue($this->signIns->isTaken(strtoupper($address)));
        $this->assertFalse($this->signIns->isTaken($address, $first));
        $this->assertSame([], $this->hooks->announced);
    }

    public function test_the_database_refuses_a_second_person_with_the_same_address_in_another_case(): void
    {
        $first = $this->fixture->person();
        $second = $this->fixture->person();
        $address = $this->address();
        $this->signIns->changeOwn($first, $address);

        $this->assertRefusedBy('contact_points_sign_in_address_unique', static function () use ($second, $address): void {
            (new ContactPoint(['person_id' => $second->id, 'type' => ContactPointType::Email, 'value' => strtoupper($address),
                'for_messages' => false, 'for_sign_in' => true, 'confirmed_at' => null, 'not_working_reason' => null]))->save();
        });
    }

    public function test_the_database_refuses_a_second_sign_in_address_for_one_person(): void
    {
        $person = $this->fixture->withSignIn();

        $address = $this->address();
        $this->assertRefusedBy('contact_points_one_sign_in_per_person', static function () use ($person, $address): void {
            (new ContactPoint(['person_id' => $person->id, 'type' => ContactPointType::Email, 'value' => $address,
                'for_messages' => false, 'for_sign_in' => true, 'confirmed_at' => null, 'not_working_reason' => null]))->save();
        });
    }

    public function test_a_new_sign_in_address_replaces_the_old_which_stays_to_be_told(): void
    {
        $person = $this->fixture->withSignIn();
        $old = $this->signIns->of($person);
        $this->assertNotNull($old);
        $this->hooks->announced = [];

        $this->assertSame(SignInAddressOutcome::Changed, $this->signIns->changeOwn($person, $this->address()));

        $new = $this->signIns->of($person);
        $this->assertNotSame($old->id, $new?->id);
        $kept = $this->stored(ContactPoint::class)->whereKey($old->id)->firstOrFail();
        $this->assertFalse($kept->for_sign_in);
        $this->assertSame($old->value, $kept->value);
        $signIns = array_filter($this->app->make(PersonRecords::class)->contactPoints($person), static fn (ContactPoint $point): bool => $point->for_sign_in);
        $this->assertCount(1, $signIns);
        $this->assertSame($old->value, $this->announcedChange()->previous_address);
    }

    public function test_the_old_address_stays_on_record_whatever_is_done_to_its_point_after(): void
    {
        $person = $this->fixture->person();
        $records = $this->app->make(PersonRecords::class);
        $records->changeDetails($person, new DetailsChange(changesEmail: true));
        $first = $this->address();
        $this->signIns->changeOwn($person, $first);
        $this->assertSame($first, $records->email($person)?->value);
        $this->hooks->announced = [];

        $this->signIns->changeOwn($person, $this->address());
        $change = $this->announcedChange();
        $records->changeDetails($person, new DetailsChange(changesEmail: true, email: 'chosen-'.bin2hex(random_bytes(4)).'@example.org'));
        $records->changeDetails($person, new DetailsChange(changesEmail: true));

        $this->assertSame([], array_values(array_filter($records->contactPoints($person), static fn (ContactPoint $point): bool => $point->value === $first)));
        $stored = $this->signIns->findChange($change->public_id);
        $this->assertSame($first, $stored?->previous_address);
        $this->assertSame(1, $this->entries('signInAddressChange', $change->public_id, 'created'));
        $this->assertSame(0, $this->entries('signInAddressChange', $change->public_id, 'updated'));
        $this->assertStringNotContainsString($first, (string) json_encode(DB::table('audit_entries')->where('record_public_id', $change->public_id)->get()));
    }

    public function test_the_same_address_in_another_case_changes_nothing(): void
    {
        $person = $this->fixture->withSignIn();
        $point = $this->signIns->of($person);
        $this->hooks->announced = [];

        $this->assertSame(SignInAddressOutcome::Unchanged, $this->signIns->changeOwn($person, strtoupper((string) $point?->value)));

        $this->assertSame($point?->value, $this->signIns->of($person)?->value);
        $this->assertSame([], $this->hooks->announced);
    }

    public function test_a_change_for_another_person_records_the_id_seen_and_by_whom(): void
    {
        $person = $this->fixture->withSignIn();
        $checker = $this->fixture->person();
        $old = $this->signIns->of($person);
        $this->hooks->announced = [];

        $address = $this->address();
        $check = $this->signIns->recordIdSeen($person, 'Government photo ID', ActedBy::person($checker), $address, false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);
        $outcome = $this->signIns->changeForAnother($person, $address, $check);

        $this->assertSame(SignInAddressOutcome::Changed, $outcome);
        $stored = $this->stored(SignInAddressCheck::class)->whereKey($check->id)->firstOrFail();
        $this->assertSame('Government photo ID', $stored->id_type_seen);
        $this->assertSame($checker->id, $stored->seen_by_person_id);
        $this->assertSame($person->id, $stored->person_id);
        $this->assertSame($address, $stored->new_address);
        $this->assertNotNull($stored->used_at);
        $this->assertSame(1, $this->entries('signInAddressCheck', $check->public_id, 'created'));
        $change = $this->announcedChange();
        $this->assertSame([[
            'personId' => $person->public_id,
            'contactPointId' => $this->signIns->of($person)?->public_id,
            'signInAddressChangeId' => $change->public_id,
            'idCheckId' => $check->public_id,
        ]], $this->announced(HookName::SignInAddressChanged));
        $this->assertSame($old?->value, $change->previous_address);
        $this->assertSame($check->id, $change->sign_in_address_check_id);
    }

    public function test_an_id_check_allows_one_change_only(): void
    {
        $person = $this->fixture->withSignIn();
        $address = $this->address();
        $check = $this->signIns->recordIdSeen($person, 'Passport', ActedBy::person($this->fixture->person()), $address, false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);
        $this->assertSame(SignInAddressOutcome::Changed, $this->signIns->changeForAnother($person, $address, $check));
        $now = $this->signIns->of($person);
        $this->hooks->announced = [];

        $again = $this->signIns->changeForAnother($person, $address, $check);

        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame(RefusalCode::UnknownReference, $again->code);
        $this->assertSame($now?->value, $this->signIns->of($person)?->value);
        $this->assertSame([], $this->hooks->announced);
        $next = $this->address();
        $fresh = $this->signIns->recordIdSeen($person, 'Passport', ActedBy::person($this->fixture->person()), $next, false);
        $this->assertInstanceOf(SignInAddressCheck::class, $fresh);
        $this->assertSame(SignInAddressOutcome::Changed, $this->signIns->changeForAnother($person, $next, $fresh));
    }

    public function test_a_confirmation_that_changes_nothing_still_uses_the_check(): void
    {
        $person = $this->fixture->withSignIn();
        $taken = (string) $this->signIns->of($this->fixture->withSignIn())?->value;
        $check = $this->signIns->recordIdSeen($person, 'Passport', ActedBy::person($this->fixture->person()), $taken, false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);
        $this->assertSame(SignInAddressOutcome::Taken, $this->signIns->changeForAnother($person, $taken, $check));

        $again = $this->signIns->changeForAnother($person, $taken, $check);

        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame(RefusalCode::UnknownReference, $again->code);
    }

    public function test_an_id_check_allows_only_its_own_address_and_only_while_it_is_fresh(): void
    {
        $person = $this->fixture->withSignIn();
        $before = $this->signIns->of($person)?->value;
        $address = $this->address();
        $check = $this->signIns->recordIdSeen($person, 'Passport', ActedBy::person($this->fixture->person()), $address, false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);

        $other = $this->signIns->changeForAnother($person, $this->address(), $check);
        $this->assertInstanceOf(Refusal::class, $other);
        $this->assertSame(RefusalCode::UnknownReference, $other->code);

        $this->travel($this->settings->integer('idCheckSeconds') + 1)->seconds();
        $late = $this->signIns->changeForAnother($person, $address, $check);
        $this->assertInstanceOf(Refusal::class, $late);
        $this->assertSame(RefusalCode::UnknownReference, $late->code);
        $this->assertSame($before, $this->signIns->of($person)?->value);
        $this->assertNull($this->stored(SignInAddressCheck::class)->whereKey($check->id)->firstOrFail()->used_at);
    }

    public function test_a_change_waits_for_another_change_of_the_same_person(): void
    {
        $person = $this->fixture->withSignIn();
        $before = $this->signIns->of($person);
        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->prepare('SELECT id FROM people WHERE id = ? FOR NO KEY UPDATE')->execute([$person->id]);

        DB::beginTransaction();
        try {
            DB::statement("SET LOCAL lock_timeout = '200ms'");
            $this->signIns->changeOwn($person, $this->address());
            $this->fail('The change did not wait for the person.');
        } catch (QueryException $waited) {
            $this->assertSame('55P03', $waited->getCode());
        } finally {
            DB::rollBack();
            $other->rollBack();
        }

        $this->assertSame($before?->value, $this->signIns->of($person)?->value);
    }

    public function test_a_change_for_another_person_needs_a_check_of_that_person(): void
    {
        $person = $this->fixture->person();
        $someoneElse = $this->fixture->person();
        $check = $this->signIns->recordIdSeen($someoneElse, 'Passport', ActedBy::person($this->fixture->person()), $this->address(), false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);

        $this->expectException(\LogicException::class);
        $this->signIns->changeForAnother($person, $this->address(), $check);
    }

    public function test_a_person_with_no_email_gets_their_sign_in_address_for_messages_too(): void
    {
        $person = $this->fixture->person();
        $this->app->make(PersonRecords::class)->changeDetails($person, new DetailsChange(changesEmail: true));
        $address = $this->address();

        $this->signIns->changeOwn($person, $address);

        $this->assertSame($address, $this->app->make(PersonRecords::class)->email($person)?->value);
    }

    /**
     * The change the last `signInAddress.changed` named, as stored.
     */
    private function announcedChange(): SignInAddressChange
    {
        $hooks = $this->announced(HookName::SignInAddressChanged);
        $change = $this->signIns->findChange((string) ($hooks[array_key_last($hooks) ?? 0]['signInAddressChangeId'] ?? ''));
        $this->assertInstanceOf(SignInAddressChange::class, $change);

        return $change;
    }

    /**
     * A second connection to the run's database, standing in for another request.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Assert that a write is refused by one unique index and leaves nothing.
     *
     * @param  string  $index  The index's name.
     * @param  \Closure(): void  $write  The write, run in a transaction of its own.
     */
    private function assertRefusedBy(string $index, \Closure $write): void
    {
        try {
            DB::transaction($write);
            $this->fail("The write passed {$index}.");
        } catch (QueryException $refused) {
            $this->assertSame('23505', $refused->getCode());
            $this->assertStringContainsString($index, $refused->getMessage());
        }
    }

    /**
     * An address of this test's own.
     */
    private function address(): string
    {
        return 'signin-'.bin2hex(random_bytes(5)).'@example.org';
    }
}
