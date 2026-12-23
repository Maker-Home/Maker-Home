<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\HookName;
use App\Models\Notifications\Message;
use PHPUnit\Framework\Attributes\Group;

/**
 * The notice of a temporary password an admin set tells the person on every channel they have, and cannot be turned off
 * (SEC-69, NTF-9).
 *
 * The test marked slow is out of the default run: `mh test phpunit integration --group slow`.
 */
final class TemporaryPasswordNoticesTest extends NotificationsTestCase
{
    #[Group('slow')]
    public function test_the_person_is_told_on_every_channel_they_have(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->knownPerson();
        $account = $this->tieChat($person, $chat);

        $this->listen($this->hook(HookName::TemporaryPasswordSet, ['personId' => $person->public_id]));

        $this->assertSame([['email', 'sent'], ['chatDirectMessage', 'sent']], $this->channelStates($person));
        $this->assertCount(1, $this->outbox->to($account));
        $this->assertCount(1, $this->outbox->to($this->emailOf($person)));
        $this->assertSame(['security.temporaryPasswordSet', 'security.temporaryPasswordSet'], array_map(static fn (Message $message): string => (string) $message->notification_key, $this->messagesOf($person)));
    }
}
