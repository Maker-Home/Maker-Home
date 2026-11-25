<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SignAgreementRequest;
use App\Services\Admin\AdminFeedback;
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
 * `POST /portal/profile/children/{personId}/agreements/{documentId}/versions/{versionNumber}/signature`:
 * a parent or guardian signs their part of their child's agreement (docs/design.md AGR-8, W-87,
 * `signAgreement`), with the full name they typed, the version the page drew and the form's idempotency
 * key, so a second press signs once. The server reads that the guardian signs from the relationship it
 * finds between them and the child. The box that says they agree must be ticked: without it nothing is
 * sent. Signed, it goes back to where the page was opened from ({@see ChildAgreementReturn}): the child's
 * registrations where the form names them, and otherwise the child's page, which shows it signed; refused,
 * back to the page, with the server's words, the name typed and the way back put back. A person the guardian's record does not name among
 * their children is refused as the API refuses a person not reached, and the API is not asked.
 *
 * Refused because the document no longer asks to be signed ({@see NoLongerAsked}), it goes on to the
 * same place, with the server's words drawn as a refusal.
 */
final readonly class SignChildAgreement
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'signChildAgreement';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  The guardian, and their children.
     * @param  PortalAnswers  $answers  The page when the child is not theirs.
     * @param  FormOutcome  $outcome  On to the way back, or back to the form.
     * @param  NoLongerAsked  $gone  Whether a refusal says the document no longer asks to be signed.
     * @param  AdminFeedback  $feedback  That refusal, for the page the person goes on to.
     * @param  UrlGenerator  $urls  The page, and the child's page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private FormOutcome $outcome,
        private NoLongerAsked $gone,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Sign.
     *
     * @param  Request  $request  The form: its idempotency key, the tick box, the name as signed and the way back.
     * @param  string  $personId  The child's id, from the path.
     * @param  string  $documentId  The agreement's document id, from the path.
     * @param  string  $versionNumber  The version's number, from the path.
     */
    public function __invoke(Request $request, string $personId, string $documentId, string $versionNumber): RedirectResponse|Response
    {
        $child = ShowChildAgreement::child($this->person, $personId);
        if ($child === null) {
            return $this->answers->refusedPage(PortalRefusals::notAChild(), 'signAgreement', 'Your child');
        }
        $back = ChildAgreementReturn::of($request);
        $page = $this->urls->route('portal.profile.child.agreement', ['personId' => $personId, 'documentId' => $documentId, 'versionNumber' => $versionNumber, ...$back->carried()]);
        if (! AgreementTick::isTicked($request)) {
            return $this->outcome->refused($request, AgreementTick::refusal(), 'signAgreement', self::FORM, $page);
        }
        $signed = $this->api->signAgreement(
            $personId,
            new SignAgreementRequest($documentId, (int) $versionNumber, FormInput::text($request, 'nameAsSigned')),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        $gone = $signed instanceof Refusal ? $this->gone->refusal($signed, 'signAgreement') : null;
        if ($gone !== null) {
            $this->feedback->refused($gone);

            return new RedirectResponse($back->address($this->urls, $personId), 303);
        }
        if ($signed instanceof Refusal) {
            return $this->outcome->refused($request, $signed, 'signAgreement', self::FORM, $page);
        }

        return $this->outcome->done($request, $back->address($this->urls, $personId), 'Signed for '.$child->name.'.');
    }
}
