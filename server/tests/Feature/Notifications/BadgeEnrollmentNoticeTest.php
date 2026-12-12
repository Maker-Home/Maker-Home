<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Badges\PhoneKey;

/**
 * The notice of a phone set up for the badge (docs/design.md ACC-26, NTF-9): a phone enrolled through the
 * API announces its hook, and the notifications part's own listener, given that hook, tells the person of
 * a new phone, and tells nothing of one that replaces the same device's earlier enrollment.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class BadgeEnrollmentNoticeTest extends NotificationsTestCase
{
    /** A device id as a client names it. */
    private const string DEVICE = 'q7Lm2Xc9Rt4Vb8Nk3Hs6Wd';

    #[Group('slow')]
    public function test_a_new_phone_is_told_and_a_replacement_of_the_same_device_is_not(): void
    {
        $this->transport();
        [$person, $headers] = $this->signedIn([Permission::AccessBadgeEnrollmentMineCreate], person: $this->knownPerson());

        $entry = $this->app->make(NotificationCatalogue::class)->find('security.badgeEnrollmentCreated');
        $this->assertInstanceOf(NotificationEntry::class, $entry);

        $first = $this->enrollAndListen($person, $headers);
        $this->assertSame(['security.badgeEnrollmentCreated'], $this->keysOf($person));

        // A day on, so a second notice would be no repeat of the first and would be sent.
        $this->travelTo(now()->addDay());
        $replacement = $this->enrollAndListen($person, $headers);
        $this->assertSame(['security.badgeEnrollmentCreated'], $this->keysOf($person), 'A replacement is not told of.');
        $this->assertCount(1, $this->outbox->to($this->emailOf($person)));
        $this->assertTrue($entry->isFor($first->details, $first->ids));
        $this->assertFalse($entry->isFor($replacement->details, $replacement->ids));
    }

    /**
     * Enroll a phone for the person under the one device id, through the API, and run the listener on the
     * hook it announced.
     *
     * @param  Person  $person  Whose phone it is.
     * @param  array<string, string>  $headers  The header that names them.
     * @return HookAnnouncement The hook, as the listener was given it.
     */
    private function enrollAndListen(Person $person, array $headers): HookAnnouncement
    {
        $before = count($this->hooks->announced);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/badgeEnrollments', ['publicKey' => PhoneKey::make()->publicKey(), 'deviceId' => self::DEVICE], $headers)->assertStatus(201);
        $announced = array_values(array_filter(array_slice($this->hooks->announced, $before), static fn (array $hook): bool => $hook[0] === HookName::BadgeEnrollmentCreated));
        $this->assertCount(1, $announced);
        $hook = $this->hook(HookName::BadgeEnrollmentCreated, $announced[0][1]);
        $this->listen($hook);

        return $hook;
    }

    /**
     * The keys of the notices recorded for a person.
     *
     * @param  Person  $person  The person.
     * @return list<string>
     */
    private function keysOf(Person $person): array
    {
        return array_map(static fn (Message $message): string => (string) $message->notification_key, $this->messagesOf($person));
    }
}
