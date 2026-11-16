<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SignInPages\SetUpLinks;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\SignInPages\LinkType;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\SignInPages\SignInLink;
use App\Services\Claims\ClaimNotices;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\Passwords;
use App\Support\People\NewPerson;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Claiming a record the move brought, on the server's pages (docs/design.md MIG-4, MIG-25, W-72, NTF-9,
 * SEC-16): the claim's page shows nothing of the record before the sign-in is set; choosing a password
 * there sets up the sign-in with the address the link was sent to, signs the browser in and ends on the
 * page that links to the portal; of two records that share an address the second to claim is refused
 * without learning why and gives an address of its own; a claimed record that holds a role is told of
 * it; and from the claim on the import is no longer in charge of the person's details. A set-up link
 * asked inside a transaction that rolls back is never sent.
 */
final class ClaimPagesTest extends SignInPagesTestCase
{
    public function test_the_claims_page_shows_nothing_of_the_record_and_the_claim_sets_up_the_sign_in(): void
    {
        $person = $this->people->person();
        $address = $this->onFile($person);
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, 'https://portal.example.org');
        $this->app->make(LinkMessages::class)->sendClaim($person, $address);
        $link = $this->linkSentTo(SignInPagesNotices::CLAIM_LINK, $address);

        $page = $this->follow($this->browse('GET', $link));
        $page->assertStatus(200)->assertSee('Set up your sign-in')->assertDontSee($person->name)->assertDontSee($address);
        $this->assertNull($this->app->make(SignInAddresses::class)->of($person), 'Opening the link changes nothing.');
        $claimed = $this->browse('POST', '/signIn/claim', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);

