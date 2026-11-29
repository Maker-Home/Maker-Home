<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\CertificationHoldingList as Holdings;
use App\ApiClient\CertificationState;
use App\ApiClient\Refusal;
use App\Support\Admin\CertificationWords;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The holders of one certification, as the list on the certification's page declares itself
 * (docs/design.md ADM-1, CERT-6, listCertificationHoldings): the certification, by its id in the page's
 * path, the filter of the record set elsewhere; then where a holding stands today, shown from the start.
 * The contract names no permission on either. Its report, `certificationHoldingList`, takes the same
 * filters by the same names, so its Views menu holds the saved views of that report made on this
 * certification's page. It has no search, no orders, since the
 * operation takes none, no built-in views and no stepping. It asks the API for a page of the list with the
 * query as the list's reader kept it.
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
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which AdminCertificationsServiceProvider registers.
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
        return $this->api->listCertificationHoldings(
            certificationId: $query->get(self::PARAMETER),
            state: CertificationState::tryFrom($query->get('state') ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }
}
