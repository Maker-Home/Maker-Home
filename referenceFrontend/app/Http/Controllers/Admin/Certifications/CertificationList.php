<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\CertificationList as Certifications;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of certifications as it declares itself (docs/design.md ADM-1, CERT-1, listCertifications): the
 * search by name; whether a certification is required to enter and whether it carries permissions, shown
 * from the start; whether it requires an ID check, under Add filter; each yes or no. It has no orders,
 * since the operation takes no `sort`, no built-in views and no stepping. Its report, `certificationList`,
 * takes its search and its filters by the same names, so its Views menu holds the person's own saved views
 * and those others share, and Export runs it. The contract names no permission on any filter. It asks the
 * API for a page of the list with the query as the list's reader kept it.
 */
final readonly class CertificationList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.certifications.index';

    /** The report of this list, which takes its search and its filters by the same names. */
    public const string REPORT = 'certificationList';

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
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: 'listCertifications',
            report: self::REPORT,
            search: ListFilter::text('search', 'Name'),
            filters: [
                ListFilter::yesOrNo('requiredToEnter', 'Required to enter')->shownFromStart(),
                ListFilter::yesOrNo('carriesPermissions', 'Carries permissions')->shownFromStart(),
                ListFilter::yesOrNo('requiresIdentityCheck', 'Requires an ID check'),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Certifications|Refusal
    {
        return $this->api->listCertifications(
            search: $query->get('search'),
            requiredToEnter: $query->bool('requiredToEnter'),
            carriesPermissions: $query->bool('carriesPermissions'),
            requiresIdentityCheck: $query->bool('requiresIdentityCheck'),
            cursor: $query->get(ListDeclaration::CURSOR),
        );
    }
}
