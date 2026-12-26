<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeMailingListRequest;
use App\ApiClient\ChangeMailingListRequestInCharge;
use App\ApiClient\MailingListView;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/mailing-lists/{mailingListId}/take-over` and `POST /admin/mailing-lists/{mailingListId}/retire`,
 * each behind its "are you sure" box in More on the list's page: take a list from the import into this
 * system's charge, once and for good, or retire it, so nothing more is sent to it (MSG-3, MSG-4, MIG-25).
 *
 * A retired list stays in the list of lists, so its page stays its way back. Each goes back to the list's
 * page, keeping the page it was opened from, whose head and form the box redraws in place, with a sentence
 * for what was done; a refusal is said in the API's words as a notice that stays.
 */
final readonly class ChangeMailingListCharge
{
    /**
     * @param  AdminResponses  $responses  Back to the list's page.
     * @param  UrlGenerator  $urls  The list's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Take the list over from the import.
     *
     * @param  string  $mailingListId  The list's id.
     */
    public function takeOver(Request $request, string $mailingListId): RedirectResponse
    {
        $backTo = $this->backTo($request, $mailingListId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('changeMailingList', $request, $backTo);
        }

        return $this->answered($request, $mailingListId, 'changeMailingList', $this->api->changeMailingList($mailingListId, new ChangeMailingListRequest(inCharge: ChangeMailingListRequestInCharge::System), $etag), $backTo);
    }

    /**
     * Retire the list.
     *
     * @param  string  $mailingListId  The list's id.
     */
    public function retire(Request $request, string $mailingListId): RedirectResponse
    {
        $backTo = $this->backTo($request, $mailingListId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('retireMailingList', $request, $backTo);
        }

        return $this->answered($request, $mailingListId, 'retireMailingList', $this->api->retireMailingList($mailingListId, $etag), $backTo);
    }

    /**
     * The list's page, keeping the page it was opened from.
     *
     * @param  string  $mailingListId  The list's id.
     */
    private function backTo(Request $request, string $mailingListId): string
    {
        return $this->urls->route('admin.mailingLists.show', ['mailingListId' => $mailingListId, ...OpenedFrom::kept($request)]);
    }

    /**
     * Back to the list's page with the API's answer: its refusal as a notice that stays, or the page redrawn.
     *
     * @param  string  $mailingListId  The list's id.
     * @param  string  $operation  The operation sent, as its refusal names it.
     * @param  MailingListView|Refusal  $answer  The API's answer.
     * @param  string  $backTo  The list's page.
     */
    private function answered(Request $request, string $mailingListId, string $operation, MailingListView|Refusal $answer, string $backTo): RedirectResponse
    {
        if ($answer instanceof Refusal) {
            return $this->responses->actionRefused($answer, $operation, ['mailingListId' => $mailingListId], $request, $backTo);
        }

        return $this->responses->shown($backTo, ShowMailingList::PARTS);
    }
}
