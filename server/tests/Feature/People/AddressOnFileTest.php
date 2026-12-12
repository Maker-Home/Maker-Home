<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\AddressOnFile;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Support\People\NewPerson;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The one answer to whether an address is on file (docs/design.md D224, MEM-4, MIG-4): the record that
 * signs in with it, or else each record the move brought that signs in with no address and holds it
 * confirmed, and nobody for an address that nobody proved.
 */
final class AddressOnFileTest extends MembershipsTestCase
{
    public function test_the_record_that_signs_in_with_an_address_is_the_one_on_file_ignoring_case(): void
    {
        $member = $this->people->withSignIn();
        $address = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($member)?->value;
        $brought = $this->brought($this->confirmedAt($address));

        $this->assertSame([$member->id], $this->keys($this->onFile()->listByEmail(strtoupper($address))), 'A record that signs in with it wins over one the move brought that holds it.');
        $this->assertSame([$brought->id], $this->keys($this->onFile()->listByEmail($address, except: $member)), 'Left out, the record that signs in is not answered.');
    }

    public function test_each_record_the_move_brought_that_holds_the_address_confirmed_is_on_file(): void
    {
        $address = 'shared-'.bin2hex(random_bytes(5)).'@example.org';
        $first = $this->brought($this->confirmedAt($address));
        $second = $this->brought($this->confirmedAt(strtoupper($address)));

        $this->assertSame([$first->id, $second->id], $this->keys($this->onFile()->listByEmail($address)), 'Both people the move brought, oldest first.');
        $this->assertSame([$second->id], $this->keys($this->onFile()->listByEmail($address, except: $first)));
    }

    public function test_an_address_nobody_proved_or_held_by_a_record_the_move_did_not_bring_is_on_file_for_nobody(): void
    {
        $typed = 'typed-'.bin2hex(random_bytes(5)).'@example.org';
        $records = $this->app->make(PersonRepository::class);
        $this->brought(DB::transaction(static fn (): Person => $records->create(new NewPerson('Sample Unproven', email: $typed))));
        $notBrought = 'local-'.bin2hex(random_bytes(5)).'@example.org';
        $this->confirmedAt($notBrought);

        $this->assertSame([], $this->onFile()->listByEmail($typed), 'An address nobody confirmed is on file for nobody.');
        $this->assertSame([], $this->onFile()->listByEmail($notBrought), 'A confirmed address of a record the move did not bring, which signs nobody in, is on file for nobody.');
        $this->assertSame([], $this->onFile()->listByEmail('nobody-'.bin2hex(random_bytes(5)).'@example.org'));
    }

    /**
     * Link a person from an import source of the test's own, as the move brings them.
     *
     * @param  Person  $person  The person.
     */
    private function brought(Person $person): Person
    {
        DB::transaction(static function () use ($person): void {
            $source = new PluginRecord(['name' => 'Source'.bin2hex(random_bytes(4)), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.bin2hex(random_bytes(5)), 'person_id' => $person->id]))->save();
        });

        return $person;
    }

    /**
     * The decider, as the container gives it.
     */
    private function onFile(): AddressOnFile
    {
        return $this->app->make(AddressOnFile::class);
    }

    /**
     * A new person whose email is the address, confirmed.
     *
     * @param  string  $address  The address.
     */
    private function confirmedAt(string $address): Person
    {
        $records = $this->app->make(PersonRepository::class);

        return DB::transaction(static fn (): Person => $records->create(new NewPerson('Sample Holder', email: $address, emailConfirmed: true)));
    }

    /**
     * The row keys of some people, in their order.
     *
     * @param  list<Person>  $people  The people.
     * @return list<int>
     */
    private function keys(array $people): array
    {
        return array_map(static fn (Person $person): int => $person->id, $people);
    }
}
