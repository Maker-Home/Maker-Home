<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\HookName;
use App\Models\Notifications\Message;
use PHPUnit\Framework\Attributes\Group;

/**
 * The notice of a temporary password an admin set (docs/design.md SEC-69, NTF-9): the notifications part's
 * own listener, given the hook, tells the person on every channel they have, and it cannot be turned off.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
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
