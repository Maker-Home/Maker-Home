<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\People\AdminMessage;
use App\Models\People\Person;
use App\Services\Notifications\AdminMessagesInclude;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the messages admins wrote to a person (docs/design.md ADM-2, MSG-8), the newest first: an admin's page
 * of a person draws them in the Messages section, each with who wrote it, its words, when, and its deliveries.
 * The person's read gives the first ten as its include `adminMessages`, and this list goes on from its cursor.
 */
final readonly class ListPersonAdminMessages
{
    /**
     * @param  AdminMessagesInclude  $messages  The messages, paged as the person's include pages them.
     */
    public function __construct(private AdminMessagesInclude $messages) {}

    /**
     * One page of the messages.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path names.
     * @return Page<AdminMessage>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        return $this->messages->page($personId, $request->page(), Caller::of($request));
    }
}
