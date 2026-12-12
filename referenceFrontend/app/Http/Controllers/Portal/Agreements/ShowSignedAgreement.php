<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use App\ApiClient\AgreementSignature;
use App\ApiClient\ApiClient;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\MembershipWords;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\VersionBody;
use App\Support\Portal\VersionFiles;
use App\Support\Portal\VersionPdf;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/profile/agreements/{signatureId}`: one agreement the person signed, opened from their
 * profile to read (docs/design.md POR-9, AGR-1, AGR-2, D297): the title of the version they signed, its
 * number, the day and time they signed it in the organization's time, the name they typed, and the whole
 * text of that version, drawn as that version is drawn ({@see VersionBody}), whether or not it is still
 * the current one. A signature that does not count, typed before the email address was confirmed, says so. It
 * draws no form: signing is the signing page's.
 *
 * Two calls: the person's agreements, which name the signature (`listPersonAgreements`), and the version
 * it signed (`readDocumentVersion`), which its signer always reads, an earlier one included. A signature that is
 * not one of the person's own, or a version the server does not have, is the not-found page; any other
 * refusal is drawn in the server's words.
 */
final readonly class ShowSignedAgreement
{
    /** The title where the page is refused before the agreement's name is known. */
    public const string TITLE = 'Signed agreement';

    /** How a time of day is written. */
    private const string TIME = 'g:i a';

    /**
     * @param  ApiClient  $api  The API, for the version's text.
     * @param  PortalPerson  $person  The person's own agreements.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  Whether a refusal is not-found.
     * @param  OrganizationTime  $time  The moment of the signature, in the organization's time.
     * @param  UrlGenerator  $urls  The profile, the way back.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $signatureId  The signature's id.
     *
     * @throws NotFoundHttpException When the signature is not the person's, or its version is not there.
     */
    public function __invoke(string $signatureId): Response
    {
        $agreements = $this->person->agreements();
        if (! $agreements instanceof PersonAgreementList) {
            return $this->responses->refusedPage($agreements ?? PortalRefusals::unreadable(), 'listPersonAgreements', self::TITLE);
        }
        [$agreement, $signature] = self::find($agreements, $signatureId) ?? throw new NotFoundHttpException;
        $version = $this->api->readDocumentVersion($signature->documentId, (string) $signature->versionNumber);
        if ($version instanceof Refusal) {
            if ($this->refusals->forPerson($version, 'readDocumentVersion')->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return $this->responses->refusedPage($version, 'readDocumentVersion', $agreement->title);
        }
        $signedAt = $signature->signedAt->setTimezone($this->time->zone());

        return new Response($this->views->make('portal.agreements.signed', [
            'title' => $version->title,
            'versionNumber' => $version->number,
            'signedOn' => MembershipWords::day($signedAt->format('Y-m-d')),
            'signedTime' => $signedAt->format(self::TIME),
            'nameAsSigned' => $signature->nameAsSigned,
            'byGuardian' => $signature->guardianPersonId !== null,
            'voided' => $signature->voided,
            'text' => VersionBody::of($version->body, $version->bodyFormat, VersionFiles::ids($version->files), $version->pdf === null ? null : VersionPdf::of($version->documentId, $version->number, $version->title, $version->pdf, true)),
            'files' => VersionFiles::byId($version->files),
            'address' => VersionFiles::url($version->documentId, $version->number),
            'back' => $this->urls->route('portal.profile'),
        ])->render());
    }

    /**
     * The agreement and the signature of it that the id names, among the person's own; null where none is.
     *
     * @param  PersonAgreementList  $agreements  The person's agreements.
     * @param  string  $signatureId  The signature's id.
     * @return array{0: PersonAgreement, 1: AgreementSignature}|null
     */
    private static function find(PersonAgreementList $agreements, string $signatureId): ?array
    {
        foreach ($agreements->items as $agreement) {
            foreach ($agreement->signatures as $signature) {
                if ($signature->id === $signatureId) {
                    return [$agreement, $signature];
                }
            }
        }

        return null;
    }
}
