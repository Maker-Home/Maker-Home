<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeDiscountCodeRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/discountCodes/{discountCodeId}/end`: end a discount code now and for good, as a code that
 * leaked is stopped (docs/design.md PAY-17, changeDiscountCode with `endNow`): no price or claim takes it
 * from then on, and the uses claimed stand. It is an act in the More of the code's page, which asks first,
 * and it cannot be undone. Back on the code's page with the list it was opened from, where a refusal is
 * drawn in the API's words; the page's form is drawn again from the code as it now stands. A person who
 * may not change codes is refused before anything is sent.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class EndDiscountCode
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The code's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  AdminAnswers  $pages  Whether the person may change codes.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private AdminAnswers $pages,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, which carries nothing but its token.
     * @param  string  $discountCodeId  The code's id, from the path.
     */
    public function __invoke(Request $request, string $discountCodeId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.discountCodes.show', ['discountCodeId' => $discountCodeId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('changeDiscountCode')) {
            return $this->outcome->notPermitted($request, ShowDiscountCode::END_FORM, $backTo);
        }
        $refused = $this->pages->unlessRoleRefusal('changeDiscountCode');
        if ($refused !== null) {
            return $this->outcome->refusedShown($request, $refused, ShowDiscountCode::END_FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeDiscountCode', ShowDiscountCode::END_FORM, $backTo);
        }
        $ended = $this->api->changeDiscountCode($discountCodeId, new ChangeDiscountCodeRequest(endNow: true), $etag);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'changeDiscountCode', ShowDiscountCode::END_FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The code '.$ended->code.' is ended. Nobody can use it from now on.');
    }
}