        $this->assertSame('/signIn/claimed', $this->pathOf($claimed));
        $this->follow($claimed)->assertStatus(200)->assertSee('Your sign-in is set')->assertSee('https://portal.example.org');
        $this->assertSame($address, $this->addressOf($person));
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, self::PASSWORD));
        $this->assertCount(1, $this->openSessionsOf($person), 'The browser is signed in, and the change of address ended none of it.');
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $link)), 'The link works once.');
    }

    public function test_of_two_records_with_one_address_the_second_to_claim_is_refused_without_learning_why_and_gives_its_own(): void
    {
        $first = $this->people->person();
        $address = $this->onFile($first);
        $second = $this->app->make(PersonRecords::class)->create(new NewPerson(name: 'Second Sample '.Str::random(6), email: $address));
        $messages = $this->app->make(LinkMessages::class);
        $firstLink = self::linkPath($messages->sendClaim($first, $address)->address);
        $secondIssued = $messages->sendClaim($second, $address);
        $this->assertCount(2, $this->notifier->to(SignInPagesNotices::CLAIM_LINK, $address), 'Each is sent the link.');

        $this->browse('GET', $firstLink);
        $this->browse('POST', '/signIn/claim', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);
        $this->cookie = null;
        $this->browse('GET', self::linkPath($secondIssued->address));
        $refused = $this->browse('POST', '/signIn/claim', ['password' => 'the second sample password', 'passwordAgain' => 'the second sample password']);

        $this->assertSame('/signIn/claimAddress', $this->pathOf($refused));
        $this->follow($refused)->assertStatus(200)->assertSee('Give an address of your own')->assertDontSee($first->name)->assertDontSee($address);
        $this->assertNull($this->app->make(SignInAddresses::class)->of($second));
        $this->assertFalse($this->app->make(Passwords::class)->has($second));
        $this->assertSame([], $this->openSessionsOf($second));
        $this->assertNull($secondIssued->link->refresh()->used_at, 'Nothing was changed, and the link still works.');

        $own = 'own-'.Str::lower(Str::random(10)).'@example.org';
        $this->assertSame('/signIn/claimLinkSent', $this->pathOf($this->browse('POST', '/signIn/claimAddress', ['address' => $own])));
        $this->workQueue();
        $ownLink = $this->linkSentTo(SignInPagesNotices::CLAIM_LINK, $own);
        $this->cookie = null;
        $this->browse('GET', $ownLink);
        $this->assertSame('/signIn/claimed', $this->pathOf($this->browse('POST', '/signIn/claim', ['password' => 'the second sample password', 'passwordAgain' => 'the second sample password'])));
        $this->assertSame($own, $this->addressOf($second));
        $this->assertSame($address, $this->addressOf($first));
    }

    public function test_an_own_address_another_person_signs_in_with_is_answered_the_same_and_sent_nothing(): void
    {
        $person = $this->people->person();
        $taken = $this->addressOf($this->people->withSignIn());
        $issued = $this->app->make(LinkMessages::class)->sendClaim($person, $this->onFile($person));
        $this->browse('GET', self::linkPath($issued->address));
        $free = 'free-'.Str::lower(Str::random(10)).'@example.org';
        $answers = [];
        foreach ([$taken, $free] as $address) {
            $answer = $this->browse('POST', '/signIn/claimAddress', ['address' => $address]);
            $answers[] = [$answer->getStatusCode(), $this->pathOf($answer)];
        }
        $this->workQueue();

        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::CLAIM_LINK, $taken));
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::CLAIM_LINK, $free));
    }

    public function test_a_claims_link_does_nothing_for_a_person_who_signs_in_already_or_on_another_types_page(): void
    {
        $person = $this->people->person();
        $issued = $this->app->make(LinkMessages::class)->sendClaim($person, $this->onFile($person));
        $this->browse('GET', self::linkPath($issued->address));

        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD])));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/emailedLink')));
        $this->app->make(SignInAddresses::class)->changeOwn($person, 'given-'.Str::lower(Str::random(8)).'@example.org');
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', '/signIn/claim')));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/claim', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD])));

        $this->assertFalse($this->app->make(Passwords::class)->has($person));
        $this->assertSame([], $this->openSessionsOf($person));
    }

    public function test_a_claims_link_lives_its_own_setting(): void
    {
        $person = $this->people->person();
        $this->settings->set(SignInPagesSettings::CLAIM_LINK_SECONDS, 7200);
        $issued = $this->app->make(LinkMessages::class)->sendClaim($person, $this->onFile($person));

        $this->assertSame(7200, (int) round($issued->link->created_at->diffInSeconds($issued->link->expires_at)));
        $this->assertSame('1', $this->notifier->sent[0]['target']->parameters['days']);
    }

    public function test_a_claimed_record_that_holds_a_role_is_told_and_one_that_holds_nothing_is_not(): void
    {
        $admin = $this->people->person();
        $this->app->make(SystemAdmins::class)->make($admin);
        $member = $this->people->person();
        foreach ([$admin, $member] as $person) {
            $this->cookie = null;
            $issued = $this->app->make(LinkMessages::class)->sendClaim($person, $this->onFile($person));
            $this->browse('GET', self::linkPath($issued->address));
            $this->browse('POST', '/signIn/claim', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);
        }
        $this->workQueue();

        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === ClaimNotices::CLAIMED));
        $this->assertCount(1, $told);
        $this->assertSame($admin->id, $told[0]['target']->recipient->person?->id);
        $this->assertNull($told[0]['target']->recipient->email, 'It goes to the person, on every channel they have.');
        $this->assertSame($this->addressOf($admin), $told[0]['target']->parameters['address']);
    }

    public function test_a_role_holder_who_claims_is_led_to_set_up_a_second_factor_first(): void
    {
        $admin = $this->people->person();
        $this->app->make(SystemAdmins::class)->make($admin);
        $issued = $this->app->make(LinkMessages::class)->sendClaim($admin, $this->onFile($admin));
        $this->browse('GET', self::linkPath($issued->address));

        $claimed = $this->browse('POST', '/signIn/claim', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);

        $this->assertStringStartsWith('/signIn/security/secondFactor', $this->pathOf($claimed));
    }

    public function test_from_the_claim_on_the_import_is_not_in_charge_of_the_persons_details(): void
    {
        $person = $this->people->person();
        DB::transaction(static function () use ($person): void {
            $plugin = new PluginRecord(['name' => 'Source'.Str::random(8), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $plugin->save();
            (new ImportLink(['plugin_id' => $plugin->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.Str::random(8), 'person_id' => $person->id]))->save();
        });
        $charge = $this->app->make(ContactDetailsCharge::class);
        $this->assertTrue($charge->isInChargeElsewhere($person));

        $issued = $this->app->make(LinkMessages::class)->sendClaim($person, $this->onFile($person));
        $this->browse('GET', self::linkPath($issued->address));
        $this->browse('POST', '/signIn/claim', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);

        $this->assertFalse($charge->isInChargeElsewhere($this->storedPerson($person)), 'The person is in charge of their own details now (MIG-25).');
    }

    public function test_a_set_up_link_goes_to_the_sign_in_address_and_one_asked_in_a_transaction_that_rolls_back_is_never_sent(): void
    {
        $person = $this->people->withSignIn();
        $setUps = $this->app->make(SetUpLinks::class);
        try {
            DB::transaction(static function () use ($setUps, $person): void {
                $setUps->send($person);

                throw new \RuntimeException('The change that asked for the link rolls back.');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, $this->waitingJobs());

        DB::transaction(static function () use ($setUps, $person): void {
            $setUps->send($person);
        });
        $this->assertSame(1, $this->waitingJobs(), 'The ask is a job, made with the change.');
        $this->assertSame([], $this->notifier->sent, 'Nothing is sent before the worker runs.');
        $this->workQueue();

        $link = $this->linkSentTo(SignInPagesNotices::SET_UP_LINK, $this->addressOf($person));
        $this->assertSame(LinkType::SetUp, (new SignInLink)->newQuery()->where('person_id', $person->id)->sole()->type);
        $this->follow($this->browse('GET', $link))->assertStatus(200)->assertSee('Set your password');
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/newPassword', ['password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD])));
    }

    /**
     * The address on file for a person's messages.
     *
     * @param  Person  $person  The person.
     */
    private function onFile(Person $person): string
    {
        $address = $this->app->make(PersonRecords::class)->email($person)?->value;
        $this->assertIsString($address);

        return $address;
    }

    /**
     * A person read again from the database.
     *
     * @param  Person  $person  The person as the test holds it.
     */
    private function storedPerson(Person $person): Person
    {
        return (new Person)->newQuery()->whereKey($person->id)->firstOrFail();
    }
}
