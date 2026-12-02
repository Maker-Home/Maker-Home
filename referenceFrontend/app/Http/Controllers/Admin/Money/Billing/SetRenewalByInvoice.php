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
 * `POST /admin/people/{personId}/billing/memberships/{membershipId}/byInvoice`: bill a membership by
 * invoice (docs/design.md PAY-6, MIG-27, setRenewalByInvoice): from its next billing day on, what falls
 * due for it is invoiced and told to its payer, who pays by hand, and nothing of it is charged to the
 * saved method. Back on the payer's billing page, where a refusal is drawn beside the membership's row.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class SetRenewalByInvoice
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
        if ($this->access->knownNotPermitted('setRenewalByInvoice')) {
            return $this->outcome->notPermitted($request, PayerBillingReader::formFor($membershipId), $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setRenewalByInvoice', PayerBillingReader::formFor($membershipId), $backTo);
        }
        $set = $this->api->setRenewalByInvoice($membershipId, $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setRenewalByInvoice', PayerBillingReader::formFor($membershipId), $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The membership is billed by invoice from its next billing day.');
    }
}
