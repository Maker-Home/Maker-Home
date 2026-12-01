<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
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
use App\Support\Portal\OnboardingFrom;
use App\Support\Portal\OnboardingWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/onboarding/{personId}/grant`: Grant, the last step of a person's onboarding
 * (docs/design.md MEM-22, CERT-15, grantCertification, SEC-59): reads again what the step grants, the
 * certifications the course the page was opened from grants, or with no course what entering requires
 * ({@see ShowGrant::granted()}), and what the person holds, and grants each certification the confirm
 * sent that is still to grant and not held, in the list's order, with the note typed, stopping at the first refusal. An id sent that is
 * neither is left out, so the press grants nothing the tool is not for. Each grant carries a key
 * of its own, the form's key, ".", and the certification's id, so a press sent again grants nothing twice.
 *
 * A grant asks a recent reauthentication: the first call is answered `reauthenticationNeeded` before
 * anything is granted, the dialog that confirms it is you sends the kept form again, and its one
 * reauthentication covers every call. Saved, the browser goes back to where the person's page was opened
 * from, the class's page or the tool's first page, which says "{name} is granted {certification}.": a
 * person who has completed the course is no longer the instructor's to open. Refused, back to the confirm, which says what was granted before the refusal and then the
 * server's words, and names only what is still not held.
 */
final readonly class Grant implements ProvenAction
{
    /** The form field of the certifications drawn, by id. */
    public const string CERTIFICATIONS = 'certificationIds';

    /** The form field of the note. */
    public const string NOTE = 'note';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  SystemScreenAnswers  $answers  Sends the browser on, through a reauthentication when one is needed.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The person's page and the confirm's.
     */
    public function __construct(
        private ApiPool $pool,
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
        $from = OnboardingFrom::query($request);

        return $this->answers->carryOut(
            $this,
            $request,
            'grantCertification',
            ['personId' => $personId],
            ['personId' => $personId, 'certificationIds' => $ids, 'note' => $note, 'key' => $key, 'course' => $from[OnboardingFrom::COURSE] ?? null],
            [self::NOTE => $note, IdempotencyKeys::FIELD => $key],
            $this->urls->route('portal.onboarding.grant', ['personId' => $personId, ...$from]),
            $this->backTo($from),
        );
    }

    /**
     * Where the browser goes once the grant is made: the class's page at its meeting where the person's
     * page was opened from a class, else the tool's first page.
     *
     * @param  array<string, string>  $from  Where the person's page was opened from ({@see OnboardingFrom}).
     */
    private function backTo(array $from): string
    {
        $eventId = $from[OnboardingFrom::CLASS_] ?? null;
        if ($eventId === null) {
            return $this->urls->route('portal.onboarding');
        }
        $meetingId = $from[OnboardingFrom::MEETING] ?? null;

        return $meetingId === null
            ? $this->urls->route('portal.teaching.class', ['eventId' => $eventId])
            : $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]);
    }

    /**
     * Grant each certification sent that the step still grants and the person does not hold, in the
     * list's order, stopping at the first refusal. A refusal after some were granted
     * says first what was granted; a reauthentication asked is passed on as it came, for the dialog.
     *
     * @param  array<string, mixed>  $data  `personId`, `certificationIds` (in order), `note`, `key` and `course`, the course the page was opened from or null.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $personId = is_string($data['personId'] ?? null) ? $data['personId'] : '';
        $ids = is_array($data['certificationIds'] ?? null) ? array_values(array_filter($data['certificationIds'], 'is_string')) : [];
        $note = is_string($data['note'] ?? null) ? $data['note'] : '';
        $key = is_string($data['key'] ?? null) ? $data['key'] : '';
        $courseId = is_string($data['course'] ?? null) ? $data['course'] : null;
        $person = $this->pool->readPerson($personId, PersonInclude::CertificationHoldings->value)->answer();
        if ($person instanceof Refusal) {
            return $this->refusals->forPerson($person, 'readPerson');
        }
        $toGrant = ShowGrant::granted($this->api, $courseId);
        if ($toGrant instanceof Refusal) {
            return $this->refusals->forPerson($toGrant, $courseId === null ? 'listCertifications' : 'readCourse');
        }
        $sent = array_flip($ids);
        $ids = array_values(array_filter(array_column(ShowGrant::stillToGrant($person, $toGrant), 'id'), static fn (string $id): bool => isset($sent[$id])));
        if ($ids === []) {
            return new ShownRefusal(RefusalCode::Malformed->value, ShowGrant::NOTHING_LEFT.($courseId === null ? ' They hold everything entering requires.' : ' They hold everything the course grants.'));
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

        return $person->displayName.' is granted '.OnboardingWords::names($granted).'.';
    }
}
