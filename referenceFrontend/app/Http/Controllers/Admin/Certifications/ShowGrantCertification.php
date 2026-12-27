<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\PendingCall;
use App\ApiClient\PersonRequirement;
use App\ApiClient\PersonRequirementList;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\WholeList;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/certifications/new`: the form that grants a person a certification by hand
 * (CERT-4, CERT-15, grantCertification).
 *
 * The person is read for their name alone: where the read is refused for a missing permission the form names
 * "this person" and nothing else of them, since an admin may grant who may not see the person and the server
 * decides the grant, and any other refusal of the read draws the refusal page. The certifications offered are
 * those not deleted that the API gives the caller; opened from a certification's page with `certificationId`
 * in its query, that one is chosen and the form goes back to that page. The form carries an idempotency key
 * ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not known, so a press after
 * an unsure answer grants once. Drawn again after a grant was refused for requirements not met, it reads what
 * that certification requires of the person (listPersonRequirements) and warns of each they do not have, with
 * what asks it, in place of the refusal, and its Save is Grant anyway, which sends the same form past them
 * ({@see GrantCertification::OVERRIDE}); drawing it leaves the offer in the session that lets that sending
 * carry the override ({@see GrantCertification::offer()}). After Grant anyway was sent with an outcome not
 * known, it shows the refusal, warns again and offers Grant anyway again, so a press repeats the sending with
 * the same key; after Grant anyway was refused to the caller, it shows the refusal in the server's words,
 * still lists what is missing, and draws Grant anyway disabled with a few words. Whether a caller may is
 * never worked out here: the server's answer decides. Where the requirements cannot be read, or the person
 * now has them, the refusal is shown as it came and Save is Grant it.
 */
final readonly class ShowGrantCertification
{
    /** The page's title. */
    public const string TITLE = 'Grant certification';

    /** The query's name of the certification chosen to start with. */
    public const string CHOSEN = 'certificationId';

    /** What Grant anyway, drawn disabled, says to a caller the server refused it to. */
    public const string NO_OVERRIDE = 'You can\'t grant past missing requirements.';

    /** How many certifications are offered: the largest page the API gives. */
    private const int CERTIFICATIONS_READ = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  The certifications' refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the certification chosen in its query, and what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $askedPerson = $this->pool->readPerson($personId);
        $askedCertifications = $this->pool->listCertifications(limit: self::CERTIFICATIONS_READ);
        $person = $askedPerson->answer();
        if ($person instanceof Refusal && $person->error->code !== RefusalCode::PermissionMissing->value) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $certifications = $askedCertifications->answer();
        $warning = $this->warning($request, $personId);
        if ($warning['anywayFor'] !== null && ! $warning['overrideRefused']) {
            GrantCertification::offer($this->session, $personId, $warning['anywayFor']);
        }

        return new Response($this->views->make('admin.certifications.grant', [
            'personId' => $personId,
            'personName' => $person instanceof Refusal ? null : $person->displayName,
            'certifications' => $certifications instanceof Refusal ? [] : array_values(array_filter($certifications->items,
                static fn (Certification $one): bool => $one->retiredAt === null)),
            'certificationsRefusal' => $certifications instanceof Refusal ? $this->refusals->forPerson($certifications, 'listCertifications') : null,
            'chosen' => FormInput::query($request, self::CHOSEN),
            'idempotencyKey' => $this->keys->forForm($request, GrantCertification::FORM),
        ] + $warning)->render());
    }

    /**
     * The warning the form is drawn with after its last sending: what the person does not have of the
     * certification that sending named, and which certification Grant anyway is drawn for. There is one
     * where a plain grant was refused for missing requirements and the read names some; where Grant anyway
     * was sent and its outcome is not known, so a press repeats it; and where Grant anyway was refused to
     * the caller. The override field comes back with the form only from a sending that carried it.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     * @return array{missing: ?non-empty-list<PersonRequirement>, anywayFor: ?string, overrideRefused: bool, refusalReplaced: bool} What is missing, null where nothing is or it cannot be read; the certification Grant anyway is drawn for, null for Grant it; whether the server refused Grant anyway to the caller; and whether the warning stands in place of the refusal.
     */
    private function warning(Request $request, string $personId): array
    {
        $none = ['missing' => null, 'anywayFor' => null, 'overrideRefused' => false, 'refusalReplaced' => false];
        $code = FormFaults::fromSession($this->session)->refusalFor(GrantCertification::FORM)?->knownCode();
        $certificationId = $request->old('certificationId');
        if (! is_string($certificationId) || $certificationId === '') {
            return $none;
        }
        $sentPast = $request->old(GrantCertification::OVERRIDE) === $certificationId;
        $overrideRefused = $sentPast && $code === RefusalCode::PermissionNotHeld;
        $unsure = $sentPast && IdempotencyKeys::keepsKey($code);
        if ($code !== RefusalCode::RequirementsNotMet && ! $overrideRefused && ! $unsure) {
            return $none;
        }
        $requirements = WholeList::every($this->pool->listPersonRequirements($personId, $certificationId), fn (string $cursor): PendingCall => $this->pool->listPersonRequirements($personId, $certificationId, cursor: $cursor), static fn (PersonRequirementList $page): array => [$page->items, $page->nextCursor]);
        $missing = null;
        if ($requirements instanceof Refusal) {
            $this->refusals->forPerson($requirements, 'listPersonRequirements');
        } else {
            $unmet = array_values(array_filter($requirements, static fn (PersonRequirement $one): bool => ! $one->met));
            $missing = $unmet === [] ? null : $unmet;
        }

        return [
            'missing' => $missing,
            'anywayFor' => $missing !== null || $overrideRefused || $unsure ? $certificationId : null,
            'overrideRefused' => $overrideRefused,
            'refusalReplaced' => $missing !== null && $code === RefusalCode::RequirementsNotMet,
        ];
    }
}
