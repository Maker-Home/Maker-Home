<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/agreementSignatures/{agreementSignatureId}/scan/new`: the form that attaches
 * the scan of an agreement signed on paper that has none yet (docs/design.md AGR-7, setSignatureScan),
 * opened in a modal from the Agreements card of the person's page, where a scan was refused when the
 * paper was recorded. It reads nothing: the card offers it only for a signature on paper without a scan,
 * and the API says the rest when the scan is sent.
 */
final readonly class ShowAttachScan
{
    /** The page's title. */
    public const string TITLE = 'Attach the scan';

    /**
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $agreementSignatureId  The signature's id, from the path.
     */
    public function __invoke(string $personId, string $agreementSignatureId): Response
    {
        $ids = ['personId' => $personId, 'agreementSignatureId' => $agreementSignatureId];

        return new Response($this->views->make('admin.people.attachScan', [
            'back' => $this->urls->route('admin.people.show', ['personId' => $personId]),
            'action' => $this->urls->route('admin.people.signatureScan.set', $ids),
        ])->render());
    }
}
