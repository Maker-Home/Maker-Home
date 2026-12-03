<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\AdminMessageList;
use App\ApiClient\ApiPool;
use App\ApiClient\MessageRecordList;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Contracts\PooledReader;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IncludeStatus;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The read of the Messages card of a person's page ({@see ShowPerson}): its two lists, the messages admins
 * wrote to the person and the messages sent to them. The first ten of each come with the person, as the
 * includes `adminMessages` and `messages` ({@see PersonPageRecord}), and a later page of either, where the
 * address asks for one by that list's own cursor, is asked once the person is read and only where the read
 * gave the first.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PersonMessagesReader implements PooledReader
{
    /** The query's name of the messages' cursor. */
    public const string CURSOR = 'messagesCursor';

    /** The query's name of the cursor of the messages admins wrote. */
    public const string ADMIN_CURSOR = 'adminMessagesCursor';

    /**
     * The parts Link chat account's save and Unlink redraw in place (public/assets/parts.js): the Channels
     * card, and the page's form ({@see ShowPerson::FORM_PART}), since each changes the person's chat accounts
     * untied by hand, which the person's version tag is made from.
     */
    public const string CHANNELS = 'personChannels personDetails';

    /** The part of the Messages card, which its pagers and Message's save redraw. */
    public const string MESSAGES = 'messagesList';

    /** How many messages a page shows, as the include gives them. */
    public const int PAGE = 10;

    /** The cursor of the page of messages the address asks for; null for the first. */
    private ?string $cursor = null;

    /** The cursor of the page of the messages admins wrote the address asks for; null for the first. */
    private ?string $adminCursor = null;

    /** Whether the read was asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<MessageRecordList> A later page; null where it was not asked. */
    private ?PendingCall $later = null;

    /** @var ?PendingCall<AdminMessageList> A later page of the messages admins wrote; null where it was not asked. */
    private ?PendingCall $adminLater = null;

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Makes a later page's refusal fit to show.
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly ApiPool $pool,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * Take the cursors the page's address carries, forgetting what was asked before.
     *
     * @param  Request  $request  The page's request.
     */
    public function open(Request $request): void
    {
        $this->cursor = FormInput::query($request, self::CURSOR);
        $this->adminCursor = FormInput::query($request, self::ADMIN_CURSOR);
        $this->asked = false;
        $this->later = null;
        $this->adminLater = null;
    }

    /**
     * The cursor of the page of messages the address asks for; null for the first.
     */
    public function cursor(): ?string
    {
        return $this->cursor;
    }

    /**
     * Ask, once, for the later pages the address asks for, each where the person was read with its first.
     */
    #[\Override]
    public function ask(): void
    {
        $person = $this->record->person();
        if ($this->asked || ! $person instanceof Person) {
            return;
        }
        $this->asked = true;
        if ($this->cursor !== null && ShowPerson::included($person, PersonInclude::Messages, $person->included?->messages) !== null) {
            $this->later = $this->pool->listPersonMessages($person->id, $this->cursor, self::PAGE, returnTotalSize: true);
        }
        if ($this->adminCursor !== null && ShowPerson::included($person, PersonInclude::AdminMessages, $person->included?->adminMessages) !== null) {
            $this->adminLater = $this->pool->listPersonAdminMessages($person->id, $this->adminCursor, self::PAGE, returnTotalSize: true);
        }
    }

    /**
     * The messages the card draws: the page the address asks for, or why it was not given; null where the
     * caller may not be given them.
     */
    public function messages(): MessageRecordList|IncludeStatus|ShownRefusal|null
    {
        $this->ask();
        $person = $this->record->person();
        if (! $person instanceof Person) {
            return null;
        }
        if ($this->later === null) {
            return ShowPerson::included($person, PersonInclude::Messages, $person->included?->messages);
        }
        $later = $this->later->answer();

        return $later instanceof Refusal ? $this->refusals->forPerson($later, 'listPersonMessages') : $later;
    }

    /**
     * The messages admins wrote that the card draws: the page the address asks for, or why it was not given;
     * null where the caller may not be given them or the person was not read.
     */
    public function adminMessages(): AdminMessageList|IncludeStatus|ShownRefusal|null
    {
        $this->ask();
        $person = $this->record->person();
        if (! $person instanceof Person) {
            return null;
        }
        if ($this->adminLater === null) {
            return ShowPerson::included($person, PersonInclude::AdminMessages, $person->included?->adminMessages);
        }
        $later = $this->adminLater->answer();

        return $later instanceof Refusal ? $this->refusals->forPerson($later, 'listPersonAdminMessages') : $later;
    }

    /**
     * The cursor of the page of the messages admins wrote the address asks for; null for the first.
     */
    public function adminCursor(): ?string
    {
        return $this->adminCursor;
    }
}
