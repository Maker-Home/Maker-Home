<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\DoNotSend;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\HookName;
use App\Enums\People\NotWorkingReason;
use App\Enums\SignInPages\LinkType;
use App\Models\SignInPages\SignInLink;
use App\Services\Notifications\DoNotSendList;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInLinks;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * What the do-not-send list stops and how an address leaves it, and the limits on what one address is
 * sent (docs/design.md MSG-6, NTF-7, NTF-9, SEC-14, R79, R80): an address listed for a complaint still
 * gets the notices that go everywhere and one listed for failing gets none; a link a person asks for on
 * the sign-in pages goes to a listed address, and using it takes the address off the list; an address
 * nobody confirmed is sent a set number of messages a day whatever the notice, and none of what a person
 * typed; and a message alike to one the same address had today is not sent again.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class DoNotSendAndCapsTest extends NotificationsTestCase
{
    #[Group('slow')]
    public function test_an_address_listed_for_a_complaint_still_gets_a_notice_that_goes_everywhere_and_no_other(): void
    {
        $this->transport();
        $person = $this->knownPerson();
        $this->listed($this->emailOf($person), NotWorkingReason::Complained);

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->assertSame([], $this->messagesOf($person), 'A notice that does not go everywhere is stopped.');
        $this->listen($this->hook(HookName::SecondFactorReset, ['personId' => $person->public_id]));

        $this->assertSame([['email', 'sent']], $this->channelStates($person), 'A reset second factor goes everywhere, a complaint notwithstanding.');
    }

    public function test_an_address_listed_for_failing_gets_not_even_a_notice_that_goes_everywhere(): void
    {
        $this->transport();
        $person = $this->knownPerson();
        $this->listed($this->emailOf($person), NotWorkingReason::Bounced);

        $this->listen($this->hook(HookName::SecondFactorReset, ['personId' => $person->public_id]));

        $this->assertSame([], $this->messagesOf($person));
    }

    public function test_a_link_asked_for_goes_to_a_listed_address_and_using_it_takes_the_address_off_the_list(): void
    {
        $this->transport();
        $person = $this->people->withSignIn();
        $signIn = (string) $this->app->make(SignInAddresses::class)->of($person)?->value;
        $this->listed($signIn, NotWorkingReason::Bounced);

        $this->asJob(function () use ($person): void {
            $this->app->make(LinkMessages::class)->sendToSignInAddress($person, LinkType::SignIn);
        });
        $this->assertCount(1, $this->outbox->to($signIn), 'The link the person asked for is sent though the address is listed.');
        $this->assertSame(NotWorkingReason::Bounced, $this->app->make(DoNotSend::class)->reasonFor($signIn), 'Sending it lifts nothing.');

        $link = (new SignInLink)->newQuery()->where('person_id', $person->id)->orderByDesc('id')->firstOrFail();
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(SignInLinks::class)->claim($link)));

        $this->assertNull($this->app->make(DoNotSend::class)->reasonFor($signIn), 'Using the link takes the address off the list.');
        $this->assertGreaterThan(0, DB::table('audit_entries')->where('record_type', 'doNotSendAddress')->where('action', 'deleted')->count(), 'The listing ended through the audit path.');
    }

    #[Group('slow')]
    public function test_an_address_nobody_confirmed_is_sent_a_set_number_a_day_and_a_known_one_is_not_capped(): void
    {
        $this->transport();
        $this->settings->set(NotificationSettings::UNCONFIRMED_PER_DAY, 2);
        $unconfirmed = $this->people->person();
        $known = $this->knownPerson();

        foreach ([HookName::PasswordChanged, HookName::SignInNewDevice, HookName::SecondFactorReset] as $hook) {
            $this->listen($this->hook($hook, ['personId' => $unconfirmed->public_id]));
            $this->listen($this->hook($hook, ['personId' => $known->public_id]));
        }

        $this->assertCount(2, $this->outbox->to($this->emailOf($unconfirmed)), 'The cap holds whatever the notice, one that goes everywhere included.');
        $this->assertCount(3, $this->outbox->to($this->emailOf($known)), 'A known address is not capped on notices that cannot be switched off.');
        $this->travelTo(now()->addDay());
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $unconfirmed->public_id]));
        $this->assertCount(3, $this->outbox->to($this->emailOf($unconfirmed)), 'A new day has a new cap.');
    }

    public function test_the_last_message_under_the_cap_that_had_to_wait_is_sent_on_its_retry(): void
    {
        $this->transport();
        $this->settings->set(NotificationSettings::UNCONFIRMED_PER_DAY, 1);
        $unconfirmed = $this->people->person();
        $this->outbox->unavailable[$this->emailOf($unconfirmed)] = 1;
        $hook = $this->hook(HookName::PasswordChanged, ['personId' => $unconfirmed->public_id]);

        try {
            $this->listen($hook);
            $this->fail('The job is to be tried again.');
        } catch (MessageNotYetSent) {
        }
        $this->listen($hook);

        $this->assertCount(1, $this->outbox->to($this->emailOf($unconfirmed)), 'The message the cap let through is not counted against itself on its retry.');
        $this->listen($this->hook(HookName::SignInNewDevice, ['personId' => $unconfirmed->public_id]));
        $this->assertCount(1, $this->outbox->to($this->emailOf($unconfirmed)), 'The cap still holds for a new message.');
    }

    public function test_an_address_nobody_confirmed_is_sent_nothing_a_person_typed_and_its_record_keeps_the_same(): void
    {
        $this->transport();
        $person = $this->people->person(name: 'Sample <Typed> Name');

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $carried = $this->outbox->to($this->emailOf($person))[0];
        $this->assertStringStartsWith('Hello there.', $carried->text);
        $this->assertStringNotContainsString('Typed', $carried->text.$carried->html.$carried->subject);
        $this->assertSame('there', $this->messagesOf($person)[0]->parameterValues()['name']);
    }

    public function test_a_message_alike_to_one_the_address_had_today_is_not_sent_again(): void
    {
        $this->freezeTime();
        $this->transport();
        $person = $this->knownPerson();

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->assertCount(1, $this->outbox->to($this->emailOf($person)), 'Two hooks saying the same thing in the same minute send one message.');
        $this->assertTrue($this->log->has('info', 'A repeat of a message sent today is not sent'));

        $this->travelTo(now()->addMinutes(5));
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->assertCount(2, $this->outbox->to($this->emailOf($person)), 'Another time is another message.');
    }

    /**
     * Put an address on the do-not-send list, as a delivery report does.
     *
     * @param  string  $address  The address.
     * @param  NotWorkingReason  $reason  Why.
     */
    private function listed(string $address, NotWorkingReason $reason): void
    {
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(DoNotSendList::class)->add($address, $reason, null)));
    }
}
