<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Services\SignInPages\SignInAddressRequests;
use App\Support\ActedBy;
use App\Support\SignInPages\SignInPagesNotices;
use Database\Fixtures\CallerFixture;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\FirstParty\OnlyFrontends;

/**
 * A sign-in address changed for a person by an admin, confirmed from the new address (docs/design.md
 * MEM-21, D119, SEC-16): the sign-in pages bind the people part's confirmations; asking sends a link to
 * the new address alone, in the asking transaction; nothing changes until the link is pressed there; the
 * press makes the change with the ID check, once; and an address another person signs in with is asked
 * and confirmed exactly as any other, and changes nothing.
 */
final class AddressConfirmationTest extends SignInPagesTestCase
{
    public function test_the_sign_in_pages_bind_the_confirmations(): void
    {
        $this->assertInstanceOf(SignInAddressRequests::class, $this->app->make(SignInAddressConfirmations::class));
    }

    public function test_a_change_made_for_a_person_is_made_once_it_is_confirmed_from_the_new_address(): void
    {
        $person = $this->people->withSignIn();
        $old = $this->addressOf($person);
        $new = 'given-'.Str::lower(Str::random(10)).'@example.org';

        $this->askFor($person, $new);
        $this->workQueue();
        $link = $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new);

        $this->assertSame($old, $this->addressOf($person), 'Nothing changes before it is confirmed.');
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $old));
        $this->follow($this->browse('GET', $link))->assertStatus(200)->assertSee('Confirm this address');
        $this->assertSame($old, $this->addressOf($person), 'Opening the link changes nothing.');
        $this->assertSame('/signIn/addressConfirmed', $this->pathOf($this->browse('POST', '/signIn/confirmAddress')));
        $this->assertSame($new, $this->addressOf($person));
        $this->assertSame([], $this->openSessionsOf($person), 'Confirming signs nobody in.');
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $link)));
    }

    public function test_an_address_another_person_signs_in_with_is_asked_and_confirmed_the_same_and_changes_nothing(): void
    {
        $person = $this->people->withSignIn();
        $other = $this->people->withSignIn();
        $old = $this->addressOf($person);
        $taken = $this->addressOf($other);

        $this->askFor($person, strtoupper($taken));
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, strtoupper($taken)));
        $confirmed = $this->browse('POST', '/signIn/confirmAddress');

        $this->assertSame('/signIn/addressConfirmed', $this->pathOf($confirmed));
        $this->assertSame($old, $this->addressOf($person));
        $this->assertSame($taken, $this->addressOf($other));
    }

    public function test_a_persons_own_ask_is_kept_in_a_transaction_of_its_own_and_is_part_of_one_it_is_asked_in(): void
    {
        $person = $this->people->withSignIn();
        $session = $this->app->make(SignInSessionRepository::class)->start($person, SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $requests = $this->app->make(SignInAddressRequests::class);
        $begun = 0;
        Event::listen(TransactionBeginning::class, static function () use (&$begun): void {
            $begun++;
        });

        $requests->askOwn($person, 'own-'.Str::lower(Str::random(8)).'@example.org', $session);
        $alone = $begun;
        try {
            DB::transaction(function () use ($requests, $person, $session): void {
                $requests->askOwn($person, 'own-rolled-back-'.Str::lower(Str::random(8)).'@example.org', $session);
                throw new \RuntimeException('The operation failed after asking.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, $alone, 'Asked with no transaction open, the ask opens its own.');
        $this->assertSame(1, $this->waitingJobs(), 'The ask kept alone sends its link; the one rolled back with the transaction it was asked in sends nothing.');
    }

    public function test_a_request_rolled_back_with_its_check_sends_nothing(): void
    {
        $person = $this->people->withSignIn();

        try {
            DB::transaction(function () use ($person): void {
                $this->askFor($person, 'rolled-back-'.Str::lower(Str::random(8)).'@example.org');
                throw new \RuntimeException('The operation failed after asking.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $this->waitingJobs());
    }

    public function test_the_link_of_a_change_made_for_a_person_lands_on_the_frontend_on_file_and_on_the_servers_page_while_none_is(): void
    {
        foreach ([true, false] as $registered) {
            $person = $this->people->withSignIn();
            $new = 'landing-'.Str::lower(Str::random(10)).'@example.org';
            $origin = null;

            $link = $this->app->make(OnlyFrontends::class)->among(function () use ($registered, &$origin): void {
                $origin = $registered ? $this->app->make(MarkedFrontends::class)->make()->origin : null;
            }, function () use ($person, $new): string {
                $this->askFor($person, $new);
                $this->workQueue();

                return $this->sentLink(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new);
            });

            $this->assertLandsOn($origin, $link);
        }
    }

    /**
     * Record an ID check and ask the new address, as the operation does, in one transaction.
     *
     * @param  Person  $person  The person whose address changes.
     * @param  string  $address  The new address.
     */
    private function askFor(Person $person, string $address): void
    {
        DB::transaction(function () use ($person, $address): void {
            $check = $this->app->make(SignInAddressRepository::class)->recordIdCheck($person, 'driver license', ActedBy::person($this->people->person()), $address, false);
            $this->assertInstanceOf(SignInAddressCheck::class, $check);
            $this->app->make(SignInAddressConfirmations::class)->requestConfirmation($person, $address, $check);
        });
    }
}
