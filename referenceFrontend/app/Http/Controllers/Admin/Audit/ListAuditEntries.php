<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Audit;

use App\ApiClient\ApiClient;
use App\ApiClient\AuditEntryList;
use App\ApiClient\AuditEntryType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\QueryText;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/audit`: the audit trail searched and read (listAuditEntries, docs/design.md AUD-7, AUD-2):
 * by time, by who did it (a person or an integration key), by the record and its type, by a system
 * setting's key (every value it was given, changed or put back to its default, across the rows that held
 * it), by the person an entry is about (what was done to their record and the records of their own, what
 * they did and what was done for them), by the type of entry, by the operation and by the request, a page
 * at a time by the API's cursor. Each entry shows who
 * did it and through what, where the request came from, and each field's change as its audit class
 * allows. Times are typed and shown in the organization's time zone. Entries are only ever added: the
 * page offers nothing that changes one.
 */
final readonly class ListAuditEntries
{
    /** The query's filters, as the operation names them. */
    public const array FILTERS = ['from', 'to', 'actorPersonId', 'integrationKeyId', 'recordType', 'recordId', 'settingKey', 'type', 'operationId', 'requestId', 'aboutPersonId'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $filters = QueryText::all($request, self::FILTERS);
        $cursor = QueryText::of($request, 'cursor');
        $moments = $this->time->typedMoments($filters, ['from', 'to']);
        $list = $moments instanceof ShownRefusal ? $moments : $this->api->listAuditEntries(
            from: $moments['from'] ?? null,
            to: $moments['to'] ?? null,
            actorPersonId: $filters['actorPersonId'] ?? null,
            integrationKeyId: $filters['integrationKeyId'] ?? null,
            recordType: $filters['recordType'] ?? null,
            recordId: $filters['recordId'] ?? null,
            type: AuditEntryType::tryFrom($filters['type'] ?? ''),
            operationId: $filters['operationId'] ?? null,
            requestId: $filters['requestId'] ?? null,
            aboutPersonId: $filters['aboutPersonId'] ?? null,
            settingKey: $filters['settingKey'] ?? null,
            cursor: $cursor,
        );
        $refused = match (true) {
            $list instanceof ShownRefusal => $list,
            $list instanceof Refusal => $this->refusals->forPerson($list, 'listAuditEntries'),
            default => null,
        };

        return new Response($this->views->make('admin.audit.index', [
            'entries' => $list instanceof AuditEntryList ? $list->items : [],
            'filters' => $filters,
            'types' => AuditEntryType::cases(),
            'listRefusal' => $refused,
            'next' => $list instanceof AuditEntryList && $list->nextCursor !== null ? $this->urls->route('admin.audit', [...$filters, 'cursor' => $list->nextCursor]) : null,
            'first' => $cursor === null ? null : $this->urls->route('admin.audit', $filters),
            'zone' => $this->time->zone(),
        ])->render(), $refused === null ? 200 : AdminAnswers::statusOf($refused));
    }
}
