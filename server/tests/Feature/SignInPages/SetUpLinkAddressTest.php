<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\SignInPages\LinkType;
use App\Jobs\SignInPages\SendSetUpLink;
use App\Models\People\Person;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInLinks;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\FirstParty\OnlyFrontends;

/**
 * The set-up link confirms its address (docs/design.md MEM-4): choosing a first password from a set-up
 * link emailed to the sign-in address confirms that address while it is still the person's, and a link
 * sent nowhere, or to another address, confirms nothing.
 */
final class SetUpLinkAddressTest extends SignInPagesTestCase
{
    public function test_a_first_password_from_an_emailed_set_up_link_confirms_the_address_it_was_sent_to(): void
    {
        $person = $this->joined();
        $this->app->make(LinkMessages::class)->sendSetUp($person, null);
        $link = $this->linkSentTo(SignInPagesNotices::SET_UP_LINK, $this->addressOf($person));
        $this->assertSame($this->addressOf($person), (new SignInLink)->newQuery()->where('person_id', $person->id)->sole()->new_address);
        $this->browse('GET', $link);
        $this->assertNull($this->confirmedAt($person), 'Opening the link confirms nothing.');

        $set = $this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);

        $this->assertSame('/signIn/security', $this->pathOf($set));
        $this->assertNotNull($this->confirmedAt($person));
    }

    public function test_a_set_up_link_sent_nowhere_or_to_another_address_confirms_nothing(): void
    {
        $links = $this->app->make(SignInLinks::class);
        $printed = $this->joined();
        $elsewhere = $this->joined();
        $issued = [
            [$printed, $links->issue($printed, LinkType::SetUp)],
            [$elsewhere, $links->issue($elsewhere, LinkType::SetUp, newAddress: 'someone-else-'.Str::lower(Str::random(8)).'@example.org')],
        ];

        foreach ($issued as [$person, $link]) {
            $this->cookie = null;
            $this->browse('GET', self::linkPath($link->address));
            $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD])));
            $this->assertNull($this->confirmedAt($person));
        }
    }

    public function test_a_set_up_link_lands_on_the_frontend_on_file_and_on_the_servers_page_while_none_is(): void
    {
        foreach ([true, false] as $registered) {
            $person = $this->joined();
            $origin = null;

            $link = $this->app->make(OnlyFrontends::class)->among(function () use ($registered, &$origin): void {
                $origin = $registered ? $this->app->make(MarkedFrontends::class)->make()->origin : null;
            }, function () use ($person): string {
                $this->app->make(Dispatcher::class)->dispatch((new SendSetUpLink($person->public_id))->onQueue($this->queue->name));
                $this->workQueue();

                return $this->sentLink(SignInPagesNotices::SET_UP_LINK, $this->addressOf($person));
            });

            $this->assertLandsOn($origin, $link);
        }
    }

    /**
     * A person as joining online leaves them: a first sign-in address, not yet confirmed, and no password.
     */
    private function joined(): Person
    {
        $person = $this->people->person();
        $address = $this->onFile($person);
        DB::transaction(fn (): mixed => $this->app->make(SignInAddressRepository::class)->setFirstAddress($person, $address));
        $this->assertNull($this->confirmedAt($person));

        return $person;
    }

    /**
     * The address on file for a person's messages.
     *
     * @param  Person  $person  The person.
     */
    private function onFile(Person $person): string
    {
        $address = $this->app->make(PersonRepository::class)->getEmail($person)?->value;
        $this->assertIsString($address);

        return $address;
    }

    /**
     * When the person's sign-in address was confirmed; null while it is not.
     *
     * @param  Person  $person  The person.
     */
    private function confirmedAt(Person $person): ?\DateTimeInterface
    {
        return $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->confirmed_at;
    }
}
