<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeMailingListRequest;
use App\ApiClient\ChangeMailingListRequestInCharge;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/mailingLists/{mailingListId}/takeOver` and `POST /admin/mailingLists/{mailingListId}/retire`,
 * each behind its "are you sure" box in More on the list's page (`changeMailingList`, docs/design.md MSG-3,
 * MSG-4, MIG-25): take a list from the import into this system's charge, once and for good, or retire
 * it, so nothing more is sent to it; a retired list stays in the list of lists, so its page stays its way
 * back. Each goes back to the list's page, keeping where the page was opened from, whose head and form the
 * box redraws in place ({@see ShowMailingList::PARTS}), with a sentence for what was done; a refusal is said
 * in the API's words as a notice that stays.
 */
final readonly class ChangeMailingListCharge
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the list's page.
     * @param  UrlGenerator  $urls  The list's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Take the list over from the import.
     *
     * @param  Request  $request  The form.
     * @param  string  $mailingListId  The list's id.
     */
    public function takeOver(Request $request, string $mailingListId): RedirectResponse
    {
        return $this->send($request, $mailingListId, new ChangeMailingListRequest(inCharge: ChangeMailingListRequestInCharge::System), ' is now kept here. The import no longer changes it.');
    }

    /**
     * Retire the list.
     *
     * @param  Request  $request  The form.
     * @param  string  $mailingListId  The list's id.
     */
    public function retire(Request $request, string $mailingListId): RedirectResponse
    {
        return $this->send($request, $mailingListId, new ChangeMailingListRequest(retired: true), ' was retired. Nothing more is sent to it.');
    }

    /**
     * Send the change and go back to the list's page.
     *
     * @param  Request  $request  The form, with the tag the list's page was drawn with.
     * @param  string  $mailingListId  The list's id.
     * @param  ChangeMailingListRequest  $change  The change.
     * @param  string  $done  What was done, after the list's name.
     */
    private function send(Request $request, string $mailingListId, ChangeMailingListRequest $change, string $done): RedirectResponse
    {
        $backTo = $this->urls->route('admin.mailingLists.show', ['mailingListId' => $mailingListId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->answers->untagged('changeMailingList', $request, $backTo);
        }
        $changed = $this->api->changeMailingList($mailingListId, $change, $etag);
        if ($changed instanceof Refusal) {
            return $this->answers->actionRefused($changed, 'changeMailingList', ['mailingListId' => $mailingListId], $request, $backTo);
        }

        return $this->answers->done($backTo, $changed->name.$done);
    }
}
