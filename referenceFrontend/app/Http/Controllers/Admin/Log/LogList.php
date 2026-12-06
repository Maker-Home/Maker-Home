<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Log;

use App\ApiClient\ApiPool;
use App\ApiClient\LogEntryList;
use App\ApiClient\LogLevel;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Words;

/**
 * The system log as it declares itself (docs/design.md ADM-1, LOG-4, listLogEntries): the days a line was
 * written in, each sent as the moment it begins in the organization's time zone, from the first and before
 * the second; the level, a line of that level and above; the request; and the person who did it, all
 * shown from the start; and, under Add filter, one line by its own id, as a line's time links to it, and
 * the errors of one fingerprint, as the count of an item of the system faults queue links to them. It
 * has no search, no orders, no report and no stepping, since the operation takes no search or order and
 * the server has no report of it and no read of a line's neighbors, and it has no built-in views. The
 * contract names no permission on any of its filters. It asks the API for a page of the list with the
 * query as the list's reader kept it.
 */
final readonly class LogList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.log';

    /** The operation that answers the list. */
    public const string OPERATION = 'listLogEntries';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the filters is in.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $time,
    ) {}

    /**
     * The list's declaration, which AdminLogServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $levels = [];
        foreach (LogLevel::cases() as $level) {
            $levels[$level->value] = Words::of($level).' and above';
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::days('from', 'to', 'When')->asMoments()->withPreset('datePreset')->shownFromStart(),
                ListFilter::choice('level', 'Level', $levels)->shownFromStart(),
                ListFilter::text('requestId', 'Request id')->shownFromStart(),
                ListFilter::text('personId', 'Done by')->shownFromStart(),
                ListFilter::text('id', 'Line id'),
                ListFilter::text('fingerprint', 'Fingerprint'),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): LogEntryList|Refusal
    {
        $zone = $this->time->zone();

        return $this->pool->listLogEntries(
            from: $query->moment('from', $zone),
            to: $query->moment('to', $zone),
            datePreset: $query->preset('datePreset')?->value,
            requestId: $query->get('requestId'),
            personId: $query->get('personId'),
            id: $query->get('id'),
            fingerprint: $query->get('fingerprint'),
            level: LogLevel::tryFrom($query->get('level') ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
