<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certification-holdings/{certificationHoldingId}/revoke`: the form that revokes a person's
 * certification with the reason (CERT-9, revokeCertificationHolding): the holding
 * (readCertificationHolding), for whom and what, and the reason. Access to what it gates stops at once. It
 * is opened from the person's page, or from the certification's with `from=certification` in its query,
 * and goes back there. A form's own page: those pages open it in a modal.
 */
final readonly class ShowRevokeCertification
{
    /** The page's title. */
    public const string TITLE = 'Revoke certification';

    /** The query's name, and its value, that say the form was opened from the certification's page. */
    public const array FROM = ['from' => 'certification'];

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose query says whether the form was opened from the certification's page.
     * @param  string  $certificationHoldingId  The holding's id, from the path.
     */
    public function __invoke(Request $request, string $certificationHoldingId): Response
    {
        $this->access->token();
        $holding = $this->pool->readCertificationHolding($certificationHoldingId)->answer();
        if ($holding instanceof Refusal) {
            return $this->pages->refusedPage($holding, 'readCertificationHolding', self::TITLE);
        }

        return new Response($this->views->make('admin.certifications.revoke', [
            'holding' => $holding,
            'fromCertification' => self::fromCertification($request),
        ])->render());
    }

    /**
     * Whether the form was opened from the certification's page.
     *
     * @param  Request  $request  The request.
     */
    public static function fromCertification(Request $request): bool
    {
        return $request->query(array_key_first(self::FROM)) === self::FROM['from'];
    }
}
