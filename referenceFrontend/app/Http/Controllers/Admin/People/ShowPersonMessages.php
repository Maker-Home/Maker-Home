<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/messages`: the Messages tab of one person's page (docs/design.md ADM-2,
 * MSG-8, SLK-2): the messages sent to the person, newest first, and each channel that reaches them with
 * whether it works. The record is read with the include `messages`, the first ten, which the answer says
 * whether this caller may be given; a later page (`messagesCursor`) is read from listPersonMessages, ten at
 * a time, where the read gave the first. The channels are the record's contact points, each chat account
 * named by its chat service as the record names it, so the page reads nothing more when it opens (R582):
 * the chat services are read by the form that links a chat account. Link chat account and Unlink are
 * offered to a caller who may link one. A person the caller may not see is the API's refusal, as on the
 * Overview.
 *
 * The tab asks for its reads in rounds (docs/codingStandards.md, Pages): the read of who is calling first,
 * alone; then the person with the first messages ({@see PersonPageRecord}), with the organization; then a later page where the
 * address asks for one ({@see PersonMessagesReader}).
 */
final readonly class ShowPersonMessages
{
    /** The query's name of the messages' cursor. */
    public const string CURSOR = 'messagesCursor';

    /** The part Link chat account's save and Unlink redraw in place (public/assets/parts.js): the Channels card. */
    public const string CHANNELS = 'personChannels';

    /** How many messages a page shows, as the include gives them. */
    public const int PAGE = 10;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PersonPageRecord  $record  The person, read in the tab's first round.
     * @param  PersonMessagesReader  $reader  A later page of the messages.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  OrganizationTime  $time  The organization, read with the person.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PersonPageRecord $record,
        private PersonMessagesReader $reader,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the messages' cursor in its query.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        // Who is calling, alone and first: every read after it needs it.
        $this->access->token();
        $this->record->open($personId);
        $this->record->include(PersonInclude::Messages);
        $this->record->ask();
        $this->time->ask();
        $this->pool->send();
        $person = $this->record->person();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Messages');
        }
        $this->reader->open($request);
        $this->reader->ask();
        $this->pool->send();

        return new Response($this->views->make('admin.people.messages', [
            'person' => $person,
            'currentPerson' => $this->access,
            'signInsRevocable' => PersonSignIns::revocableBy($this->access, $person->id),
            'messages' => $this->reader->messages(),
            'cursor' => $this->reader->cursor(),
        ])->render());
    }
}
