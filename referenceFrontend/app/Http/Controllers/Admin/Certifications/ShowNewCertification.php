<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications/new`: a new certification's page (docs/design.md CERT-1, CERT-6, CERT-15, D317),
 * drawn by the certification's own view with no certification, from the same field views in the same
 * sections: Details, Requirements, Documents, none chosen, and App permissions granted, carrying nothing.
 * Only its holders, and a document written for it, wait until it is made. Its head has Back alone to the list of certifications and Create where Save stands, and
 * no More and no Discard; Create can be pressed from the start. Its form carries an idempotency key
 * ({@see IdempotencyKeys}), and is sent as a page to {@see CreateCertification}, which leads to the new
 * certification's page. Which groups are open is {@see CertificationScreen}'s.
 */
final readonly class ShowNewCertification
{
    /**
     * @param  CertificationScreen  $screen  What the form opens and offers.
     * @param  IdempotencyKeys  $keys  The form's key.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CertificationScreen $screen,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $drawn = $this->screen->drawn(null, $request);

        return new Response($this->views->make('admin.certifications.show', [
            'certification' => null,
            'steps' => Steps::backAlone($this->urls->route(CertificationList::ROUTE), ShowCertification::BACK_TO),
            'fromList' => [],
            'etag' => null,
            ...$drawn,
            'saveWhyOff' => $drawn['open']['fields'] ? null : NoPermission::WORDS,
            'fieldsDrawn' => null,
            'othersSaved' => null,
            'idempotencyKey' => $this->keys->forForm($request, CreateCertification::FORM),
            'programChannels' => [],
            'holders' => null,
            'bar' => null,
            'cursor' => null,
            'holdersKept' => [],
            'zone' => null,
        ])->render());
    }
}
