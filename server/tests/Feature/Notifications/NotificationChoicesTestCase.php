<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\NotificationReason;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRepository;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\NotificationTextConsentPlace;
use App\Enums\Notifications\TextNotice;
use App\Enums\Notifications\Timing;
use App\Http\Requests\Messages\ChangePersonNotificationPreferenceRequest;
use App\Http\Requests\TextConsents\GiveTextConsentRequest;
use App\Models\Notifications\TextConsent;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Notifications\TextConsentRepository;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\People\UpdateDetailsRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * The base of the tests of what people choose about notifications (docs/design.md NTF-3, NTF-4, MSG-9):
 * the notifications part's base, with the clock at noon of today in the organization's time zone, inside
 * the decent hours of texts; a person's phone confirmed as theirs; a consent given as the person gives
 * it; and a notification declared under the key of the one D94 notice phase 2 sends by text.
 *
 * No part confirms a phone number yet, so a phone is confirmed here by its record's own audited save,
 * as the part that confirms numbers will.
 */
abstract class NotificationChoicesTestCase extends NotificationsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        $this->travelTo(CarbonImmutable::now('UTC')->setTime(12, 0));
        parent::setUp();
    }

    /**
     * Call an operation, as the part's base does, and forget the form requests of these operations too.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([ChangePersonNotificationPreferenceRequest::class, GiveTextConsentRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Give a person a number for messages and confirm it as theirs.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $number  The number as written; a made-up one when null.
     * @param  bool  $confirmed  Whether it is confirmed.
     * @return string The number as written.
     */
    protected function phone(Person $person, ?string $number = null, bool $confirmed = true): string
    {
        $number ??= sprintf('+1 555 %03d %04d', random_int(100, 999), random_int(0, 9999));
        $this->app->make(PersonRepository::class)->updateDetails($person, new UpdateDetailsRequest(changesPhone: true, phone: $number));
        if ($confirmed) {
            $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static function () use ($person): bool {
                $point = (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('type', 'phone')->where('for_messages', true)->firstOrFail();
                $point->confirmed_at = CarbonImmutable::now()->utc();
                $point->save();

                return true;
            }));
        }

        return $number;
    }

    /**
     * A person's consent to texts at their number, given as they give it in the portal.
     *
     * @param  Person  $person  The person.
     * @param  string  $number  The number as written.
     */
    protected function consent(Person $person, string $number): TextConsent
    {
        $book = $this->app->make(TextConsentRepository::class);
        $consent = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(static fn (): mixed => $book->give($person, $number, $book->wordingVersion(), NotificationTextConsentPlace::Portal)));
        $this->assertInstanceOf(TextConsent::class, $consent);

        return $consent;
    }

    /**
     * Declare a notice D94 lets go by text, as the part that sends it would: by email, a direct chat
     * message or a text, never switched off. It takes the key of the notice of a waitlist place, which the
     * registrations part declares: for this test the entry declared here stands in the catalogue in its
     * place, so what is sent is this one.
     *
     * @param  list<Channel>  $channels  Its channels, in their order.
     * @param  ?class-string<NotificationReason>  $reason  Its reason check.
     * @param  string  $key  Its key; a D94 notice's unless a test names another.
     */
    protected function declareTextNotice(array $channels = [Channel::Email, Channel::ChatDirectMessage, Channel::Text], ?string $reason = null, string $key = TextNotice::WaitlistPlace->value): NotificationEntry
    {
        $entry = new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Payer,
            group: NotificationGroup::MembershipAndAccount,
            channels: $channels,
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('A payment of yours', 'Hello {name}. A payment did not go through.'), Wording::short('Hello {name}. A payment did not go through.')],
            samples: ['name' => 'Sample Person'],
            reason: $reason,
        );
        $catalogue = $this->app->make(NotificationCatalogue::class);
        if ($catalogue->find($key) === null) {
            $catalogue->declare($entry);

            return $entry;
        }
        $entries = new \ReflectionProperty(NotificationCatalogue::class, 'entries');
        $declared = $entries->getValue($catalogue);
        $this->assertIsArray($declared);
        $declared[$key] = $entry;
        $entries->setValue($catalogue, $declared);

        return $entry;
    }

    /**
     * Send a notification to a person, in a worker as the system, outside any transaction.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Person  $person  The person.
     * @param  ?string  $origin  What caused it; a new one when null.
     */
    protected function sendTo(NotificationEntry $entry, Person $person, ?string $origin = null): void
    {
        $origin ??= $this->ids->next()->value;
        $this->asJob(function () use ($entry, $person, $origin): void {
            $this->app->make(Notifier::class)->send($entry->key, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name]), $origin);
        });
    }

    /**
     * What the transports carried, as the channel each went on and where it went.
     *
     * @return list<array{0: string, 1: string}>
     */
    protected function carried(): array
    {
        return array_map(static fn (array $carried): array => [$carried['message']->channel->value, (string) ($carried['message']->to->address ?? $carried['message']->to->destination)], $this->outbox->carried);
    }
}
