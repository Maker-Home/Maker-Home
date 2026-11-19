<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use App\ApiClient\AgreementSigner;
use App\ApiClient\ApiClient;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MembershipWords;
use App\Support\Portal\AgreementDays;
use App\Support\Portal\MinorSignatures;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/agreements/{agreementKey}/versions/{versionNumber}`: the page of its own that signs an
 * agreement, the liability waiver among them (docs/design.md AGR-2, AGR-5, `readAgreementVersion`,
 * `listPersonAgreements`): the whole text, as long as it is, drawn as plain text, one paragraph a line,
 * and at its foot the name the person types as they sign it and one button. It says that it is signed once
 * and kept on their profile. Where the person is current in it already it says so, with the day, and
 * draws no form; where a newer version has taken effect it opens that one. A person current by an earlier
 * version, whom the current one asks to sign again by a day (AGR-3), is drawn the current version's text
 * and form, with the day they signed and the day they must sign by, so that they can sign ahead of it. It comes back to where it was
 * opened from ({@see AgreementReturn}). A person under 18 signs their own part here, and the page says a
 * parent or guardian signs it too (AGR-8, {@see MinorSignatures}); where their own part is signed and only
 * the parent or guardian's is left, it says so and draws no form.
 *
 * A version or an agreement that is not there is the not-found page; any other refusal of the text is
 * drawn in the server's words. Where the person's agreements cannot be read, the page still draws the
 * text and the form, under a plain title.
 */
final readonly class ShowSignAgreement
{
    /** The title where the person's agreements could not be read for the agreement's name. */
    public const string PLAIN_TITLE = 'Agreement to sign';

    /** What the page of a person under 18 adds. */
    public const string GUARDIAN_TOO = 'A parent or guardian signs this too.';

    /** What it says where their own part is signed and the parent or guardian's is not. */
    public const string OWN_SIGNED = 'You have signed your part. A parent or guardian has not signed yet.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  The person's agreements, for the name and whether they have signed.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  Whether a refusal is not-found.
     * @param  IdempotencyKeys  $keys  The key of the page's form.
     * @param  OrganizationTime  $time  The day a signature was given, in the organization's time.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The way back, and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private OrganizationTime $time,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's request, which may name the event to come back to.
     * @param  string  $agreementKey  The agreement's key.
     * @param  string  $versionNumber  The version's number.
     *
     * @throws NotFoundHttpException When the server has no such version to give.
     */
    public function __invoke(Request $request, string $agreementKey, string $versionNumber): Response|RedirectResponse
    {
        $back = AgreementReturn::of($request);
        $version = $this->api->readAgreementVersion($agreementKey, $versionNumber);
        if ($version instanceof Refusal) {
            if ($this->refusals->forPerson($version, 'readAgreementVersion')->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return $this->answers->refusedPage($version, 'readAgreementVersion', self::PLAIN_TITLE);
        }
        $standing = $this->standing($agreementKey);
        if (! $version->current && $standing !== null && $standing->currentVersionNumber !== $version->number) {
            return new RedirectResponse($this->urls->route('portal.agreements.sign', ['agreementKey' => $agreementKey, 'versionNumber' => $standing->currentVersionNumber, ...$back->carried()]), 303);
        }
        $lines = preg_split('/\R/u', $version->text) ?: [];
        $current = $standing !== null && $standing->current;
        $ahead = $current && $version->current && $standing->signAgainBy !== null;
        $signedOn = $current ? AgreementDays::signedOn($standing, $this->time->zone()) : null;
        $minor = $standing !== null && MinorSignatures::isMinors($standing);

        return new Response($this->views->make('portal.agreements.sign', [
            'title' => $standing->name ?? self::PLAIN_TITLE,
            'paragraphs' => array_values(array_filter(array_map(trim(...), $lines), static fn (string $line): bool => $line !== '')),
            'signedOn' => $ahead ? null : $signedOn,
            'signAhead' => $ahead ? ['signedOn' => $signedOn, 'by' => MembershipWords::day($standing->signAgainBy)] : null,
            'minor' => $minor,
            'ownSigned' => $minor && ! $current && ! MinorSignatures::stillToSign($standing, AgreementSigner::Person),
            'back' => $back->address($this->urls),
            'backLabel' => $back->label(),
            'carried' => $back->carried(),
            'action' => $this->urls->route('portal.agreements.signature', ['agreementKey' => $agreementKey, 'versionNumber' => $version->number]),
            'key' => $this->keys->forForm($request, SignAgreement::FORM),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * Where the person stands in the agreement, as their list of agreements says; null where it cannot
     * be read or does not name it.
     *
     * @param  string  $agreementKey  The agreement's key.
     */
    private function standing(string $agreementKey): ?PersonAgreement
    {
        $agreements = $this->person->agreements();
        if (! $agreements instanceof PersonAgreementList) {
            return null;
        }
        foreach ($agreements->items as $agreement) {
            if ($agreement->agreementKey === $agreementKey) {
                return $agreement;
            }
        }

        return null;
    }
}
