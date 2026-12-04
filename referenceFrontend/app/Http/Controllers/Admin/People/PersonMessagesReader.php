<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\MessageRecordList;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Contracts\PooledReader;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The read of the Messages card of a person's page ({@see ShowPerson}): the list of the messages sent to the
 * person ({@see PersonMessagesList}), with its bar in place. Its first ten, with no filter, come with the person,
 * as the include `messages` ({@see PersonPageRecord}); a page the address asks for by the list's cursor, or under
 * a filter or a view, is asked of the list once the person is read and only where the read gave the first. The
 * bar's links and forms keep the fields of the page's other cards ({@see ShowPerson::KEPT}).
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PersonMessagesReader implements PooledReader
{
    /**
     * The parts Link chat account's save and Unlink redraw in place (public/assets/parts.js): the Channels
     * card, and the page's form ({@see ShowPerson::FORM_PART}), since each changes the person's chat accounts
     * untied by hand, which the person's version tag is made from.
     */
    public const string CHANNELS = 'personChannels personDetails';

    /** The part of the Messages card, which the page's pagers and Message's save redraw. */
    public const string MESSAGES = 'messagesList';

    /** The fields of the address that are the list's own, which the page's other pagers keep. */
    public const array FIELDS = ['source', 'channel', 'state', 'createdFrom', 'createdBefore', 'createdPreset', ListDeclaration::VIEW, ListDeclaration::CURSOR];

    /** The list's query, as its reader kept it from the address; null before the page opens. */
    private ?ListQuery $query = null;

    /** The open view the address names; null for none. */
    private ?string $view = null;

    /** @var array<string, string> The page's other fields, which the bar keeps. */
    private array $alongside = [];

    /** Whether the read was asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<MessageRecordList> The page of the list the address asks for; null where the include gives it. */
    private ?PendingCall $page = null;

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  PersonMessagesList  $list  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the list fit to show.
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly PersonMessagesList $list,
        private readonly ListRegistry $lists,
        private readonly ListBars $bars,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * Read the list's query from the page's address, forgetting what was asked before.
     *
     * @param  Request  $request  The page's request.
     * @param  string  $personId  The person's id, from the path.
     */
    public function open(Request $request, string $personId): void
    {
        $list = $this->declaration();
        $asked = array_intersect_key($request->query->all(), array_flip(self::FIELDS));
        $this->query = $this->bars->shownOnly($list, ListReader::read($list, $asked, [PersonMessagesList::PARAMETER => $personId]));
        $view = FormInput::query($request, ListDeclaration::VIEW);
        $this->view = $view !== null && $this->bars->namesView($list, $view) ? $view : null;
        $this->alongside = array_filter(array_diff_key(array_intersect_key($request->query->all(), array_flip(ShowPerson::KEPT)), array_flip(self::FIELDS)), is_string(...));
        $this->asked = false;
        $this->page = null;
    }

    /**
     * Ask, once, for the page of the list the address asks for where the include does not give it, the person
     * read with its first.
     */
    #[\Override]
    public function ask(): void
    {
        $person = $this->record->person();
        if ($this->asked || ! $person instanceof Person || $this->query === null) {
            return;
        }
        $this->asked = true;
        $this->bars->ask($this->declaration(), $this->query);
        if ($this->narrowed() && ShowPerson::included($person, PersonInclude::Messages, $person->included?->messages) !== null) {
            $this->page = $this->list->ask($this->query);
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
        if ($this->page === null) {
            return ShowPerson::included($person, PersonInclude::Messages, $person->included?->messages);
        }
        $page = $this->page->answer();

        return $page instanceof Refusal ? $this->refusals->forPerson($page, PersonMessagesList::OPERATION) : $page;
    }

    /**
     * The list's bar over the card, its links and forms keeping the page's other fields; null before the page
     * opens.
     */
    public function bar(): ?ListBar
    {
        return $this->query === null ? null : $this->bars->bar($this->declaration(), $this->query, $this->view, $this->alongside);
    }

    /**
     * The list's fields as the address keeps them, the person and the page left out: what the card's pager keeps.
     *
     * @return array<string, string>
     */
    public function kept(): array
    {
        return $this->query === null ? [] : array_diff_key($this->query->withoutPage(), [PersonMessagesList::PARAMETER => true]);
    }

    /**
     * The list's cursor the address carries; null for the first page.
     */
    public function cursor(): ?string
    {
        return $this->query?->get(ListDeclaration::CURSOR);
    }

    /**
     * Whether the address asks for more than the include gives: a filter, or a page past the first.
     */
    private function narrowed(): bool
    {
        return $this->kept() !== [] || $this->cursor() !== null;
    }

    /**
     * The list's declaration.
     */
    private function declaration(): ListDeclaration
    {
        return $this->lists->named(PersonMessagesList::ROUTE, PersonMessagesList::OPERATION);
    }
}
