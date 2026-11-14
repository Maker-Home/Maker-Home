<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Memberships\Memberships;
use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkKind;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Support\Api\Caller;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Integrations\InstalledProvider;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * What an admin settles by hand of what a run left (docs/design.md MIG-3, MIG-25, MIG-29, R90, R117,
 * R229, R242, R251 to R253), through the whole API layer: a record that matched nobody is linked, through
 * the real permission function, after another person was refused; what the link then does on the next
 * runs, to a person who signs in and to one who does not; a link undone; a record the source no longer
 * gives settled, with a membership's spans ended; a person's own refresh read back; and that an address a
 * person typed and confirmed matches nobody.
 */
final class ImportHandSettlementsTest extends ImportsTestCase
{
    public function test_a_link_by_hand_through_the_real_permission_function_is_the_admins_and_the_next_runs_follow_it(): void
    {
        $source = $this->source();
        [$admin, $as] = $this->realAdmin();
        $person = $this->typedPerson('Old Sample');
        $signsIn = $this->people->withSignIn();
        $other = $this->people->person();
        $this->held->hold(
            $source->name(),
            self::personRecord('w1', 'New Sample', [ImportFields::EMAIL => $this->emailOf($person)]),
            self::personRecord('w2', 'Brought Sample', [ImportFields::EMAIL => $this->emailOf($this->typedPerson('Third Sample'))]),
            self::personRecord('w3', 'Other Sample'),
        );
        $run = $this->importFrom($source);
        $lines = $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/unplacedRecords', headers: $as)->assertStatus(200);
        $lines->assertJsonPath('items.0.sourceReference', 'w1')->assertJsonPath('items.0.linkable', true)->assertJsonPath('items.0.gone', false);
        $refreshed = $this->stored(Person::class)->whereKey($this->link($source, 'w3')->localId())->sole();
        $this->importFrom($source, false, $refreshed);

        $linked = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/importLinks', ['providerId' => $source->id->value, 'sourceReference' => 'w1'], $as);

        $linked->assertStatus(201)->assertJsonPath('personId', $person->public_id);
        $entry = DB::table('audit_entries')->where('record_kind', 'importLink')->where('record_public_id', (string) $linked->json('id'))->where('action', 'created')->sole();
        $this->assertSame([$admin->public_id, 'linkImportedRecord'], [$entry->actor_person_id, $entry->operation_id], 'The entry names the admin who linked it.');
        $this->assertStringContainsString($person->public_id, (string) $entry->changes, 'And the person the record is linked to.');
        $this->callOperation('POST', '/api/v1/people/'.$signsIn->public_id.'/importLinks', ['providerId' => $source->id->value, 'sourceReference' => 'w2'], $as)->assertStatus(201);
        $merged = $this->people->person();
        $this->actors->actingAs(FakeActorContext::person(), fn (): Person|Refusal => DB::transaction(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($other, $merged)));
        $this->callOperation('POST', '/api/v1/people/'.$merged->public_id.'/importLinks', ['providerId' => $source->id->value, 'sourceReference' => 'w2'], $as)->assertStatus(404);

        $this->importFrom($source);
        $again = $this->importFrom($source);

        $this->assertSame('New Sample', $this->stored(Person::class)->whereKey($person->id)->sole()->name, 'The next run brings the linked person\'s name.');
        $this->assertSame($signsIn->name, $this->stored(Person::class)->whereKey($signsIn->id)->sole()->name, 'One who signs in keeps their own.');
        $this->assertSame($person->id, $this->link($source, 'w1')->person_id, 'A second run does not undo the link.');
        $this->assertSame([0, 0], [$again->madeCount, $again->unplacedCount]);
    }

