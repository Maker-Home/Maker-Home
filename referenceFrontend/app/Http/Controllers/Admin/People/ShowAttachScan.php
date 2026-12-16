<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/agreement-signatures/{agreementSignatureId}/scan/new`: the form that attaches
 * the scan of an agreement signed on paper that has none yet (docs/design.md AGR-7, setSignatureScan),
 * opened in a modal from the Agreements card of the person's page, where a scan was refused when the
 * paper was recorded. The card offers it only for a signature on paper without a scan, and the API says
 * the rest when the scan is sent. The person is read with their agreements, as the card reads them, for
 * the signature's version tag the form carries ({@see RecordTags}), since the scan is the signature's;
 * a signature the read does not give is drawn with none, and the API answers the scan.
 */
final readonly class ShowAttachScan
{
    /** The page's title. */
    public const string TITLE = 'Attach the scan';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $agreementSignatureId  The signature's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $agreementSignatureId): Response
    {
        $this->access->token();
        $person = $this->pool->readPerson($personId, PersonInclude::Agreements->value)->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $ids = ['personId' => $personId, 'agreementSignatureId' => $agreementSignatureId];

        return new Response($this->views->make('admin.people.attachScan', [
            'back' => $this->urls->route('admin.people.show', ['personId' => $personId, ...OpenedFrom::kept($request)]),
            'action' => $this->urls->route('admin.people.signatureScan.set', [...$ids, ...OpenedFrom::kept($request)]),
            'etag' => RecordTags::forForm($request, AttachScan::FORM, self::signatureTag($person, $agreementSignatureId)),
        ])->render());
    }

    /**
     * The version tag of one of the person's signatures, as the read of their agreements gave it.
     *
     * @param  Person  $person  The person, read with their agreements.
     * @param  string  $agreementSignatureId  The signature's id.
     * @return ?string Null where the read gives no such signature.
     */
    private static function signatureTag(Person $person, string $agreementSignatureId): ?string
    {
        foreach ($person->included?->agreements->items ?? [] as $agreement) {
            foreach ($agreement->signatures as $signature) {
                if ($signature->id === $agreementSignatureId) {
                    return $signature->etag;
                }
            }
        }

        return null;
    }
}
