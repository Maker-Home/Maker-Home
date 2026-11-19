<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Agreements;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeAgreementRequest;
use App\ApiClient\PublishAgreementVersionRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Agreements;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\RefererPage;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `POST /admin/agreements/{agreementKey}/versions`: publish a new version of an agreement from its form
 * (docs/design.md AGR-1, AGR-3, W-18), and go back to the list, at the page of it the person had
 * ({@see RefererPage}), which the modal then redraws in place. Its text takes effect at once. Where the
 * form's tick asks everyone to sign again, the day it gives is sent as `signAgainBy`, and everyone who
 * signed an earlier version must sign this one by then; unticked, nothing is sent and they stay current.
 * The form carries the idempotency key its page drew, so a second press publishes no second version.
 * The form also answers whether signatures expire:
 * where that answer is not what the agreement says now, the agreement is changed to it once the version
 * is published. A refusal of the version goes back to the form in the API's words. A refusal of the
 * change after it is no refusal of the form, since the version was published: it is answered as a save,
 * whose one sentence says the version is published and why the expiry was not changed, in the API's
 * words, kept for the list ({@see self::NOT_CHANGED}), which says it as a notice that stays.
 */
final readonly class PublishAgreementVersion
{
    /** The form's name on its page. */
    public const string FORM = 'agreementVersion';

    /** The name the sentence of a version published with its expiry not changed is kept under for the list. */
    public const string NOT_CHANGED = 'agreementExpiryNotChanged';

    /**
     * @param  ApiClient  $api  The API.
     * @param  Agreements  $agreements  The agreement as it is now, from the list.
     * @param  UrlGenerator  $urls  The list and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A fault of the form found here, or a refusal of the change.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the change fit to show.
     */
    public function __construct(
        private ApiClient $api,
        private Agreements $agreements,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Publish it.
     *
     * @param  Request  $request  The form, with `text`, the question whether everyone signs again and the
     *                            question whether signatures expire ({@see AgreementInput}).
     * @param  string  $agreementKey  The agreement, from the path.
     *
     * @throws NotFoundHttpException For a key no agreement has.
     */
    public function __invoke(Request $request, string $agreementKey): RedirectResponse
    {
        $backTo = $this->urls->route('admin.agreements.newVersion', ['agreementKey' => $agreementKey]);
        $lifetime = AgreementInput::lifetime($request);
        $signAgainBy = AgreementInput::signAgainBy($request);
        if ($lifetime instanceof ShownRefusal || $signAgainBy instanceof ShownRefusal) {
            $this->feedback->refused($lifetime instanceof ShownRefusal ? $lifetime : $signAgainBy, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $agreement = $this->agreements->find($agreementKey);
        if ($agreement instanceof Refusal) {
            return $this->outcome->refused($request, $agreement, 'listAgreements', self::FORM, $backTo);
        }
        if ($agreement === null) {
            throw new NotFoundHttpException;
        }
        $published = $this->api->publishAgreementVersion($agreementKey, new PublishAgreementVersionRequest(FormInput::text($request, 'text'), ...($signAgainBy === null ? [] : ['signAgainBy' => $signAgainBy])), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($published instanceof Refusal) {
            return $this->outcome->refused($request, $published, 'publishAgreementVersion', self::FORM, $backTo);
        }
        $index = $this->urls->route('admin.agreements.index');
        $list = RefererPage::at($request, $index) ?? $index;
        $by = $published->signAgainBy ?? $signAgainBy;
        $done = 'Version '.$published->number.' of '.$agreement->name.' is published. Everyone who signed an earlier version '
            .($by === null ? 'stays current.' : 'must sign it by '.MembershipWords::day($by).'.');
        if ($lifetime === $agreement->signatureLifetimeDays) {
            return $this->outcome->done($request, $list, $done);
        }
        $changed = $this->api->changeAgreement($agreementKey, new ChangeAgreementRequest(signatureLifetimeDays: $lifetime));
        if ($changed instanceof Refusal) {
            $this->feedback->keep(self::NOT_CHANGED, ['sentence' => $done.' Whether signatures expire was not changed: '.$this->refusals->forPerson($changed, 'changeAgreement')->message]);

            return new RedirectResponse($list, 303);
        }

        return $this->outcome->done($request, $list, $done.($lifetime === null ? ' Signatures no longer expire.' : ' A signature now counts for '.$lifetime.($lifetime === 1 ? ' day.' : ' days.')));
    }
}
