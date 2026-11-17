<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;

/**
 * Listing a person's messages (docs/design.md MSG-8, NTF-8, SEC-10, PRM-15): every message to them with
 * its notification, channel, state and when it was sent, the newest first, and never a body; their own
 * with a personal token too, another person's only through what the permission function gives, and
 * otherwise answered exactly as a person who does not exist.
 */
final class PersonMessagesTest extends NotificationsTestCase
{
    /** The fields of a message, in their order. */
    private const array FIELDS = ['id', 'notificationKey', 'channel', 'sentAt', 'state', 'test', 'blast'];

    public function test_a_person_reads_their_own_messages_newest_first_and_paged(): void
    {
        $this->transport();
        [$person, $own] = $this->signedIn([Permission::MessagesRecordView], TokenScope::PersonalToken);
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->listen($this->hook(HookName::RoleGranted, ['personId' => $person->public_id]));
        [$older, $newer] = $this->messagesOf($person);

        $first = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/messages?limit=1', headers: $own);

        $first->assertStatus(200);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'), 'A person\'s messages are never stored along the way.');
        $this->assertSame(self::FIELDS, array_keys((array) $first->json('items.0')));
        $first->assertJsonPath('items.0.id', $newer->public_id)->assertJsonPath('items.0.notificationKey', 'security.roleGiven')
            ->assertJsonPath('items.0.channel', 'email')->assertJsonPath('items.0.state', 'sent')->assertJsonPath('items.0.test', false)->assertJsonPath('items.0.blast', null);
        $this->assertNotNull($first->json('items.0.sentAt'));
        $second = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/messages?limit=1&cursor='.$first->json('nextCursor'), headers: $own);
        $second->assertJsonPath('items.0.id', $older->public_id)->assertJsonPath('nextCursor', null);
        $this->assertStringNotContainsString('Hello', (string) $first->getContent(), 'No body is kept, so none is answered.');
    }

    public function test_another_persons_messages_are_not_found_unless_the_permission_function_reaches_them(): void
    {
        $this->transport();
        $subject = $this->people->person();
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $subject->public_id]));
        [$stranger, $asStranger] = $this->signedIn([Permission::MessagesRecordView]);
        [$admin, $asAdmin] = $this->signedIn([Permission::MessagesRecordView]);
        $this->permissions->reach($admin->publicId(), $subject->public_id);

        $notTheirs = $this->callOperation('GET', '/api/v1/people/'.$subject->public_id.'/messages', headers: $asStranger);
        $missing = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/messages', headers: $asStranger);

        $notTheirs->assertStatus(404);
        $missing->assertStatus(404);
        $this->assertSame($missing->json('error'), $notTheirs->json('error'));
        $this->callOperation('GET', '/api/v1/people/'.$subject->public_id.'/messages', headers: $asAdmin)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->assertNotSame($stranger->id, $subject->id);
    }

    public function test_listing_refuses_what_its_declarations_refuse(): void
    {
        [$person, $plain] = $this->signedIn();
        [, $as] = $this->signedIn([Permission::MessagesRecordView], person: $person);
        $path = '/api/v1/people/'.$person->public_id.'/messages';

        $this->callOperation('GET', $path)->assertStatus(401);
        $this->callOperation('GET', $path, headers: $plain)->assertStatus(200);
        $this->callOperation('GET', $path.'?state=sent', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
        $this->callOperation('GET', $path.'?cursor=madeUp', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', $path.'?limit=201', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['limit']]]);
    }
}
