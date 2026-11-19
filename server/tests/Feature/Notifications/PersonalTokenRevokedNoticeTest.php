<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\HookName;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use PHPUnit\Framework\Attributes\Group;

/**
 * The notice of a personal token revoked (docs/design.md API-18, NTF-9): the notifications part's own
 * listener, given the hook, tells the token's person when someone else revoked it, on the notice's usual
 * channels, saying whether an admin or an API key did, and tells nobody when the person revoked it
 * themselves.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class PersonalTokenRevokedNoticeTest extends NotificationsTestCase
{
    #[Group('slow')]
    public function test_the_person_is_told_when_another_revoked_their_token_and_not_when_they_did(): void
    {
        $this->transport();
        $byAdmin = $this->knownPerson();
        $byThemselves = $this->knownPerson();
        $byKey = $this->knownPerson();

        $this->listen($this->hook(HookName::PersonalTokenRevoked, ['personId' => $byAdmin->public_id, 'personalTokenId' => $this->unknownId()->value, 'byAnother' => true, 'byIntegrationKey' => false]));
        $this->listen($this->hook(HookName::PersonalTokenRevoked, ['personId' => $byThemselves->public_id, 'personalTokenId' => $this->unknownId()->value, 'byAnother' => false, 'byIntegrationKey' => false]));
        $this->listen($this->hook(HookName::PersonalTokenRevoked, ['personId' => $byKey->public_id, 'personalTokenId' => $this->unknownId()->value, 'byAnother' => true, 'byIntegrationKey' => true]));

        $this->assertSame(['security.personalTokenRevoked'], array_map(static fn (Message $message): string => (string) $message->notification_key, $this->messagesOf($byAdmin)));
        $this->assertSame([['email', 'sent']], $this->channelStates($byAdmin));
        $this->assertCount(1, $this->outbox->to($this->emailOf($byAdmin)));
        $this->assertSame([], $this->messagesOf($byThemselves));
        $this->assertSame(['security.personalTokenRevokedByKey'], array_map(static fn (Message $message): string => (string) $message->notification_key, $this->messagesOf($byKey)));
        $this->assertStringContainsString('revoked through an API key', $this->bodyOf($byKey));
        $this->assertStringContainsString('revoked by an admin', $this->bodyOf($byAdmin));
    }

    /**
     * The text of the one email sent to a person.
     *
     * @param  Person  $person  The person.
     */
    private function bodyOf(Person $person): string
    {
        $sent = $this->outbox->to($this->emailOf($person));
        $this->assertCount(1, $sent);

        return $sent[0]->text;
    }
}
