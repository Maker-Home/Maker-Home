<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\HookName;
use App\Listeners\SignInPages\ConfirmTypedMessageAddress;
use App\Models\People\Person;
use App\Support\Hooks\HookAnnouncement;
use App\Support\People\NewPerson;
use App\Support\People\UpdateDetailsRequest;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\FirstParty\OnlyFrontends;

/**
 * An address a person's messages go to, confirmed by a link sent to it (docs/design.md SEC-14, NTF-7,
 * R80, R242): an address typed here is sent the link, which names nobody, and the page it opens says
 * what pressing does and names nobody; its press, in any browser, confirms it, but for an address
 * another person signs in with, which is confirmed for nobody and answered the same; a sign-in address, an address already confirmed, a change that
 * left the email alone and an address the import brought are sent none; an address changed after its
 * link went is not confirmed by it.
 */
final class MessageAddressTest extends SignInPagesTestCase
{
    public function test_an_address_typed_here_is_sent_a_link_that_confirms_it_in_any_browser(): void
    {
        $person = $this->people->withSignIn();
        $typed = $this->typedFor($person);

        $this->announceEmailChanged($person);

        $sent = $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed);
        $this->assertCount(1, $sent);
        $entry = collect(SignInPagesNotices::entries())->firstWhere('key', SignInPagesNotices::MESSAGE_ADDRESS_LINK);
        $this->assertNotNull($entry);
        $this->assertStringNotContainsString('{name}', $entry->defaults[0]->body, 'The message names nobody: the address may be somebody else\'s.');
        $this->assertArrayNotHasKey('name', $sent[0]->parameters);
        $this->cookie = null;
        $this->assertSame('/signIn/confirmMessageAddress', $this->pathOf($this->browse('GET', $this->linkSentTo(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed))));
        $this->browse('GET', '/signIn/confirmMessageAddress')->assertStatus(200)->assertSee($typed)
            ->assertSee('as the address for notifications about a member')->assertSee('those notifications will be sent to this address')->assertDontSee($person->display_name);
        $this->assertSame('/signIn/messageAddressConfirmed', $this->pathOf($this->browse('POST', '/signIn/confirmMessageAddress')));
        $this->assertSame('/signIn/messageAddressConfirmed', $this->pathOf($this->browse('POST', '/signIn/confirmMessageAddress')), 'A second press says it is done.');

