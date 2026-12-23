<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\CertificationHoldingList as Holdings;
use App\ApiClient\CertificationState;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\CertificationWords;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The holders of one certification, as the list on the certification's page declares itself (ADM-1, CERT-6,
 * listCertificationHoldings): the certification, by its id in the page's path, is the filter of the record
 * set elsewhere, and where a holding stands today is shown from the start. It has no search, no orders and no
 * stepping, since the operation takes none, and no built-in views; its report, `certificationHoldingList`,
 * takes the same filters by the same names, so its Views menu holds the saved views of that report made on
 * this certification's page.
 */
final readonly class CertificationHoldingList
{
    /** The named route of the certification's page, which holds the list. */
    public const string ROUTE = 'admin.certifications.show';

    /** The operation that answers the list. */
    public const string OPERATION = 'listCertificationHoldings';

    /** The route's parameter: the certification's id. */
    public const string PARAMETER = 'certificationId';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'certificationHoldingList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration.
     */
    public static function declaration(): ListDeclaration
    {
        $states = [];
        foreach (CertificationState::cases() as $state) {
            $states[$state->value] = CertificationWords::stateWord($state);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            report: self::REPORT,
            filters: [
                ListFilter::record(self::PARAMETER, 'Certification', null)->setElsewhere(),
                ListFilter::choice('state', 'Status', $states)->shownFromStart(),
            ],
            routeParameters: [self::PARAMETER],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, the certification and its page included.
     */
    public function page(ListQuery $query): Holdings|Refusal
    {
        return $this->ask($query)->answer();
    }

    /**
     * A page of the list, added to the request's pool, as {@see page()} reads it.
     *
     * @param  ListQuery  $query  The list's query, the certification and its page included.
     * @return PendingCall<Holdings>
     */
    public function ask(ListQuery $query): PendingCall
    {
        return $this->pool->listCertificationHoldings(
            certificationId: $query->get(self::PARAMETER),
            state: CertificationState::tryFrom($query->get('state') ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }
}
