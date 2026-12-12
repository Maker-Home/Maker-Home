<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\ChatChannelMemberChange;
use App\Enums\Integrations\ChatChannelNotCreated;
use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;

/**
 * The calls of {@see MessageTransportAbility::ManagesChatChannelMembers} (docs/design.md SLK-1, SLK-4, D288):
 * a message transport that manages the members of its chat channels lists the chat channels it can manage,
 * creates one, joins one, lists a chat channel's members a page at a time, adds accounts to one and
 * removes one.
 *
 * A chat channel is named by its id at the outside system, as a message to a destination names it, and an
 * account by its address there, as a message to a person names it. The transport decides nothing about
 * who belongs in a chat channel (P14): the core works that out and asks for each change. A change answers
 * done, not allowed there, or a refusal with code `unavailable` when the outside system cannot be asked
 * now, so the core changes nothing and asks again on its next run (SLK-11).
 */
interface ChatChannelMembership
{
    /**
     * List one page of the chat channels it can manage, in the outside system's own order. A chat channel
     * whose members the outside system never lets anyone remove, one that is archived and one shared with
     * another organization are not listed. A page can hold fewer chat channels than the one before, or none,
     * and still have a next one.
     *
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @return MessageDestinationPage|Refusal A refusal with code `invalidArgument` for a cursor it did not give;
     *                                        `unavailable` when it cannot be asked now.
     */
    public function listChatChannels(?string $cursor): MessageDestinationPage|Refusal;

    /**
     * Create a chat channel, of which the transport's own account is then a member.
     *
     * @param  string  $name  Its name, as a person typed it.
     * @param  bool  $private  Whether only its members see it.
     * @return MessageDestination|ChatChannelNotCreated|Refusal The chat channel made;
     *                                                          {@see ChatChannelNotCreated::NameTaken} when a
     *                                                          chat channel has the name;
     *                                                          {@see ChatChannelNotCreated::NotAllowed} when the
     *                                                          outside system does not take the name or does
     *                                                          not let the transport create one; a refusal
     *                                                          with code `unavailable` when it cannot be asked
     *                                                          now.
     */
    public function createChatChannel(string $name, bool $private): MessageDestination|ChatChannelNotCreated|Refusal;

    /**
     * Make the transport's own account a member of a chat channel, which it must be to add accounts there.
     * It is done when the account already is one.
     *
     * @param  string  $channelId  The chat channel's id.
     * @return ChatChannelMemberChange|Refusal {@see ChatChannelMemberChange::NotAllowed} for a chat channel it
     *                                         cannot join, which a member of the chat channel must add it to by
     *                                         hand; a refusal with code `unavailable` when it cannot be asked
     *                                         now.
     */
    public function joinChatChannel(string $channelId): ChatChannelMemberChange|Refusal;

    /**
     * List one page of the accounts that are members of a chat channel, the transport's own among them.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @return ChatChannelMemberPage|Refusal A refusal with code `channelUnsupported` for a chat channel it
     *                                       cannot read; `invalidArgument` for a cursor it did not give;
     *                                       `unavailable` when it cannot be asked now.
     */
    public function listMembers(string $channelId, ?string $cursor): ChatChannelMemberPage|Refusal;

    /**
     * Add accounts to a chat channel, at most {@see ChatChannelMembersAdded::MOST} in one call. An account
     * that is already a member is added.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  list<string>  $accounts  The accounts' addresses, each once.
     * @return ChatChannelMembersAdded|Refusal Which were added and which the outside system does not allow
     *                                         there; a refusal with code `unavailable` when it cannot be asked
     *                                         now, and the core asks again on its next run, when an account
     *                                         added before the refusal is found a member.
     *
     * @throws \InvalidArgumentException When no account is given, more than the most, or one twice.
     */
    public function addMembers(string $channelId, array $accounts): ChatChannelMembersAdded|Refusal;

    /**
     * Remove one account from a chat channel. It is done when the account is not a member.
     *
     * @param  string  $channelId  The chat channel's id.
     * @param  string  $account  The account's address.
     * @return ChatChannelMemberChange|Refusal {@see ChatChannelMemberChange::NotAllowed} when the outside
     *                                         system does not let the transport remove it there; a refusal
     *                                         with code `unavailable` when it cannot be asked now.
     */
    public function removeMember(string $channelId, string $account): ChatChannelMemberChange|Refusal;
}
