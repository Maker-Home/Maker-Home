<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications/{certificationId}/documents`: Choose documents, the form that sets the
 * documents a certification carries (docs/design.md CNT-7, CERT-1, readCertification, listDocuments): a
 * tick for every document not deleted that the person may read, those it carries first in its order and the
 * rest by title ({@see CarriedDocuments}). A holder finds them on its card among their certifications. Which
 * of them a steward may choose is the server's to answer, on the save. A form's own page, which the
 * certification's page opens in a modal, as its Edit is.
 */
final readonly class ShowCertificationDocuments
{
    /** The page's title where it is refused. */
    public const string TITLE = 'Choose documents';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  CarriedDocuments  $documents  The documents to choose from.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The certification's page and where the form is sent.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private CarriedDocuments $documents,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): Response
    {
        $certification = $this->api->readCertification($certificationId);
        if ($certification instanceof Refusal) {
            return $this->pages->refusedPage($certification, 'readCertification', self::TITLE);
        }

        return new Response($this->views->make('admin.documents.choose', [
            'name' => $certification->name,
            'back' => $this->urls->route('admin.certifications.show', ['certificationId' => $certificationId]),
            'action' => $this->urls->route('admin.certifications.documents.change', ['certificationId' => $certificationId]),
            'signedInOrder' => false,
            'rows' => $this->documents->rows($certification->documents, $request),
            'etag' => RecordTags::forForm($request, CarriedDocuments::FORM, $certification->etag),
        ])->render());
    }
}
