<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\Certification;
use App\ApiClient\GrantCertificationRequest;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Contracts\ProvenAction;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\OnboardingWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/onboarding/{personId}/orientation`: Grant on step 5 of a person's onboarding
 * (docs/design.md MEM-22, CERT-15, grantCertification, SEC-59): reads again what entering requires and
 * what the person holds, and grants each certification the confirm sent that is still required and not
 * held, in the list's order, with the note typed, stopping at the first refusal. An id sent that is
 * neither is left out, so the press grants nothing the tool is not for. Each grant carries a key
 * of its own, the form's key, ".", and the certification's id, so a press sent again grants nothing twice.
 *
 * A grant asks a recent reauthentication: the first call is answered `reauthenticationNeeded` before
 * anything is granted, the dialog that confirms it is you sends the kept form again, and its one
 * reauthentication covers every call. Saved, the browser goes to the person's page, which says what was
 * granted; refused, back to the confirm, which says what was granted before the refusal and then the
 * server's words, and names only what is still not held.
 */
final readonly class GrantOrientation implements ProvenAction
{
    /** The form field of the certifications drawn, by id. */
    public const string CERTIFICATIONS = 'certificationIds';

    /** The form field of the note. */
    public const string NOTE = 'note';

    /**
     * @param  ApiClient  $api  The API.
     * @param  SystemScreenAnswers  $answers  Sends the browser on, through a reauthentication when one is needed.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The person's page and the confirm's.
     */
    public function __construct(
        private ApiClient $api,
        private SystemScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the grants.
     *
     * @param  Request  $request  The form: the certifications drawn, the note and the idempotency key.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $given = $request->input(self::CERTIFICATIONS);
        $ids = array_values(array_filter(is_array($given) ? $given : [], static fn (mixed $id): bool => is_string($id) && $id !== ''));
        $note = FormInput::text($request, self::NOTE);
        $key = FormInput::text($request, IdempotencyKeys::FIELD);

        return $this->answers->carryOut(
            $this,
            $request,
            'grantCertification',
            ['personId' => $personId],
            ['personId' => $personId, 'certificationIds' => $ids, 'note' => $note, 'key' => $key],
            [self::NOTE => $note, IdempotencyKeys::FIELD => $key],
            $this->urls->route('portal.onboarding.orientation.grant', ['personId' => $personId]),
            $this->urls->route('portal.onboarding.person', ['personId' => $personId]),
        );
    }

    /**
     * Grant each certification sent that is still required and not held, in the list's order, stopping
     * at the first refusal. A refusal after some were granted
     * says first what was granted; a reauthentication asked is passed on as it came, for the dialog.
     *
     * @param  array<string, mixed>  $data  `personId`, `certificationIds` (in order), `note` and `key`.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $personId = is_string($data['personId'] ?? null) ? $data['personId'] : '';
        $ids = is_array($data['certificationIds'] ?? null) ? array_values(array_filter($data['certificationIds'], 'is_string')) : [];
        $note = is_string($data['note'] ?? null) ? $data['note'] : '';
        $key = is_string($data['key'] ?? null) ? $data['key'] : '';
        $person = $this->api->readPerson($personId, PersonInclude::CertificationHoldings->value);
        if ($person instanceof Refusal) {
            return $this->refusals->forPerson($person, 'readPerson');
        }
        $required = $this->api->listCertifications(requiredToEnter: true, limit: ShowGrantOrientation::REQUIRED);
        if ($required instanceof Refusal) {
            return $this->refusals->forPerson($required, 'listCertifications');
        }
        $sent = array_flip($ids);
        $ids = array_values(array_filter(array_map(static fn (Certification $certification): string => $certification->id, ShowGrantOrientation::stillToGrant($person, $required)),
            static fn (string $id): bool => isset($sent[$id])));
        if ($ids === []) {
            return new ShownRefusal(RefusalCode::Malformed->value, ShowGrantOrientation::NOTHING_LEFT.' They hold everything entering requires.');
        }
        $granted = [];
        foreach ($ids as $id) {
            $holding = $this->api->grantCertification($personId, new GrantCertificationRequest($id, $note), $key === '' ? null : $key.'.'.$id);
            if ($holding instanceof Refusal) {
                $shown = $this->refusals->forPerson($holding, 'grantCertification');
                $asksToConfirm = in_array($shown->knownCode(), [RefusalCode::ReauthenticationNeeded, RefusalCode::SecondFactorNeeded], true);

                return $granted === [] || $asksToConfirm
                    ? $shown
                    : new ShownRefusal($shown->code, 'Granted: '.OnboardingWords::names($granted).'. '.$shown->message, $shown->fields, $shown->permission);
            }
            $granted[] = $holding->certification->name;
        }

        return OnboardingWords::names($granted).' granted.';
    }
}
