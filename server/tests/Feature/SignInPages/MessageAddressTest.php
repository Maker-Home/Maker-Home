<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\HookName;
use App\Listeners\SignInPages\ConfirmTypedMessageAddress;
use App\Models\People\Person;
use App\Support\Hooks\HookAnnouncement;
use App\Support\People\DetailsChange;
use App\Support\People\NewPerson;
use App\Support\PublicIdGenerator;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * An address a person's messages go to, confirmed by a link sent to it (docs/design.md SEC-14, NTF-7,
 * R80): an address typed here is sent the link, which names nobody until it is confirmed, and its
 * press, in any browser, confirms it; a sign-in address, an address already confirmed, a change that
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
        $this->assertSame(['name' => 'there'], $entry?->typedParameters, 'An address nobody confirmed is not told the name.');
        $this->cookie = null;
        $this->assertSame('/signIn/confirmMessageAddress', $this->pathOf($this->browse('GET', $this->linkSentTo(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed))));
        $this->browse('GET', '/signIn/confirmMessageAddress')->assertStatus(200)->assertSee($typed);
        $this->assertSame('/signIn/messageAddressConfirmed', $this->pathOf($this->browse('POST', '/signIn/confirmMessageAddress')));
        $this->assertSame('/signIn/messageAddressConfirmed', $this->pathOf($this->browse('POST', '/signIn/confirmMessageAddress')), 'A second press says it is done.');

        $this->assertNotNull($this->app->make(PersonRecords::class)->email($person)?->confirmed_at);
        $this->announceEmailChanged($person);
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed), 'A confirmed address is sent no link again.');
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
        $this->assertNull($this->app->make(PersonRecords::class)->email($person)?->confirmed_at);
    }

    public function test_no_link_goes_where_the_email_did_not_change_or_to_a_sign_in_address(): void
    {
        $person = $this->people->withSignIn();
        $this->typedFor($person);

        $this->listener()->handle($this->hook(HookName::PersonUpdated, $person, ['phone']));
        $withSignIn = $this->people->withSignIn();
        DB::transaction(fn (): Person => $this->app->make(PersonRecords::class)->changeDetails($withSignIn, new DetailsChange(changesEmail: true, email: $this->addressOf($withSignIn))));
        $this->announceEmailChanged($withSignIn);

        $this->assertSame([], $this->notifier->sent);
    }

    public function test_an_address_the_import_brought_counts_as_confirmed_and_one_typed_does_not(): void
    {
        $people = $this->app->make(PersonRecords::class);
        $brought = DB::transaction(static fn (): Person => $people->create(new NewPerson('Brought In', email: 'brought-'.Str::lower(Str::random(10)).'@example.org', emailConfirmed: true)));
        $typed = DB::transaction(static fn (): Person => $people->create(new NewPerson('Typed In', email: 'typed-'.Str::lower(Str::random(10)).'@example.org')));

        $this->assertNotNull($people->email($brought)?->confirmed_at);
        $this->assertNull($people->email($typed)?->confirmed_at);
        DB::transaction(static fn (): Person => $people->changeDetails($brought, new DetailsChange(changesEmail: true, email: 'moved-'.Str::lower(Str::random(10)).'@example.org', emailConfirmed: true)));
        $this->assertNotNull($people->email($brought)->confirmed_at, 'A new address the import brought is confirmed too.');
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
        DB::transaction(fn (): Person => $this->app->make(PersonRecords::class)->changeDetails($person, new DetailsChange(changesEmail: true, email: $typed)));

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
