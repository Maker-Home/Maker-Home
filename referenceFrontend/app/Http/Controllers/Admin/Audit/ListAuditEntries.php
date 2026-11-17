<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Audit;

use App\ApiClient\ApiClient;
use App\ApiClient\AuditEntryList;
use App\ApiClient\AuditEntryType;
use App\ApiClient\Decode;
use App\ApiClient\Refusal;
use App\ApiClient\SavedView;
use App\Http\Controllers\Admin\Reports\ListViews;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\QueryText;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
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
 * page offers nothing that changes one. Its header offers Saved views and Export of the report
 * `auditTrail` ({@see REPORT}), which takes every filter by the same name, a time as the moment it names.
 * Opened with one of the caller's views of it ({@see ListViews::VIEW}), it reads the view and goes to the
 * list with the view's filters.
 */
final readonly class ListAuditEntries
{
    /** The query's filters, as the operation names them. */
    public const array FILTERS = ['from', 'to', 'actorPersonId', 'integrationKeyId', 'recordType', 'recordId', 'settingKey', 'type', 'operationId', 'requestId', 'aboutPersonId'];

    /** The report that takes this list's filters. */
    public const string REPORT = 'auditTrail';

    /** The filters that are a time typed on the page and a moment in the report. */
    private const array MOMENTS = ['from', 'to'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  ListViews  $listViews  The saved view the list is opened with.
     * @param  Session  $session  The browser's session, which holds the refusal of an export.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private ListViews $listViews,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $view = $this->listViews->opened($request, self::REPORT, 'Audit trail');
        if ($view instanceof Response) {
            return $view;
        }
        if ($view instanceof SavedView) {
            return new RedirectResponse($this->urls->route('admin.audit', $this->ofReport($view->parameters)), 303);
        }
        $filters = QueryText::all($request, self::FILTERS);
        $cursor = QueryText::of($request, 'cursor');
        $moments = $this->time->typedMoments($filters, self::MOMENTS);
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
            'reportFilters' => self::forReport($filters, $moments),
            'faults' => FormFaults::fromSession($this->session),
        ])->render(), $refused === null ? 200 : AdminAnswers::statusOf($refused));
    }

    /**
     * The list's filters as the report takes them: a time as the moment it names, and left out where the
     * page cannot read it.
     *
     * @param  array<string, string>  $filters  The list's filters, as typed.
     * @param  array<string, \DateTimeImmutable>|ShownRefusal  $moments  The times typed, read.
     * @return array<string, string>
     */
    private static function forReport(array $filters, array|ShownRefusal $moments): array
    {
        $given = array_diff_key($filters, array_flip(self::MOMENTS));
        foreach (is_array($moments) ? $moments : [] as $name => $moment) {
            $given[$name] = Decode::moment($moment);
        }

        return $given;
    }

    /**
     * A view's filters, as the report takes them, written as this list's query: a moment as the time it
     * is typed in the organization's time zone.
     *
     * @param  array<string, string>  $parameters  The view's parameters.
     * @return array<string, string>
     */
    private function ofReport(array $parameters): array
    {
        $query = array_intersect_key($parameters, array_flip(self::FILTERS));
        foreach (self::MOMENTS as $name) {
            $moment = isset($query[$name]) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $query[$name]) : false;
            unset($query[$name]);
            if ($moment !== false) {
                $query[$name] = $this->time->forField($moment);
            }
        }

        return $query;
    }
}
