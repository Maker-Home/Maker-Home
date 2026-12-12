<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\CompletePurchaseRequest;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /join/purchases/{purchaseId}/completion`: the press that finishes joining on a plan with nothing
 * to pay (docs/design.md MEM-4, `completePurchase`), sent once under the form's idempotency key. The
 * browser goes back to the purchase's own page, which then says they are a member; a refusal is drawn
 * there in the server's words. A purchase this session did not start is the page that says so.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class CompleteJoining
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  JoiningPurchase  $joining  The purchase this session keeps.
     * @param  FormOutcome  $outcome  Back to the purchase's page with a refusal.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private JoiningPurchase $joining,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Finish joining.
     *
     * @param  Request  $request  The press.
     * @param  string  $purchaseId  The purchase's id.
     */
    public function __invoke(Request $request, string $purchaseId): RedirectResponse|Response
    {
        $kept = $this->joining->kept($purchaseId);
        if ($kept === null) {
            return $this->joining->notHere();
        }
        $page = JoinSteps::purchasePage($this->urls, $purchaseId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'completePurchase', ShowJoining::FORM, $page);
        }
        $completed = $this->api->completePurchase($purchaseId, new CompletePurchaseRequest($kept->secret), $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($completed instanceof Refusal) {
            return $this->outcome->refused($request, $completed, 'completePurchase', ShowJoining::FORM, $page);
        }

        return new RedirectResponse($page, 303);
    }
}
