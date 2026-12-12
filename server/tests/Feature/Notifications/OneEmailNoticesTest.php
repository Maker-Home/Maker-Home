<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\People\SignInAddressResult;
use App\Models\Notifications\Message;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInAddressRequests;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;

/**
 * Where a person's messages go when they have one email address, and when they add a second
 * (docs/design.md MEM-21, NTF-9, SEC-14): the old address of a change hears of it, and of its undo,
 * whatever it was sent that day; a typed second address of a person who signs in is sent its confirming
 * link and nothing else until that link is pressed, while their messages go to the sign-in address; once
 * pressed it takes their messages, and a security notice goes to both; a person with no sign-in address
 * is still written at an address nobody confirmed, under the day's cap.
 */
final class OneEmailNoticesTest extends NotificationsTestCase
{
    public function test_with_the_cap_spent_at_the_old_address_the_notice_of_an_own_change_and_the_undo_link_arrive_there(): void
    {
        $this->transport();
        $this->settings->set(NotificationSettings::UNCONFIRMED_PER_DAY, 1);
        $person = $this->knownPerson();
        $old = $this->emailOf($person);
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->assertCount(1, $this->outbox->to($old), 'The day\'s cap is spent at the old address.');
        $new = 'moved-'.bin2hex(random_bytes(4)).'@example.org';

        $this->assertSame(SignInAddressResult::Changed, $this->app->make(SignInAddressRepository::class)->changeOwnAddress($person, $new));
        $this->listen($this->lastHook(HookName::SignInAddressChanged));
        $change = $this->app->make(SignInAddressRepository::class)->findLatestChange($person);
        $this->asJob(function () use ($change): void {
            $this->app->make(SignInAddressRequests::class)->sendUndo((string) $change?->public_id, null);
        });

        $this->assertSame([], (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('value', $old)->pluck('id')->all(), 'The old point is gone.');
        $this->assertSame(['security.passwordChanged', 'security.signInAddressChanged', SignInPagesNotices::UNDO_LINK], $this->keysSentTo($old));
    }

    public function test_with_the_cap_spent_the_notice_of_an_admins_change_arrives_at_the_old_address(): void
    {
        $this->transport();
        $this->settings->set(NotificationSettings::UNCONFIRMED_PER_DAY, 1);
        $person = $this->knownPerson();
        $old = $this->emailOf($person);
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $new = 'given-'.bin2hex(random_bytes(4)).'@example.org';
        $signIns = $this->app->make(SignInAddressRepository::class);
        $check = $signIns->recordIdCheck($person, 'Passport', ActedBy::person($this->people->person()), $new, false);
        $this->assertInstanceOf(SignInAddressCheck::class, $check);

        $this->assertSame(SignInAddressResult::Changed, $signIns->changeAddressForAnother($person, $new, $check));
        $this->listen($this->lastHook(HookName::SignInAddressChanged));

        $this->assertSame(['security.passwordChanged', 'security.signInAddressChanged'], $this->keysSentTo($old));
        $this->assertSame($new, $this->emailOf($person), 'The messages moved with the address.');
    }

    public function test_a_typed_second_address_is_sent_its_link_and_nothing_else_while_notices_go_to_the_sign_in_address(): void
    {
        $this->transport();
        $person = $this->knownPerson();
        $signIn = $this->emailOf($person);
        $second = $this->typedSecond($person);

        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $person->public_id], ['email']));
        $this->asJob(function () use ($person): void {
            $this->app->make(LinkMessages::class)->sendMessageAddressWhileUnconfirmed($person, 'ask-'.bin2hex(random_bytes(4)), null);
        });
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->sendOrdinary($person);

        $this->assertSame([SignInPagesNotices::MESSAGE_ADDRESS_LINK], $this->keysSentTo($second));
        $this->assertCount(3, $this->keysSentTo($signIn), 'The change, the security notice and the ordinary one go to the sign-in address.');
    }

    public function test_once_its_link_is_pressed_the_second_address_takes_the_messages_and_a_security_notice_goes_to_both(): void
    {
        $this->transport();
        $person = $this->knownPerson();
        $signIn = $this->emailOf($person);
        $second = $this->typedSecond($person);
        $this->assertTrue($this->app->make(PersonRepository::class)->confirmEmail($person, $second));

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->sendOrdinary($person);

        $this->assertCount(2, $this->keysSentTo($second));
        $this->assertSame(['security.passwordChanged'], $this->keysSentTo($signIn));
    }

    public function test_a_person_with_no_sign_in_is_written_at_an_address_nobody_confirmed_under_the_cap(): void
    {
        $this->transport();
        $this->settings->set(NotificationSettings::UNCONFIRMED_PER_DAY, 1);
        $person = $this->people->person();

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->listen($this->hook(HookName::SignInNewDevice, ['personId' => $person->public_id]));

        $this->assertSame(['security.passwordChanged'], $this->keysSentTo($this->emailOf($person)));
    }

    /**
     * Give a person a second address for messages, as typed.
     *
     * @param  Person  $person  The person.
     */
    private function typedSecond(Person $person): string
    {
        $second = 'second-'.bin2hex(random_bytes(4)).'@example.org';
        DB::transaction(fn (): Person|Refusal => $this->app->make(PersonRepository::class)->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: $second)));

        return $second;
    }

    /**
     * Send the person a notice of the test's own that goes by their choice.
     *
     * @param  Person  $person  The person.
     */
    private function sendOrdinary(Person $person): void
    {
        $entry = $this->declareNotification();
        $this->asJob(function () use ($entry, $person): void {
            $this->app->make(Notifier::class)->send($entry->key, new NotificationTarget(Recipient::person($person), ['name' => 'x', 'link' => 'https://example.org/sample']), $this->ids->next()->value);
        });
    }

    /**
     * The notifications sent to an address, oldest first.
     *
     * @param  string  $address  The address.
     * @return list<string>
     */
    private function keysSentTo(string $address): array
    {
        $this->assertCount(count((new Message)->newQuery()->whereRaw('lower(address) = lower(?)', [$address])->where('state', 'sent')->get()), $this->outbox->to($address));

        return array_values(array_map(static fn (mixed $key): string => (string) $key, (new Message)->newQuery()->whereRaw('lower(address) = lower(?)', [$address])->where('state', 'sent')->orderBy('id')->pluck('notification_key')->all()));
    }

    /**
     * The last announced hook of a name, as the fan-out hands it to a listener.
     *
     * @param  HookName  $name  The hook.
     */
    private function lastHook(HookName $name): HookAnnouncement
    {
        $about = null;
        $changed = [];
        foreach ($this->hooks->announced as [$hook, $payload, $fields]) {
            if ($hook === $name) {
                [$about, $changed] = [$payload, $fields];
            }
        }
        $this->assertIsArray($about, 'The hook was announced.');

        return $this->hook($name, $about, $changed);
    }
}