        $this->assertNotNull($this->app->make(PersonRepository::class)->getMessageEmail($person)?->confirmed_at);
        $this->announceEmailChanged($person);
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed), 'A confirmed address is sent no link again.');
    }

    public function test_an_address_another_person_came_to_sign_in_with_after_its_link_went_is_confirmed_for_nobody_and_answered_the_same(): void
    {
        $person = $this->people->withSignIn();
        $typed = $this->typedFor($person);
        $this->announceEmailChanged($person);
        $link = $this->linkSentTo(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed);
        $other = $this->people->withSignIn();
        DB::transaction(fn (): mixed => $this->app->make(SignInAddressRepository::class)->changeOwnAddress($other, $typed));

        $this->cookie = null;
        $this->browse('GET', $link);
        $this->assertSame('/signIn/messageAddressConfirmed', $this->pathOf($this->browse('POST', '/signIn/confirmMessageAddress')));
        $this->assertNull($this->app->make(PersonRepository::class)->getMessageEmail($person)?->confirmed_at, 'Nothing is confirmed for the typist.');
    }

    public function test_an_address_changed_after_its_link_went_is_not_confirmed_by_it(): void
    {
        $person = $this->people->withSignIn();
        $typed = $this->typedFor($person);
        $this->announceEmailChanged($person);
        $link = $this->linkSentTo(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed);
        $this->typedFor($person);

        $this->cookie = null;
        $this->browse('GET', $link);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/confirmMessageAddress')));
        $this->assertNull($this->app->make(PersonRepository::class)->getMessageEmail($person)?->confirmed_at);
    }

    public function test_no_link_goes_where_the_email_did_not_change_or_to_a_sign_in_address(): void
    {
        $person = $this->people->withSignIn();
        $this->typedFor($person);

        $this->listener()->handle($this->hook(HookName::PersonUpdated, $person, ['phone']));
        $withSignIn = $this->people->withSignIn();
        DB::transaction(fn (): Person|Refusal => $this->app->make(PersonRepository::class)->updateDetails($withSignIn, new UpdateDetailsRequest(changesEmail: true, email: $this->addressOf($withSignIn))));
        $this->announceEmailChanged($withSignIn);

        $this->assertSame([], $this->notifier->sent);
    }

    public function test_an_address_the_import_brought_counts_as_confirmed_and_one_typed_does_not(): void
    {
        $people = $this->app->make(PersonRepository::class);
        $brought = DB::transaction(static fn (): Person => $people->create(new NewPerson('Brought In', email: 'brought-'.Str::lower(Str::random(10)).'@example.org', emailConfirmed: true)));
        $typed = DB::transaction(static fn (): Person => $people->create(new NewPerson('Typed In', email: 'typed-'.Str::lower(Str::random(10)).'@example.org')));

        $this->assertNotNull($people->getEmail($brought)?->confirmed_at);
        $this->assertNull($people->getEmail($typed)?->confirmed_at);
        DB::transaction(static fn (): Person|Refusal => $people->updateDetails($brought, new UpdateDetailsRequest(changesEmail: true, email: 'moved-'.Str::lower(Str::random(10)).'@example.org', emailConfirmed: true)));
        $this->assertNotNull($people->getEmail($brought)->confirmed_at, 'A new address the import brought is confirmed too.');
    }

    public function test_an_address_typed_here_that_the_import_then_brings_is_confirmed_with_nothing_announced(): void
    {
        $people = $this->app->make(PersonRepository::class);
        $person = $this->people->withSignIn();
        $typed = $this->typedFor($person);
        $this->assertNull($people->getMessageEmail($person)?->confirmed_at);
        $announced = count($this->hooks->announced);

        DB::transaction(static fn (): Person|Refusal => $people->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: $typed, emailConfirmed: true)));

        $this->assertNotNull($people->getMessageEmail($person)?->confirmed_at, 'The source vouches for the address it gives.');
        $this->assertSame($announced, count($this->hooks->announced), 'An address that did not change announces nothing.');
    }

    public function test_the_link_lands_on_the_frontend_on_file_and_on_the_servers_page_while_none_is(): void
    {
        foreach ([true, false] as $registered) {
            $person = $this->people->withSignIn();
            $origin = null;

            $link = $this->app->make(OnlyFrontends::class)->among(function () use ($registered, &$origin): void {
                $origin = $registered ? $this->app->make(MarkedFrontends::class)->make()->origin : null;
            }, function () use ($person): string {
                $typed = $this->typedFor($person);
                $this->announceEmailChanged($person);

                return $this->sentLink(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed);
            });

            $this->assertLandsOn($origin, $link);
        }
    }

    /**
     * Give a person an address for messages, as typed here, unconfirmed.
     *
     * @param  Person  $person  The person.
     * @return string The address.
     */
    private function typedFor(Person $person): string
    {
        $typed = 'typed-'.Str::lower(Str::random(10)).'@example.org';
        DB::transaction(fn (): Person|Refusal => $this->app->make(PersonRepository::class)->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: $typed)));

        return $typed;
    }

    /**
     * Run the listener on the hook that says the person's email changed.
     *
     * @param  Person  $person  The person.
     */
    private function announceEmailChanged(Person $person): void
    {
        $this->listener()->handle($this->hook(HookName::PersonUpdated, $person, ['email']));
    }

    /**
     * The listener.
     */
    private function listener(): ConfirmTypedMessageAddress
    {
        return $this->app->make(ConfirmTypedMessageAddress::class);
    }

    /**
     * A hook about a person.
     *
     * @param  HookName  $name  The hook.
     * @param  Person  $person  The person.
     * @param  list<string>  $changed  The fields that changed.
     */
    private function hook(HookName $name, Person $person, array $changed): HookAnnouncement
    {
        return new HookAnnouncement($this->app->make(PublicIdGenerator::class)->next(), $name, HookAnnouncement::VERSION, new \DateTimeImmutable, ['personId' => $person->public_id], $changed, [], null, null, null);
    }
}
