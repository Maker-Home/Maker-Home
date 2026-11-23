<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Certification;
use App\ApiClient\PersonRequirement;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/certifications/new`: the form that grants a person a certification by
 * hand (docs/design.md CERT-4, grantCertification): the person (readPerson), the certifications to choose
 * from (listCertifications), those not deleted that may be granted by hand, which the API keeps to the
 * ones the caller's limits reach, and the note of what the one-to-one check covered. Opened from a
 * certification's page with `certificationId` in its query, that one is chosen and the form goes back to
 * that page. Two calls. The form carries an idempotency key ({@see IdempotencyKeys}), the one it last sent
 * where that sending's outcome is not known, so a press after an unsure answer grants once.
 *
 * Drawn again after the grant was refused because the person does not meet every requirement (CERT-15),
 * it reads what that certification requires of them (listPersonRequirements) and warns of each they do
 * not have, with what asks it, in place of the refusal, and its Save is Grant anyway, which sends the
 * same form past them ({@see GrantCertification::OVERRIDE}). Drawn again after Grant anyway was refused
 * because the caller may not grant past them, it shows the refusal in the server's words, still lists what
 * is missing, and draws Grant anyway disabled with a few words. Whether a caller may is never worked out
 * here: the server's answer decides. Where the requirements cannot be read, or the person now has them,
 * the refusal is shown as it came and Save is Grant it.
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
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  The certifications' refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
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
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $certifications = $this->api->listCertifications(limit: self::CERTIFICATIONS_READ);
        [$missing, $overrideRefused] = $this->missing($request, $personId);

        return new Response($this->views->make('admin.certifications.grant', [
            'person' => $person,
            'certifications' => $certifications instanceof Refusal ? [] : array_values(array_filter($certifications->items,
                static fn (Certification $one): bool => $one->retiredAt === null && $one->grantedByHand)),
            'certificationsRefusal' => $certifications instanceof Refusal ? $this->refusals->forPerson($certifications, 'listCertifications') : null,
            'chosen' => FormInput::query($request, self::CHOSEN),
            'idempotencyKey' => $this->keys->forForm($request, GrantCertification::FORM),
            'missing' => $missing,
            'overrideRefused' => $overrideRefused,
        ])->render());
    }

    /**
     * What the person does not have of the certification the last sending named, where that sending was
     * refused for it, or Grant anyway was refused; and whether it was Grant anyway that was refused.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     * @return array{0: ?non-empty-list<PersonRequirement>, 1: bool} Null where there is no warning to draw: the sending was not refused so, or what is missing cannot be read, or nothing is.
     */
    private function missing(Request $request, string $personId): array
    {
        $code = FormFaults::fromSession($this->session)->refusalFor(GrantCertification::FORM)?->knownCode();
        $certificationId = $request->old('certificationId');
        $sentPast = $request->old(GrantCertification::OVERRIDE);
        $overrideRefused = $code === RefusalCode::PermissionNotHeld && is_string($sentPast) && $sentPast !== '' && $sentPast === $certificationId;
        if (($code !== RefusalCode::RequirementsNotMet && ! $overrideRefused) || ! is_string($certificationId) || $certificationId === '') {
            return [null, false];
        }
        $requirements = $this->api->listPersonRequirements($personId, $certificationId);
        if ($requirements instanceof Refusal) {
            $this->refusals->forPerson($requirements, 'listPersonRequirements');

            return [null, $overrideRefused];
        }
        $missing = array_values(array_filter($requirements->items, static fn (PersonRequirement $one): bool => ! $one->met));

        return [$missing === [] ? null : $missing, $overrideRefused];
    }
}
