<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\RecordPaperSignatureRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\OnboardingFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/onboarding/{personId}/paperSignatures`: record an agreement the person signed on paper, at
 * onboarding (docs/design.md MEM-22, AGR-5, AGR-7, recordPaperSignature): the agreement chosen, at the
 * version the form offered it at, which is its current one; the day it was signed; and the name as it is
 * written on the paper. For a person under 18 (the form says so with the field `minor`) the paper's two
 * parts, the member's own name and a parent or guardian's, the guardian on record chosen or one not on
 * record, either part left out where it is empty. The signature is sent with
 * the idempotency key the form's page drew, so a second press records no second signature (API-4). Saved,
 * the browser goes to the person's page, which says so; a refusal goes back to the form in the server's
 * words, at the field it names, with what was typed put back.
 */
final readonly class RecordPaperSignature
{
    /** The form's name on its page. */
    public const string FORM = 'onboardingPaperSignature';

    /** The field that carries, for each agreement offered, the number of the version it was offered at. */
    public const string VERSIONS = 'versions';

    /** The fields typed, which come back after a refusal. */
    private const array TYPED = ['documentId', 'signedOn', 'nameAsSigned', 'guardianPersonId', 'guardianNameAsSigned', 'minor', IdempotencyKeys::FIELD];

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
        $backTo = $this->urls->route('portal.onboarding.paperSignatures.create', ['personId' => $personId, ...OnboardingFrom::query($request)]);
        $documentId = FormInput::text($request, 'documentId');
        $version = FormInput::wholeNumberOf(FormInput::named($request, self::VERSIONS)[$documentId] ?? '');
        if ($documentId === '' || $version === null) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'Some of what you entered is not right.', ['documentId' => 'Choose the agreement.']), self::FORM);
            $request->flashOnly(self::TYPED);

            return new RedirectResponse($backTo, 303);
        }
        $minor = FormInput::text($request, 'minor') === '1';
        $guardianName = FormInput::filled($request, 'guardianNameAsSigned');
        $name = FormInput::filled($request, 'nameAsSigned');
        // A minor's paper has two parts, either of which may be left empty; an adult's, the one name.
        $signature = $this->api->recordPaperSignature($personId, new RecordPaperSignatureRequest(
            $documentId,
            $version,
            FormInput::text($request, 'signedOn'),
            nameAsSigned: $minor && $name === null ? Omitted::Field : (string) $name,
            guardianNameAsSigned: $minor && $guardianName !== null ? $guardianName : Omitted::Field,
            guardianPersonId: $minor ? (FormInput::filled($request, 'guardianPersonId') ?? Omitted::Field) : Omitted::Field,
        ), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($signature instanceof Refusal) {
            return $this->outcome->refused($request, $signature, 'recordPaperSignature', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]), 'Paper signature recorded.');
    }
}
