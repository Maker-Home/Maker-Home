<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\RecoveryCaseDetailList;
use App\ApiClient\RecoveryCaseStanding;
use App\ApiClient\Refusal;
use App\Support\Admin\BillingWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\MoneyWords;
use App\Support\Admin\RecoveryWords;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The payments board as it declares itself (docs/design.md ADM-1, PAY-35, listRecoveryCases), every filter
 * shown from the start: where a case stands, Open first, which asks for every open standing with commas
 * between, then each standing; the type of what it is for, a membership or a service; the day it was
 * first due, the last day included ("To") or a preset, so a case more than 30 days overdue is one first due until
 * 31 days back; whether a contact was logged; and whether a hold is in force. Each is shown with the
 * permission the contract names for its field. It has no search, no orders, no report and no stepping.
 * Its built-in views are Open and one for each standing. The bare address lists every case; each way in
 * to the board, the To recover tab, a form sent from a row and the contact form's way back, opens the Open
 * view ({@see openAddress()}). It asks the API for a page of the list with the query as the list's
 * reader kept it.
 */
final readonly class RecoveryCaseList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.recoveryCases.index';

    /** The name of the built-in view of every open case. */
    public const string OPEN = 'Open';

    /** The standings of an open case, in the order the API's field takes them. */
    private const array OPEN_STANDINGS = [RecoveryCaseStanding::Retrying, RecoveryCaseStanding::WaitingOnMember, RecoveryCaseStanding::WithAdmins];

    /** The standings each with a built-in view of its own, in the order the Views menu offers them. */
    private const array STANDINGS = [RecoveryCaseStanding::WithAdmins, RecoveryCaseStanding::WaitingOnMember, RecoveryCaseStanding::Retrying, RecoveryCaseStanding::Recovered, RecoveryCaseStanding::Ended];

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The address of the Open view.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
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
            operation: 'listRecoveryCases',
            filters: [
                ListFilter::choice('standing', 'Status', $standings, PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView)->shownFromStart(),
                ListFilter::choice('type', 'Type', $types, PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView)->shownFromStart(),
                ListFilter::days('from', 'until', 'First due', PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView)->throughLastDay()->withPreset('datePreset')->shownFromStart(),
                ListFilter::yesOrNo('contacted', 'Contact logged', PermissionKey::MembersPersonView)->shownFromStart(),
                ListFilter::yesOrNo('held', 'On hold', PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView)->shownFromStart(),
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
        return $this->api->listRecoveryCases(
            standing: $query->get('standing'),
            type: $query->get('type'),
            from: $query->get('from'),
            until: $query->get('until'),
            datePreset: $query->preset('datePreset'),
            contacted: $query->bool('contacted'),
            held: $query->bool('held'),
            cursor: $query->get(ListDeclaration::CURSOR),
        );
    }

    /**
     * Every open standing, with commas between, as the API's field takes them.
     */
    private static function openStandings(): string
    {
        return implode(',', array_map(static fn (RecoveryCaseStanding $standing): string => $standing->value, self::OPEN_STANDINGS));
    }
}
