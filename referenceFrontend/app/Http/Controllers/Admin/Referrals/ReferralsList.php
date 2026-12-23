<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Referrals;

use App\ApiClient\ApiPool;
use App\ApiClient\ReferralList;
use App\ApiClient\ReferralStatus;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\ReferralWords;

/**
 * The list of referrals as it declares itself (ADM-1, REF-1, REF-2, REF-3, REF-4), read a page at a time
 * with the query as the list's reader kept it.
 *
 * It has no search, no orders, no built-in views, no report and no stepping, since the operation takes none
 * of them.
 */
final readonly class ReferralsList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.referrals';

    /** The operation that answers the list. */
    public const string OPERATION = 'listReferrals';

    /** The address's field of the status. */
    public const string STATUS = 'status';

    /** The address's field of the member who referred. */
    public const string REFERRER = 'referrerId';

    /** The address's field of the person referred. */
    public const string REFERRED = 'referredId';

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
        $statuses = [];
        foreach (ReferralStatus::cases() as $status) {
            $statuses[$status->value] = ReferralWords::status($status);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice(self::STATUS, 'Status', $statuses)->shownFromStart(),
                ListFilter::person(self::REFERRER, 'Referrer')->shownFromStart(),
                ListFilter::person(self::REFERRED, 'Referred person')->shownFromStart(),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): ReferralList|Refusal
    {
        return $this->pool->listReferrals(
            referrerId: $query->get(self::REFERRER),
            referredId: $query->get(self::REFERRED),
            status: $query->get(self::STATUS),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
