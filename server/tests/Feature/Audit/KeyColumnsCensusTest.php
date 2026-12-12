<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Models\RateLimits\BlockedAddress;
use App\Services\RateLimits\BlockedAddresses;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The migration window of the columns that keep a key as who did an act (docs/design.md API-22;
 * docs/codingStandards.md, Code survives a pending migration), proven once for each shape of table that
 * `KeyColumns` tells apart, and never again on each operation: until the migration that adds a column has run,
 * a key's act that would write it is refused 503 `unavailable` and does nothing, and a person's act is taken
 * and writes the person's column alone.
 *
 * The shapes: the key's column of the record the act writes; the other column of the pair a record keeps,
 * which the act does not fill now but which is written with it; and a column of another record the act may
 * write besides its own.
 */
final class KeyColumnsCensusTest extends KeyActsTestCase
{
    /** What suspending and merging ask, with reading people. */
    private const array PEOPLE_ACTS = [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonMerge, Permission::MembersPersonView, Permission::MembersPersonPhotoView];

    public function test_while_the_key_s_column_of_the_record_written_is_pending_a_key_is_refused_and_a_person_writes_their_own_alone(): void
    {
        $made = $this->key([Permission::SystemBlockedAddressCreate, Permission::SystemBlockedAddressDelete]);
        [$admin, $as] = $this->signedIn([Permission::SystemBlockedAddressCreate, Permission::SystemBlockedAddressDelete]);

        $this->whileColumnIsPending('blocked_addresses', 'blocked_by_integration_key_id', [BlockedAddresses::class], function () use ($made, $as, $admin): void {
            $range = '198.51.100.'.random_int(1, 254);
            $this->assertUnavailable($this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $range, 'reason' => 'Probing the sign-in pages.'], KeysAlone::headers($made)));
            $this->assertFalse($this->stored(BlockedAddress::class)->where('range', $range)->exists(), 'The key blocked nothing.');

            $byPerson = (string) $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => '203.0.113.'.random_int(1, 254), 'reason' => 'Probing the sign-in pages.'], $as)->assertStatus(201)->json('id');
            $this->assertSame($admin->public_id, $this->stored(BlockedAddress::class)->where('public_id', $byPerson)->sole()->blocked_by_person);
        });
    }

    public function test_while_the_other_column_of_the_pair_a_record_keeps_is_pending_a_key_is_refused_and_a_person_is_taken(): void
    {
        $made = $this->key(self::PEOPLE_ACTS);
        [$admin, $as] = $this->signedIn(self::PEOPLE_ACTS);
        $person = $this->people->withSignIn();
        $other = $this->people->withSignIn();

        $this->whileColumnIsPending('suspensions', 'lifted_by_integration_key_id', [SuspensionRepository::class], function () use ($made, $as, $admin, $person, $other): void {
            $this->assertUnavailable($this->suspend($person, KeysAlone::headers($made)));
            $this->assertFalse($this->app->make(SuspensionRepository::class)->isSuspended($person), 'The key suspended nobody.');

            $this->suspend($other, $as)->assertStatus(200);
            $this->assertSame($admin->id, $this->stored(Suspension::class)->where('person_id', $other->id)->sole()->suspended_by_person_id);
        });
    }

    public function test_while_a_column_of_another_record_the_act_writes_is_pending_a_key_is_refused_and_a_person_is_taken(): void
    {
        $made = $this->key(self::PEOPLE_ACTS);
        [, $as] = $this->signedIn(self::PEOPLE_ACTS);
        [$kept, $merged] = [$this->people->person(), $this->people->person()];
        [$keptByPerson, $mergedByPerson] = [$this->people->person(), $this->people->person()];

        $this->whileColumnIsPending('certification_holdings', 'revoked_by_integration_key_id', [], function () use ($made, $as, $kept, $merged, $keptByPerson, $mergedByPerson): void {
            $this->assertUnavailable($this->merge($kept, $merged, KeysAlone::headers($made)));
            $this->assertNull($this->stored(Person::class)->whereKey($merged->id)->sole()->merged_into_person_id, 'The key merged nothing.');

            $this->merge($keptByPerson, $mergedByPerson, $as)->assertStatus(200);
            $this->assertSame($keptByPerson->id, $this->stored(Person::class)->whereKey($mergedByPerson->id)->sole()->merged_into_person_id);
        });
    }

    /**
     * Suspend a person through the API.
     *
     * @param  Person  $person  Who is suspended.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function suspend(Person $person, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/suspend', ['reason' => 'Left the door propped open.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $headers));
    }

    /**
     * Merge one record into another through the API.
     *
     * @param  Person  $kept  The record kept.
     * @param  Person  $merged  The record merged into it.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function merge(Person $kept, Person $merged, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/merge', ['mergedPersonId' => $merged->public_id], $this->withTagOf('/api/v1/people/'.$kept->public_id, $headers));
    }
}
