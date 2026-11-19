<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Agreements;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeAgreementRequest;
use App\ApiClient\CreateAgreementRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RefererPage;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/agreements` and `PATCH /admin/agreements/{agreementKey}`: make an agreement with the text
 * of its first version, or change one's name, whether it holds memberships and how long a signature
 * counts (docs/design.md AGR-1, AGR-3), from its form, and go back to the list, at the page of it the
 * person had ({@see RefererPage}), which the modal then redraws in place. A new one's form carries the
 * idempotency key its page drew, so a second press makes no second agreement. A refusal goes back to
 * the form in the API's words, with what was typed put back.
 */
final readonly class SaveAgreement
{
    /** The form's name on its page. */
    public const string FORM = 'agreement';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A fault of the form found here.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `name`, `holdsMemberships`, the question whether
     *                            signatures expire ({@see AgreementInput}), and a new one's `key` and `text`.
     * @param  ?string  $agreementKey  The agreement changed, from the path; null for a new one.
     */
    public function __invoke(Request $request, ?string $agreementKey = null): RedirectResponse
    {
        $backTo = $agreementKey === null ? $this->urls->route('admin.agreements.new') : $this->urls->route('admin.agreements.edit', ['agreementKey' => $agreementKey]);
        $lifetime = AgreementInput::lifetime($request);
        if ($lifetime instanceof ShownRefusal) {
            $this->feedback->refused($lifetime, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $holds = FormInput::ticked($request, 'holdsMemberships');
        $saved = $agreementKey === null
            ? $this->api->createAgreement(new CreateAgreementRequest(FormInput::text($request, 'key'), FormInput::text($request, 'name'), FormInput::text($request, 'text'), $holds, $lifetime), FormInput::text($request, IdempotencyKeys::FIELD))
            : $this->api->changeAgreement($agreementKey, new ChangeAgreementRequest(FormInput::text($request, 'name'), $holds, $lifetime));
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, $saved, $agreementKey === null ? 'createAgreement' : 'changeAgreement', self::FORM, $backTo);
        }

        $list = $this->urls->route('admin.agreements.index');

        return $this->outcome->done($request, RefererPage::at($request, $list) ?? $list, $agreementKey === null
            ? $saved->name.' is published. People sign it from now on.'
            : $saved->name.' was changed.');
    }
}
