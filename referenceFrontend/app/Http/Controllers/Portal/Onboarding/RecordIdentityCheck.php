<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\IdentityDocumentType;
use App\ApiClient\Omitted;
use App\ApiClient\RecordIdentityCheckRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\People\PersonInput;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\IdentityDocuments;
use App\Support\Portal\OnboardingFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/onboarding/{personId}/identityChecks`: record a check of the person's ID at onboarding
 * (docs/design.md MEM-22, MEM-13, MEM-18, recordIdentityCheck): the document type, and the legal name as
 * the ID shows it only where it was typed otherwise than the form was drawn with and the document is a
 * government ID; a locked legal name is drawn disabled and never sent. A form with no document type
 * chosen is sent back before anything is recorded. The check is sent with the idempotency key the form's
 * page drew, so a second press records no second check (API-4). Saved, the browser goes to the person's
 * page, which says so; a refusal goes back to the form in the server's words, at the field it names.
 */
final readonly class RecordIdentityCheck
{
    /** The form's name on its page. */
    public const string FORM = 'onboardingIdentityCheck';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes after the API's answer.
     * @param  AdminFeedback  $feedback  The refusal for the form's page.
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
     * @param  Request  $request  The form's request.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.onboarding.identityChecks.create', ['personId' => $personId, ...OnboardingFrom::query($request)]);
        $type = IdentityDocumentType::tryFrom(FormInput::text($request, 'documentType'));
        if ($type === null) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'Some of what you entered is not right.', ['documentType' => 'Choose the document type.']), self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $input = new PersonInput($request);
        $legalName = IdentityDocuments::isGovernmentId($type) && $input->changed('legalName') ? $input->text('legalName') : Omitted::Field;
        $check = $this->api->recordIdentityCheck($personId, new RecordIdentityCheckRequest($type, $legalName), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($check instanceof Refusal) {
            return $this->outcome->refused($request, $check, 'recordIdentityCheck', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]), 'ID check recorded.');
    }
}
