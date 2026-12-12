<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Imports\ImportLinkType;
use App\Enums\SignInPages\LinkType;
use App\Jobs\SignInPages\SendSignInLink;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\SignInPages\Passwords;
use App\Support\Imports\ImportFields;
use App\Support\People\NewPerson;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The address on a person's record in the old system is the one they sign in with here (docs/design.md
 * D286, MIG-4, MEM-21): the import gives it as their first sign-in address, confirmed, so "forgot password"
 * finds them as it finds anyone; an address another person here signs in with stays for messages alone
 * and is listed; the source stays in charge of their details until they set a password (MIG-25); and a
 * person an earlier run brought with no sign-in address is given one by the next whole run.
 */
final class ImportSignInAddressTest extends ImportsTestCase
{
    public function test_a_person_made_signs_in_with_the_address_the_source_gives_and_forgot_password_finds_them(): void
    {
        $notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $notifier);
        $source = $this->source();
        $address = 'brought-'.$this->tail().'@example.org';
        $this->held->hold($source->name(), self::personRecord('a1', 'Sample Brought', [ImportFields::EMAIL => $address]));

        $this->importFrom($source);

        $person = $this->personOf($source->recordId, 'a1');
        $point = $this->app->make(SignInAddressRepository::class)->findForPerson($person);
        $this->assertSame($address, $point?->value, 'The address the source gives is the one they sign in with.');
        $this->assertNotNull($point->confirmed_at, 'An address the import brought counts as confirmed.');
        $this->assertTrue($point->for_messages);
        $this->assertTrue($this->app->make(ContactDetailsOwnership::class)->isManagedExternally($person), 'With no password set, the source is still in charge of their details.');

        $this->app->call([new SendSignInLink(strtoupper($address), LinkType::Reset), 'handle']);

        $this->assertCount(1, $notifier->to(SignInPagesNotices::RESET_LINK, $address), '"Forgot password" sends the person brought over the link that chooses a password.');
    }

    public function test_a_second_run_brings_a_person_with_no_password_up_to_date_and_leaves_one_who_set_a_password(): void
    {
        $source = $this->source();
        $address = 'second-'.$this->tail().'@example.org';
        $this->held->hold($source->name(), self::personRecord('a2', 'Sample First', [ImportFields::EMAIL => $address]));
        $this->importFrom($source);
        $person = $this->personOf($source->recordId, 'a2');

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('a2', 'Sample Renamed', [ImportFields::EMAIL => $address]));
        $again = $this->importFrom($source);

        $this->assertSame([0, 1, 0], [$again->madeCount, $again->changedCount, $again->refusedCount], 'A sign-in address alone does not take the person\'s details from the source.');
        $this->assertSame('Sample Renamed', $this->stored(Person::class)->whereKey($person->id)->sole()->display_name);

        DB::transaction(fn (): mixed => $this->app->make(Passwords::class)->set($person, 'a sample password of the tests'));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('a2', 'Sample Third', [ImportFields::EMAIL => $address]));
        $third = $this->importFrom($source);

        $this->assertSame(1, $third->refusedCount, 'Once they have set a password, their details are their own.');
        $this->assertSame('Sample Renamed', $this->stored(Person::class)->whereKey($person->id)->sole()->display_name);
        $this->assertFalse($this->app->make(ContactDetailsOwnership::class)->isManagedExternally($person));
    }

    public function test_an_address_another_person_signs_in_with_stays_for_messages_alone_and_is_listed(): void
    {
        $source = $this->source();
        $address = 'shared-'.$this->tail().'@example.org';
        $this->held->hold($source->name(),
            self::personRecord('a3', 'Sample Older', [ImportFields::EMAIL => $address]),
            self::personRecord('a4', 'Sample Sharer', [ImportFields::EMAIL => strtoupper($address), ImportFields::PHONE => '+1 555 0100 0044']),
        );

        $run = $this->importFrom($source);

        $first = $this->personOf($source->recordId, 'a3');
        $this->assertSame($address, $this->app->make(SignInAddressRepository::class)->findForPerson($first)?->value);
        $listed = array_values(array_filter($this->differencesOf($run), static fn (array $difference): bool => str_contains($difference[2], 'sign-in address of someone else here')));
        $this->assertCount(1, $listed, 'The record whose address another signs in with is listed, once.');
        $this->assertSame('a4', $listed[0][1]);
        $sharer = $this->personOf($source->recordId, 'a4');
        $this->assertSame($sharer->id, $listed[0][3]);
        $this->assertNull($this->app->make(SignInAddressRepository::class)->findForPerson($sharer), 'Nothing of a sign-in is given.');
        $this->assertSame(strtoupper($address), $this->app->make(PersonRepository::class)->getEmail($sharer)?->value, 'The address stays theirs for messages.');
    }

    public function test_a_whole_run_gives_a_sign_in_address_to_a_person_an_earlier_run_brought_without_one(): void
    {
        $source = $this->source();
        $address = 'earlier-'.$this->tail().'@example.org';
        $records = $this->app->make(PersonRepository::class);
        $before = DB::transaction(static fn (): Person => $records->create(new NewPerson('Sample Before', email: $address, emailConfirmed: true)));
        DB::transaction(static function () use ($source, $before): void {
            (new ImportLink(['plugin_id' => $source->recordId, 'type' => ImportLinkType::Person, 'source_reference' => 'a5', 'person_id' => $before->id]))->save();
        });
        $this->assertNull($this->app->make(SignInAddressRepository::class)->findForPerson($before));
        $this->held->hold($source->name(), self::personRecord('a5', 'Sample Before', [ImportFields::EMAIL => $address]));

        $run = $this->importFrom($source);

        $this->assertSame(1, $run->changedCount);
        $this->assertSame($address, $this->app->make(SignInAddressRepository::class)->findForPerson($before)?->value, 'The person brought before signs in with their address now.');
    }

    /**
     * The person a record of the source is linked to.
     *
     * @param  ?int  $pluginId  The source's plugin record.
     * @param  string  $externalId  The record's id at the source.
     */
    private function personOf(?int $pluginId, string $externalId): Person
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $pluginId)->where('type', ImportLinkType::Person->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }
}
