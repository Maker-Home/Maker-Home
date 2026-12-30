<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\PersonRepository;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\Imports\PeopleImport;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\UnplacedEntry;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use App\Support\Settings\SettingChecks;
use Tests\Support\Api\ScriptedReauthentications;

/**
 * Settling what a run could not place: a record linked to a person by hand through the whole API layer, and what is
 * listed by the person here it is about (MIG-3, MEM-14, W-71).
 */
final class ImportSettlingTest extends ImportsTestCase
{
    /** The fields of a link answered. */
    private const array LINK_FIELDS = ['id', 'etag', 'pluginId', 'sourceReference', 'personId'];

    public function test_a_record_not_placed_is_linked_to_a_person_by_hand_and_the_run_says_it_is_settled(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunView]);
        $email = 'unconfirmed-'.$this->tail().'@example.org';
        $person = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sedge Sample', email: $email));
        $this->permissions->authorize($adminId, $person->public_id);
        $this->held->hold($source->name(), self::personRecord('h1', 'Sedge Sample', [ImportFields::EMAIL => $email]));
        $run = $this->importFrom($source);
        $this->assertSame(1, $run->unplacedCount);

        $response = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'h1'], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(self::LINK_FIELDS, array_keys((array) $response->json()));
        $response->assertJsonPath('pluginId', $source->id->value)->assertJsonPath('sourceReference', 'h1')->assertJsonPath('personId', $person->public_id);
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'h1')->sole();
        $this->assertSame([ImportLinkType::Person, $person->id, (string) $response->json('id')], [$link->type, $link->person_id, $link->public_id]);
        $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value, headers: $as)->assertStatus(200)->assertJsonPath('settledCount', 1);
        $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/unplacedRecords', headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.sourceReference', 'h1')->assertJsonPath('items.0.settled', true);

        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'h1'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['sourceReference']]]);
        $next = $this->importFrom($source);
        $this->assertSame([0, 0], [$next->unplacedCount, $next->madeCount], 'The next run brings the person from the link.');
    }

    public function test_linking_by_hand_refuses_what_it_declares_and_another_persons_id_as_one_of_none(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate]);
        [, $otherAdmin] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate]);
        $first = $this->people->person();
        $second = $this->people->person();
        $this->permissions->authorize($adminId, $first->public_id, $second->public_id);
        $this->held->hold($source->name(), self::personRecord('k1', 'Kept Sample'), self::personRecord('k2', 'Typed Sample', [ImportFields::EMAIL => $this->typedAddress()]), self::personRecord('k4', ''));
        $this->importFrom($source);
        $links = $this->rows('import_links');
        $path = '/api/v1/people/'.$first->public_id.'/importLinks';

        $this->callOperation('POST', $path, ['pluginId' => $source->id->value, 'sourceReference' => 'k2', 'personId' => $second->public_id], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['personId']]]);
        $this->callOperation('POST', $path, ['pluginId' => $this->ids->next()->value, 'sourceReference' => 'k2'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['pluginId']]]);
        $this->callOperation('POST', $path, ['pluginId' => $source->id->value, 'sourceReference' => 'k1'], $as)
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['sourceReference']]]);
        $this->callOperation('POST', $path, ['pluginId' => $source->id->value, 'sourceReference' => 'k4'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['sourceReference']]]);
        $this->callOperation('POST', $path, ['pluginId' => $source->id->value, 'sourceReference' => 'k2'], $as)->assertStatus(201);
        $this->held->hold($source->name(), self::personRecord('k3', 'Typed Sample', [ImportFields::EMAIL => $this->typedAddress()]));
        $this->importFrom($source);
        $this->callOperation('POST', $path, ['pluginId' => $source->id->value, 'sourceReference' => 'k3'], $as)
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['personId']]]);
        $this->runs()->start($source, true, null, null);
        $this->callOperation('POST', '/api/v1/people/'.$second->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'k3'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'runInProgress');

        $notTheirs = $this->callOperation('POST', '/api/v1/people/'.$second->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'k3'], $otherAdmin);
        $missing = $this->callOperation('POST', '/api/v1/people/'.$this->ids->next()->value.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'k3'], $otherAdmin);
        $notTheirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($missing->getContent(), $notTheirs->getContent(), 'Another person\'s id is refused as one that names nothing is.');
        $this->assertSame($links + 1, $this->rows('import_links'), 'Only the one link was made.');

        $reauthentications = new ScriptedReauthentications;
        $this->swap(ReauthenticationVerifier::class, $reauthentications);
        $this->callOperation('POST', '/api/v1/people/'.$second->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'k3'], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        [, $without] = $this->signedIn();
        $this->callOperation('POST', '/api/v1/people/'.$second->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'k3'])->assertStatus(401);
        $this->callOperation('POST', '/api/v1/people/'.$second->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'k3'], $without)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_person_made_who_looks_like_someone_on_record_is_listed_by_the_person_made(): void
    {
        $source = $this->source();
        $tail = $this->tail();
        $name = "Rush {$tail}";
        $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: $name, dateOfBirth: new \DateTimeImmutable($this->day(-12000))));
        $this->held->hold($source->name(), self::personRecord('d1', $name, [ImportFields::EMAIL => "rush-{$tail}@example.org", ImportFields::DATE_OF_BIRTH => $this->day(-12000)]));

        $run = $this->importFrom($source);

        $made = $this->stored(Person::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'd1')->sole()->localId())->sole();
        $this->assertSame(1, $run->possibleDuplicateCount);
        $this->assertSame([['people', 'd1', 'They were created here and look like someone already on record.', $made->id]], $this->differencesOf($run));
        $other = $this->source();
        $this->held->hold($other->name(), self::personRecord('d1', $name, [ImportFields::EMAIL => "rush-dry-{$tail}@example.org", ImportFields::DATE_OF_BIRTH => $this->day(-12000)]));
        $dry = $this->importFrom($other, true);
        $this->assertSame([['people', 'd1', 'They were created here and look like someone already on record.', null]], $this->differencesOf($dry), 'A dry run lists it and names nobody it would make, since nobody is kept.');
    }

    public function test_a_person_and_their_membership_the_source_no_longer_gives_are_ended_by_the_run_and_listed_by_the_person(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $kept = [self::personRecord('g2', 'Gust Sample'), self::membershipRecord('g2:one', 'g2', 'one', $this->day(-10), $this->day(20))];
        $this->held->hold($source->name(), self::personRecord('g1', 'Gale Sample'), self::membershipRecord('g1:one', 'g1', 'one', $this->day(-10), $this->day(20)), ...$kept);
        $this->importFrom($source);
        $gale = $this->stored(Person::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'g1')->sole()->localId())->sole();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$kept);

        $run = $this->importFrom($source);

        $this->assertSame([['people', 'g1', PeopleImport::GONE, $gale->id], ['memberships', 'g1:one', 'The source no longer gives this membership, so it was ended here.', $gale->id]], $this->differencesOf($run));
        $membership = $this->stored(Membership::class)->where('person_id', $gale->id)->sole();
        $memberships = $this->app->make(MembershipRepository::class);
        $ends = array_map(static fn (MembershipPeriod $period): ?string => $memberships->getPaidThrough($period), $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->get()->all());
        $this->assertSame([$this->day(-1)], array_values($ends), 'Its spans end on the day before the run.');
        $this->assertSame($this->day(-1), $membership->ends_on, 'It reads ended, never in grace.');
        $links = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->whereIn('source_reference', ['g1', 'g1:one'])->orderBy('id')->get();
        $this->assertSame([ImportLinkEnd::Gone, ImportLinkEnd::Gone], [$links[0]->end_type, $links[1]->end_type]);
        $this->assertNotNull($this->stored(Person::class)->whereKey($gale->id)->first(), 'The person stays.');

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('g3', 'Gill Sample'), self::membershipRecord('g3:one', 'g3', 'one', $this->day(-10), $this->day(20)));
        $this->held->refuse($source->name(), new Refusal(RefusalCode::Unavailable, 'Down.', 'Down.'));
        $failed = $this->importFrom($source);
        $this->assertSame([], $this->unplacedOf($failed), 'A read that failed lists nothing.');
        $this->assertSame(2, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->whereIn('source_reference', ['g2', 'g2:one'])->whereNull('ended_at')->count(), 'And ends nothing.');
    }

    public function test_a_whole_read_that_gives_no_membership_record_ends_no_membership_and_lists_nothing(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $this->held->hold($source->name(), self::personRecord('e1', 'Elm Sample'), self::membershipRecord('e1:one', 'e1', 'one', $this->day(-10), $this->day(20)));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('e1', 'Elm Sample'));

        $run = $this->importFrom($source);

        $this->assertNull($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'e1:one')->sole()->ended_at, 'An empty list is more likely a fault at the source than a source that emptied itself.');
        $this->assertSame([], $this->differencesOf($run));
    }

    public function test_a_membership_whose_standing_differs_from_the_sources_is_listed_by_its_holder(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $this->held->hold($source->name(), self::personRecord('s1', 'Sorrel Sample'), self::membershipRecord('s1:one', 's1', 'one', $this->day(-60), $this->day(-30), 'good'));

        $run = $this->importFrom($source);

        $holder = $this->stored(Membership::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 's1:one')->sole()->localId())->sole()->person_id;
        $this->assertSame([['memberships', 's1:one', 'This membership is lapsed here, and the source has it in good standing.', $holder]], $this->differencesOf($run));
        $this->assertSame([['field' => 'status', 'source' => 'good', 'here' => 'lapsed']], $this->entryOf($run, 'memberships', 's1:one')->differences, 'The line carries both statuses, as the API names them.');
    }

    public function test_the_source_plan_is_named_where_no_plan_here_is_mapped_and_a_map_entry_that_names_no_plan_is_refused(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('m1', 'Moor Sample'), self::membershipRecord('m1:l7', 'm1', 'level-7', $this->day(-1), $this->day(29)));

        $run = $this->importFrom($source);

        $this->assertEquals([new UnplacedEntry('memberships', 'm1:l7', 'No plan here is mapped to this membership\'s plan at the source, level-7.')], $this->notPlacedOf($run));
        $checks = $this->app->make(SettingChecks::class);
        $plan = $this->memberships->plan();
        $this->assertNull($checks->problem(ImportSettings::PLAN_MAP, [$source->name() => ['level-1' => $plan->public_id]]));
        $this->assertSame("The plan map's entry for {$source->name()}'s plan level-2 names no plan here.", $checks->problem(ImportSettings::PLAN_MAP, [$source->name() => ['level-1' => $plan->public_id, 'level-2' => $this->ids->next()->value]]));
        $this->assertSame("The plan map's entry for {$source->name()}'s plan level-3 names no plan here.", $checks->problem(ImportSettings::PLAN_MAP, [$source->name() => ['level-3' => 7]]));
        $this->assertSame('The plan map is an object of import sources by name.', $checks->problem(ImportSettings::PLAN_MAP, ['a list']));
    }

    /**
     * An address a person here typed and never confirmed, so a record that gives it matches nobody and
     * waits to be linked by hand.
     */
    private function typedAddress(): string
    {
        $email = 'typed-'.$this->tail().'@example.org';
        $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Other Sample', email: $email));

        return $email;
    }
}
