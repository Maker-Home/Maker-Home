<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\RecoveryCaseDetailList;
use App\ApiClient\RecoveryCaseStanding;
use App\ApiClient\Refusal;
use App\Support\Admin\BillingWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;
use App\Support\Admin\MoneyWords;
use App\Support\Admin\RecoveryWords;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The payments board as it declares itself (docs/design.md ADM-1, PAY-35, listRecoveryCases), every filter
 * shown from the start: where a case stands, Open first, which asks for every open standing with commas
 * between, then each standing; the type of what it is for, a membership or a service; the day it was
 * first due, the last day included ("To") or a preset, so a case more than 30 days overdue is one first due until
 * 31 days back; whether a contact was logged; and whether a hold is in force. Each is shown with the
 * permission the contract names for its field. It has no search, no orders and no report. A case's page
 * steps through it (readRecoveryCaseNeighbors), under the same filters.
 * Its built-in views are Open and one for each standing. The bare address lists every case; each way in
 * to the board, the To recover tab, a form sent from a row and the contact form's way back, opens the Open
 * view ({@see openAddress()}). It asks the API for a page of the list, and for a case's neighbors in it,
 * with the query as the list's reader kept it.
 */
final readonly class RecoveryCaseList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.recoveryCases.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listRecoveryCases';

    /** The name of the built-in view of every open case. */
    public const string OPEN = 'Open';

    /** The standings of an open case, in the order the API's field takes them. */
    private const array OPEN_STANDINGS = [RecoveryCaseStanding::Retrying, RecoveryCaseStanding::WaitingOnMember, RecoveryCaseStanding::WithAdmins];

    /** The standings each with a built-in view of its own, in the order the Views menu offers them. */
    private const array STANDINGS = [RecoveryCaseStanding::WithAdmins, RecoveryCaseStanding::WaitingOnMember, RecoveryCaseStanding::Retrying, RecoveryCaseStanding::Recovered, RecoveryCaseStanding::Ended];

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The address of the Open view.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a case's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminRecoveryServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $standings = [self::openStandings() => self::OPEN];
        $views = [new BuiltInView(self::OPEN, ['standing' => self::openStandings()])];
        foreach (self::STANDINGS as $standing) {
            $standings[$standing->value] = BillingWords::caseStanding($standing);
            $views[] = new BuiltInView(BillingWords::caseStanding($standing), ['standing' => $standing->value]);
        }
        $types = [];
        foreach (RecoveryWords::TYPES as $type) {
            $types[$type->value] = MoneyWords::lineType($type);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            filters: [
                ListFilter::choice('standing', 'Status', $standings, 'readAccount')->shownFromStart(),
                ListFilter::choice('type', 'Type', $types, 'readAccount')->shownFromStart(),
                ListFilter::days('from', 'until', 'First due', 'readAccount')->throughLastDay()->withPreset('datePreset')->shownFromStart(),
                ListFilter::yesOrNo('contacted', 'Contact logged', 'readPerson')->shownFromStart(),
                ListFilter::yesOrNo('held', 'On hold', 'readAccount')->shownFromStart(),
            ],
            views: $views,
        );
    }

    /**
     * The query of the Open view, which the To recover tab carries.
     *
     * @return array<string, string>
     */
    public static function openQuery(): array
    {
        $open = new BuiltInView(self::OPEN, ['standing' => self::openStandings()]);

        return [...$open->query, ListDeclaration::VIEW => $open->key()];
    }

    /**
     * The address of the board's Open view, where each way in to the board leads.
     */
    public function openAddress(): string
    {
        return $this->urls->route(self::ROUTE, self::openQuery());
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): RecoveryCaseDetailList|Refusal
    {
        return $this->api->listRecoveryCases(...self::filters($query), cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a case's neighbors in the list, with the filters the list's address holds.
     *
     * @param  string  $recordId  The case's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readRecoveryCaseNeighbors($recordId, ...self::filters($query));
    }

    /**
     * The list's filters as the address holds them, by the names of the API's fields: the one place a page of
     * the list and a case's neighbors in it both take them from, so the two cannot part.
     *
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return array{standing: ?string, type: ?string, from: ?string, until: ?string, datePreset: ?string, contacted: ?bool, held: ?bool}
     */
    private static function filters(ListQuery $query): array
    {
        return [
            'standing' => $query->get('standing'),
            'type' => $query->get('type'),
            'from' => $query->get('from'),
            'until' => $query->get('until'),
            'datePreset' => $query->preset('datePreset')?->value,
            'contacted' => $query->bool('contacted'),
            'held' => $query->bool('held'),
        ];
    }

    /**
     * Every open standing, with commas between, as the API's field takes them.
     */
    private static function openStandings(): string
    {
        return implode(',', array_map(static fn (RecoveryCaseStanding $standing): string => $standing->value, self::OPEN_STANDINGS));
    }
}
