<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/instructorPay/earnings/{instructorEarningId}/approval`: Approve, from a row of the Waiting
 * tab (`approveInstructorEarning`, docs/design.md INS-5). The API asks a recent reauthentication, so the
 * dialog may be drawn over the tab first. The tab is then drawn again as it was pressed on, without the
 * row, and says whose pay was approved; a refusal is drawn beside the row in the server's words. The
 * operation takes no idempotency key: an approval of a line approved already changes nothing.
 */
final readonly class ApproveEarning
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The tab.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * The name of a row's form, as its refusal names it.
     *
     * @param  string  $instructorEarningId  The line.
     */
    public static function form(string $instructorEarningId): string
    {
        return 'approveEarning-'.$instructorEarningId;
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $instructorEarningId  The line, from the path.
     */
    public function __invoke(Request $request, string $instructorEarningId): RedirectResponse
    {
        $backTo = InstructorPayTabs::asPressedOn($request, $this->urls->route('admin.instructorPay.index'));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'approveInstructorEarning', self::form($instructorEarningId), $backTo);
        }
        $approved = $this->api->approveInstructorEarning($instructorEarningId, $etag);
        if ($approved instanceof Refusal) {
            return $this->outcome->refused($request, $approved, 'approveInstructorEarning', self::form($instructorEarningId), $backTo, ['instructorEarningId' => $instructorEarningId]);
        }

        return $this->outcome->done($request, $backTo, $approved->instructor->name.'\'s pay for '.$approved->event->title.' is approved.');
    }
}
