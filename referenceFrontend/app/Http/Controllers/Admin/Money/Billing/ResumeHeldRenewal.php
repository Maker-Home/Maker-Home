<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PersonSections;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/billing/memberships/{membershipId}/resume`: resume a renewal held for a
 * term refunded or voided (docs/design.md R636, resumeRenewal), once the admin has decided the member goes
 * on: the billing schedule invoices the term at its next run. The API asks a recent reauthentication, so
 * the first answer may draw the dialog that confirms it is you over the payer's billing page, and its one
 * answer sends the press again. Back on that page, where a refusal is drawn beside the membership's row.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ResumeHeldRenewal
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The payer's billing page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, which carries nothing but its token.
     * @param  string  $personId  The payer's id, from the path.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $membershipId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.show', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]).'#'.PersonSections::BILLING;
        if ($this->access->knownNotPermitted('resumeRenewal')) {
            return $this->outcome->notPermitted($request, PayerBillingReader::formFor($membershipId), $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'resumeRenewal', PayerBillingReader::formFor($membershipId), $backTo);
        }
        $resumed = $this->api->resumeRenewal($membershipId, $etag);
        if ($resumed instanceof Refusal) {
            return $this->outcome->refused($request, $resumed, 'resumeRenewal', PayerBillingReader::formFor($membershipId), $backTo, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $backTo, 'Renewal is back on. The next term is billed at the next billing run.');
    }
}