    public function test_a_link_undone_leaves_the_details_and_the_record_waits_to_be_linked_again(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportRun, Permission::SystemImportView]);
        [, $stranger] = $this->signedIn([Permission::SystemImportRun]);
        $this->held->hold($source->name(), self::personRecord('u1', 'Undone Sample'));
        $this->importFrom($source);
        $person = $this->stored(Person::class)->whereKey($this->link($source, 'u1')->localId())->sole();
        $right = $this->people->person();
        $this->permissions->reach($adminId, $person->public_id, $right->public_id);
        $path = '/api/v1/people/'.$person->public_id.'/importLinks/'.$source->id->value;

        $this->callOperation('DELETE', $path, headers: $stranger)->assertStatus(404);
        $this->callOperation('DELETE', $path.'?force=1', headers: $as)->assertStatus(400);
        $undone = $this->callOperation('DELETE', $path, headers: $as);

        $undone->assertStatus(204);
        $this->assertSame('no-store', $undone->headers->get('Cache-Control'));
        $link = $this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('source_reference', 'u1')->sole();
        $this->assertSame(ImportLinkEnd::Undone, $link->end_kind);
        $this->assertSame('Undone Sample', $this->stored(Person::class)->whereKey($person->id)->sole()->name, 'The details stay as they stand.');
        $this->assertFalse($this->app->make(ContactDetailsCharge::class)->isInChargeElsewhere($person), 'The source is in charge of them no more.');
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(404);
        $next = $this->importFrom($source);
        $this->assertSame([0, 1], [$next->madeCount, $next->unplacedCount], 'The record matches nobody and makes nobody.');
        $this->callOperation('GET', '/api/v1/importRuns/'.$next->publicId->value.'/unplacedRecords', headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.linkable', true)->assertJsonPath('items.0.reason', 'Its link to a person here was undone by hand, so it matches nobody and waits to be linked by hand again.');
        $this->callOperation('POST', '/api/v1/people/'.$right->public_id.'/importLinks', ['providerId' => $source->id->value, 'sourceReference' => 'u1'], $as)->assertStatus(201);
        $this->assertSame([$right->id, null], [$this->link($source, 'u1')->person_id, $this->link($source, 'u1')->end_kind], 'Its one row now leads to the right person.');
    }

    public function test_a_record_the_source_no_longer_gives_is_settled_and_a_membership_ended_on_the_day_given(): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemImportRun, Permission::SystemImportView]);
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $this->held->hold($source->name(), self::personRecord('s1', 'Settled Sample'), self::membershipRecord('s1:one', 's1', 'one', $this->day(-30), $this->day(30)));
        $this->importFrom($source);
        $membership = $this->link($source, 's1:one', ImportLinkKind::Membership);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('s1', 'Settled Sample'));
        $run = $this->importFrom($source);
        $this->assertSame('memberships 0 1', $this->goneLine($run, 'memberships here that the source no longer gives'), $this->dump($run));
        $body = ['providerId' => $source->id->value, 'kind' => 'memberships', 'sourceReference' => 's1:one', 'endsOn' => $this->day(-1)];

        $this->callOperation('POST', '/api/v1/importSettlements', [...$body, 'reason' => 'x'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('POST', '/api/v1/importSettlements', [...$body, 'kind' => 'people', 'sourceReference' => 's1'], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $settled = $this->callOperation('POST', '/api/v1/importSettlements', $body, $as);

        $settled->assertStatus(204);
        $this->assertSame('no-store', $settled->headers->get('Cache-Control'));
        $this->assertSame(ImportLinkEnd::Settled, $this->stored(ImportLink::class)->whereKey($membership->id)->sole()->end_kind);
        $spans = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->localId())->get();
        $this->assertSame([$this->day(-1)], array_values(array_map(fn (MembershipPeriod $period): ?string => $this->app->make(Memberships::class)->paidThrough($period), $spans->all())));
        $this->callOperation('POST', '/api/v1/importSettlements', $body, $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/unplacedRecords', headers: $as)->assertStatus(200)->assertJsonPath('items.0.gone', true)->assertJsonPath('items.0.settled', true);
        $next = $this->importFrom($source);
        $this->assertSame(['memberships 0 0'], [$this->goneLine($next, 'memberships here that the source no longer gives')], 'A settled record is counted and listed no more.');
    }

    public function test_a_persons_own_refresh_is_read_back_and_another_persons_run_is_not_found(): void
    {
        $source = $this->source();
        [$refresherId, $as] = $this->signedIn([Permission::MembersPersonRefresh]);
        $this->held->hold($source->name(), self::personRecord('r1', 'Refreshed Sample'), self::personRecord('r2', 'Other Sample'));
        $whole = $this->importFrom($source);
        $person = $this->stored(Person::class)->whereKey($this->link($source, 'r1')->localId())->sole();
        $other = $this->stored(Person::class)->whereKey($this->link($source, 'r2')->localId())->sole();
        $this->permissions->reach($refresherId, $person->public_id, $other->public_id);
        $refresh = $this->importFrom($source, false, $person);

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/importRefreshes/'.$refresh->publicId->value, headers: $as);

        $read->assertStatus(200)->assertJsonPath('id', $refresh->publicId->value)->assertJsonPath('state', 'finished');
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/importRefreshes/'.$refresh->publicId->value, headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/importRefreshes/'.$whole->publicId->value, headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/importRefreshes/'.$refresh->publicId->value.'?x=1', headers: $as)->assertStatus(400);
    }

    public function test_an_address_a_person_typed_and_confirmed_matches_nobody(): void
    {
        $source = $this->source();
        $person = $this->typedPerson('Confirmed Sample');
        $point = $this->app->make(PersonRecords::class)->email($person);
        $this->assertNotNull($point);
        $this->actors->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static function () use ($point): bool {
            $point->confirmed_at = now()->toImmutable();

            return $point->save();
        }));
        $this->held->hold($source->name(), self::personRecord('c1', 'Confirmed Sample', [ImportFields::EMAIL => $this->emailOf($person)]));

        $run = $this->importFrom($source);

        $this->assertSame([1, 0], [$run->unplacedCount, $run->madeCount], 'A typed address shows only that its owner reads mail there.');
        $this->assertNull($this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('source_reference', 'c1')->first());
    }

    /**
     * A run's comparison and its lines, for a failure's message.
     *
     * @param  ImportRunRecord  $run  The run.
     */
    private function dump(ImportRunRecord $run): string
    {
        return (string) json_encode([$this->comparison($run), $this->differencesOf($run), $this->notPlacedOf($run)]);
    }

    /**
     * A system admin made by the permissions part, calling with a token whose session proved a second
     * factor, so the real permission function answers for them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function realAdmin(): array
    {
        $this->app->forgetInstance(PermissionAnswer::class);
        $admin = $this->people->person();
        $this->actors->actingAs(FakeActorContext::person(), fn (): RoleGrant => DB::transaction(fn (): RoleGrant => $this->app->make(SystemAdmins::class)->make($admin)));
        $token = $this->ids->next()->value;
        $this->callers->accept($token, $this->actors->actingAs(FakeActorContext::person(), fn (): Caller => $this->app->make(CallerFixture::class)->caller($admin, TokenScope::Everything)));

        return [$admin, ['Authorization' => 'Bearer '.$token]];
    }

    /**
     * A person whose email address they typed, never confirmed, so a record that gives it matches nobody.
     *
     * @param  string  $name  Their name.
     */
    private function typedPerson(string $name): Person
    {
        return $this->app->make(PersonRecords::class)->create(new NewPerson(name: $name, email: 'typed-'.$this->tail().'@example.org'));
    }

    /**
     * A person's email address.
     *
     * @param  Person  $person  The person.
     */
    private function emailOf(Person $person): string
    {
        return (string) $this->app->make(PersonRecords::class)->email($person)?->value;
    }

    /**
     * A source's link of a kind.
     *
     * @param  InstalledProvider  $source  The source.
     * @param  string  $outsideId  The source's id.
     * @param  ImportLinkKind  $kind  The kind.
     */
    private function link(InstalledProvider $source, string $outsideId, ImportLinkKind $kind = ImportLinkKind::Person): ImportLink
    {
        return $this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('kind', $kind->value)->where('source_reference', $outsideId)->sole();
    }

    /**
     * One line of a run's comparison, as its measure and its two figures.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  string  $measure  The end of the measure.
     */
    private function goneLine(ImportRunRecord $run, string $measure): string
    {
        foreach ($this->comparison($run) as [$name, $source, $here]) {
            if ($name === $measure) {
                return "memberships {$source} {$here}";
            }
        }

        return 'none';
    }
}
