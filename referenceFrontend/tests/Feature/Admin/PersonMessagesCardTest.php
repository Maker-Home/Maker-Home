<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;

/**
 * The Messages card of a person's page (docs/design.md ADM-2, MSG-8, ADM-1): the list of the messages sent to the
 * person with its bar in place, its first ten from the person's read; each row names who it is from and opens the
 * message in the window; a filter is sent to the person's list and kept in the address, the page's other cards'
 * fields beside it; a caller not shown the messages is told so in their place.
 */
final class PersonMessagesCardTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    public function test_the_card_draws_its_bar_and_each_row_from_the_read_with_who_it_is_from_and_a_link_that_opens_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesMessageView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, self::given([
            self::message('MessageMessageMessag01', ['source' => 'admin', 'sender' => 'The admins', 'notificationKey' => 'person.messageFromAdmin', 'subject' => 'The admins wrote to you']),
            self::message('MessageMessageMessag02', ['source' => 'instructor', 'from' => ['id' => self::ME, 'etag' => '"r31bf57d709879d129fd52a9d829b0685"', 'name' => 'Sample Teacher'], 'notificationKey' => 'registration.messageFromInstructor', 'channel' => 'chatDirectMessage', 'subject' => null]),
        ])));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('data-testid="listBar"', false)->assertSeeInOrder(['Source', 'Channel', 'Status', 'When'], false);
        $page->assertSeeInOrder(['The admins', 'The admins wrote to you', 'Email', 'Sample Teacher', 'Message from an instructor', 'Chat message'], false);
        $page->assertSee('href="http://localhost/admin/messages/MessageMessageMessag01" data-mh-modal="" data-mh-page="" data-testid="openMessage"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/messages'), 'The first page is the read\'s include.');
    }

    public function test_a_filter_is_sent_to_the_person_s_list_and_kept_in_the_address_beside_the_other_cards(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesMessageView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, self::given([])));
        $this->api->respond('GET', self::PERSON.'/messages', 200, self::page([self::message('MessageMessageMessag03', ['source' => 'admin', 'sender' => 'The admins'])], 'nextOne'));

        $page = $this->get(self::PAGE.'?source=admin&registrationsCursor=regTwo')->assertOk();

        $this->assertSame([['source' => 'admin', 'limit' => '10', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', self::PERSON.'/messages'), 'query'));
        $page->assertSee('data-testid="message"', false)->assertSee('The admins');
        $page->assertSee('source=admin', false)->assertSee('cursor=nextOne', false)->assertSee('registrationsCursor=regTwo', false);
    }

    public function test_a_caller_not_shown_the_messages_is_told_so_in_their_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => [], 'includeWaiting' => []]));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="messagesClosed"', false);
    }

    /**
     * What a person's read carries beside the record: the first page of their messages.
     *
     * @param  list<array<string, mixed>>  $messages  The messages.
     * @return array<string, mixed>
     */
    private static function given(array $messages): array
    {
        return ['included' => ['messages' => self::page($messages)], 'includable' => ['messages'], 'includeWaiting' => []];
    }

    /**
     * A message as the API answers it, a row of a list.
     *
     * @param  string  $id  Its id.
     * @param  array<string, mixed>  $fields  Fields that differ from a system notice by email.
     * @return array<string, mixed>
     */
    public static function message(string $id, array $fields = []): array
    {
        return [
            'id' => $id,
            'etag' => '"ra6b9b61048505b015dd6ea3aa6111696"',
            'person' => ['id' => self::OTHER, 'etag' => '"r01b2c3d4e5f60718293a4b5c6d7e8f90"', 'name' => 'Sample Person'],
            'source' => 'system',
            'from' => null,
            'fromIntegrationKey' => null,
            'sender' => null,
            'notificationKey' => 'membership.renewed',
            'channel' => 'email',
            'subject' => 'Your membership renewed',
            'createdAt' => self::at('-1 hour'),
            'sentAt' => self::at('-1 hour'),
            'state' => 'sent',
            'test' => false,
            'broadcast' => null,
            'eventRegistrationId' => null,
            ...$fields,
        ];
    }
}
