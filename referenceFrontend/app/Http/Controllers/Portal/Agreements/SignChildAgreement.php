<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SignAgreementRequest;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\AgreementTick;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /portal/profile/children/{personId}/agreements/{agreementKey}/versions/{versionNumber}/signature`:
 * a parent or guardian signs their part of their child's agreement (docs/design.md AGR-8, W-87,
 * `signAgreement`), with the full name they typed, the version the page drew and the form's idempotency
 * key, so a second press signs once. The server reads that the guardian signs from the relationship it
 * finds between them and the child. The box that says they agree must be ticked: without it nothing is
 * sent. Signed, it goes back to the child's page, which shows it signed; refused, back to the page, with
 * the server's words and the name typed put back. A person the guardian's record does not name among
 * their children is answered as not found, and the API is not asked.
 */
final readonly class SignChildAgreement
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'signChildAgreement';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  The guardian, and their children.
     * @param  PortalAnswers  $answers  The page when the child is not theirs.
     * @param  FormOutcome  $outcome  Back to the child's page, or to the form.
     * @param  UrlGenerator  $urls  The page, and the child's page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Sign.
     *
     * @param  Request  $request  The form: its idempotency key, the tick box and the name as signed.
     * @param  string  $personId  The child's id, from the path.
     * @param  string  $agreementKey  The agreement's key, from the path.
     * @param  string  $versionNumber  The version's number, from the path.
     */
    public function __invoke(Request $request, string $personId, string $agreementKey, string $versionNumber): RedirectResponse|Response
    {
        $child = ShowChildAgreement::child($this->person, $personId);
        if ($child === null) {
            return $this->answers->refusedPage(PortalRefusals::notAChild(), 'signAgreement', 'Your child');
        }
        $page = $this->urls->route('portal.profile.child.agreement', ['personId' => $personId, 'agreementKey' => $agreementKey, 'versionNumber' => $versionNumber]);
        if (! AgreementTick::isTicked($request)) {
            return $this->outcome->refused($request, AgreementTick::refusal(), 'signAgreement', self::FORM, $page);
        }
        $signed = $this->api->signAgreement(
            $personId,
            new SignAgreementRequest($agreementKey, (int) $versionNumber, FormInput::text($request, 'nameAsSigned')),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        if ($signed instanceof Refusal) {
            return $this->outcome->refused($request, $signed, 'signAgreement', self::FORM, $page);
        }

        return $this->outcome->done($request, $this->urls->route('portal.profile.child', ['personId' => $personId]), 'Signed for '.$child->name.'.');
    }
}
