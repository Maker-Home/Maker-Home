<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Integrations\PluginState;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\SignInPages\Passwords;
use App\Support\Imports\ImportFields;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * How the import matches a source's person with no link to someone on record: a confirmed email address, else the name
 * with the day of birth as the duplicate finder compares them (MIG-3, INT-15).
 */
final class ImportMatchingTest extends ImportsTestCase
{
    public function test_a_childs_record_that_carries_a_parents_address_does_not_take_the_parents_record(): void
    {
        $source = $this->source();
        $email = 'parent-'.$this->tail().'@example.org';
        $child = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Child Sample', email: $email));
        $this->held->hold($source->name(), self::personRecord('p1', 'Parent Sample', [ImportFields::EMAIL => $email]));
        $people = $this->rows('people');

        $run = $this->importFrom($source);

        $this->assertSame([0, 0, 1], [$run->madeCount, $run->changedCount, $run->unplacedCount]);
        $this->assertEquals([new UnplacedEntry('people', 'p1', 'Their email address is on record here but is not known to be that person\'s: it is not their sign-in address, and it was not imported.')], $this->unplacedOf($run));
        $this->assertSame($people, $this->rows('people'), 'Nobody is made beside the child either.');
        $this->assertSame('Child Sample', $this->stored(Person::class)->whereKey($child->id)->sole()->display_name);
        $this->assertNull($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'p1')->first());
    }

    public function test_a_record_that_leads_to_nobody_is_named_as_the_source_names_it_and_one_that_leads_to_a_person_names_the_person(): void
    {
        $source = $this->source();
        $email = 'parent-'.$this->tail().'@example.org';
        $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Child Sample', email: $email));
        $parent = self::personRecord('p1', 'Parent Sample', [ImportFields::EMAIL => $email]);
        $this->held->hold($source->name(), $parent, self::personRecord('g1', 'Gone Sample'));
        $this->importFrom($source);
        $gone = $this->stored(Person::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'g1')->sole()->localId())->sole();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $parent);

        $run = $this->importFrom($source);

        $nobody = $this->entryOf($run, 'people', 'p1');
        $this->assertSame(['Parent Sample', null, null, 'Link their record to a person here', null], [$nobody->name, $nobody->person, $nobody->recordType, $nobody->step, $nobody->stepAt]);
        $left = $this->entryOf($run, 'people', 'g1');
        $this->assertSame([null, $gone->public_id, PluginReferenceType::Person, null, 'Nothing to do'], [$left->name, $left->person?->id->value, $left->recordType, $left->record, $left->step], 'A person here is named by the person alone.');
    }

    public function test_a_sign_in_address_matches_whatever_the_name_and_the_day_of_birth(): void
    {
        $source = $this->source();
        $person = $this->signsInHere();
        $email = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->value;
        $this->held->hold($source->name(), self::personRecord('s1', 'Wholly Other Name', [ImportFields::EMAIL => $email, ImportFields::DATE_OF_BIRTH => $this->day(-5000)]));

        $run = $this->importFrom($source);

        $this->assertSame([0, 0, 1], [$run->madeCount, $run->unplacedCount, $run->refusedCount]);
        $this->assertSame($person->id, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 's1')->sole()->localId());
    }

    public function test_an_address_two_people_hold_matches_nobody_even_when_one_signs_in_with_it(): void
    {
        $source = $this->source();
        $signsIn = $this->signsInHere();
        $records = $this->app->make(PersonRepository::class);
        $email = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($signsIn)?->value;
        $records->create(new NewPerson(legalName: 'Typed Sample', email: strtoupper($email)));
        $this->held->hold($source->name(), self::personRecord('h1', $signsIn->display_name, [ImportFields::EMAIL => $email]));

        $run = $this->importFrom($source);

        $this->assertSame([0, 1], [$run->madeCount, $run->unplacedCount]);
        $this->assertSame('Their email address is held by 2 people here, so it is not known to be one person\'s.', $this->unplacedOf($run)[0]->reason);
    }

    public function test_with_no_email_a_name_that_differs_only_in_case_and_spaces_matches_with_the_day_of_birth(): void
    {
        $source = $this->source();
        $tail = $this->tail();
        $born = $this->day(-10000);
        $onRecord = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: "Linnea Sample {$tail}", dateOfBirth: new \DateTimeImmutable($born.' 00:00:00', new \DateTimeZone('UTC'))));
        $this->held->hold(
            $source->name(),
            self::personRecord('n1', '  linnea SAMPLE '.strtoupper($tail).' ', [ImportFields::DATE_OF_BIRTH => $born]),
            self::personRecord('n2', "Linnea Sample {$tail}", [ImportFields::DATE_OF_BIRTH => $this->day(-9000)]),
        );
        $people = $this->rows('people');

        $run = $this->importFrom($source);

        $this->assertSame($onRecord->id, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'n1')->sole()->localId());
        $this->assertSame([1, 1], [$run->madeCount, $run->changedCount], 'The same name on another day of birth is another person.');
        $this->assertSame($people + 1, $this->rows('people'));
    }

    public function test_a_source_switched_off_is_in_charge_of_nobody(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('o1', 'Osier Sample'));
        $this->importFrom($source);
        $person = $this->stored(Person::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->sole()->localId())->sole();
        $charge = $this->app->make(ContactDetailsOwnership::class);
        $this->assertTrue($charge->isManagedExternally($person));

        $administration = $this->app->make(PluginAdministration::class);
        $off = $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($source, PluginState::Off)));

        $this->assertInstanceOf(InstalledPlugin::class, $off);
        $this->assertFalse($charge->isManagedExternally($person));
    }

    public function test_a_temporary_password_leaves_the_source_in_charge_and_a_chosen_one_ends_its_charge(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('o2', 'Osier Sample'));
        $this->importFrom($source);
        $person = $this->stored(Person::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->sole()->localId())->sole();
        $charge = $this->app->make(ContactDetailsOwnership::class);
        $passwords = $this->app->make(Passwords::class);

        DB::transaction(static fn (): mixed => $passwords->setTemporary($person, 'k7mtw3hzr9cxv2pq', CarbonImmutable::now()->addDays(7)));

        $this->assertTrue($charge->isManagedExternally($person), 'An admin\'s temporary password leaves the source in charge.');
        $this->assertArrayHasKey($person->id, $charge->getManagedExternallyByPerson([$person]));
        DB::transaction(static fn (): mixed => $passwords->set($person, 'a password the person chose'));
        $this->assertFalse($charge->isManagedExternally($person), 'A password the person chose ends its charge.');
        $this->assertSame([], $charge->getManagedExternallyByPerson([$person]));
    }
}
