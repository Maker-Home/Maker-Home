<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiPool;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\GivenRoleList;
use App\ApiClient\GivenRoleStatus;
use App\ApiClient\IntegrationKeyList;
use App\ApiClient\PendingCall;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\RoleLimitChoices;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Roles\ShellAccess;
use App\Support\Admin\Roles\UnreadableAnswer;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/holdings`: the report of every admin with their roles, when each holding ends and
 * when it was last used, so powers nobody uses can be taken back (docs/design.md PRM-8), a page at a time.
 * An answer the page cannot read is shown as the refusal `unexpected`, never as an error page. The holdings
 * are drawn from what their list declares ({@see GivenRolesList}): its address is read by the list's reader,
 * and over the cards stands the list's bar ({@see ListBars}) with Role and Status, sent by its Apply, then
 * Clear all; a role's page leads here with Role set. An address the reader had to mend is answered with a
 * redirect to the address as mended, keeping the cursors of the other cards.
 *
 * Under the holdings, for a person the API says may read the settings, who has a shell on the server
 * (R132): every holder of the global admin permission now, read page by page to the end, ticked where
 * the setting `shellAccessPersonIds` names them, and apart those it names who are not among them. Each of
 * those is asked about by their own permissions (`listPersonPermissions`): one the API answers as no
 * longer holding the permission is shown as such, and one it does not answer for this viewer (R129) is
 * shown as not among the system admins shown to them. The changed ticks are saved by a holder of
 * `changeSetting` (SaveShellAccess). A refusal of the setting or of the holders is shown in that
 * card alone.
 *
 * Beside them, the other powers that reach past a role (PRM-8, PRM-12): for a person the API says may
 * read the keys, the keys not revoked that read personal data and those that have outlived their maker
 * (`listIntegrationKeys` with `readsPersonalData` and with `outlivesMaker`). Each list is the API's answer as it gives it, a page at a time under a cursor
 * of its own, and a refusal of one is shown in its card alone. For a person the API says may see
 * certification holdings, every holding of a certification that carries permissions
 * (`listCertificationHoldings` with `carriesPermissions`, PRM-8), with the person, the certification, until
 * when it counts and its last use, ten at a time.
 *
 * Above the others, the card Roles stopped by training (PRM-7): the holdings the API answers as stopped
 * (`listGivenRoles` with `status=stopped`), ten at a time, each with the certification that does not count
 * for its holder. In both lists a holding says each certification its role needs that the holder lacks
 * now, so a system admin's role that keeps working says it too, and where one is due for renewal the day
 * it stops (App\Support\Admin\Roles\GivenRoleNeeds). In both lists a holding says what it is limited to
 * (PRM-5), named from the areas, courses or mailing lists the page reads, each once and only where a holding
 * on the page is limited to one of its type ({@see RoleLimitChoices::forHoldings()}).
 */
final readonly class ListGivenRoles
{
    /** How many holders one page of the shell card's read asks for: the largest page a list gives (SEC-48). */
    private const int PAGE = 200;

    /** The most pages of holders, or of one person's permissions, the shell card reads, so one view's cost is bounded. */
    private const int MOST_PAGES = 20;

    /** The most people apart from the holders the shell card asks about one by one; the rest are shown as not shown to the viewer. */
    private const int MOST_ASKED = 50;

    /** The query field of the cursor of the keys that read personal data. */
    public const string READING_KEYS_CURSOR = 'readingKeysCursor';

    /** The query field of the cursor of the keys that have outlived their maker. */
    public const string OUTLIVING_KEYS_CURSOR = 'outlivingKeysCursor';

    /** The query field of the cursor of the holdings of certifications that carry permissions. */
    public const string CERTIFICATION_HOLDINGS_CURSOR = 'certificationHoldingsCursor';

    /** How many holdings of certifications that carry permissions one page shows. */
    private const int CERTIFICATION_HOLDINGS_PAGE = 10;

    /** The query field of the cursor of the roles stopped by training. */
    public const string STOPPED_CURSOR = 'stoppedCursor';

    /** How many roles stopped by training one page shows. */
    private const int STOPPED_PAGE = 10;

    /** The part Save the list redraws in place (public/assets/parts.js): the card of who has a shell on the server. */
    public const string SHELL = 'shellAccess';

    /** The form of who has command-line access, whose refusal it draws at its top. */
    public const string SHELL_FORM = 'shellAccessForm';

    /** The query fields of the other cards' pages, which the list's reader does not read and a mended address keeps. */
    private const array CARD_CURSORS = [self::READING_KEYS_CURSOR, self::OUTLIVING_KEYS_CURSOR, self::CERTIFICATION_HOLDINGS_CURSOR, self::STOPPED_CURSOR];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  What the signed-in person may do, which offers the shell card.
     * @param  RefusalsForPeople  $refusals  A refusal in one card, as the card shows it.
     * @param  RoleLimitChoices  $limits  The records the holdings are limited to, by which each is named.
     * @param  Factory  $views  Blade.
     * @param  GivenRolesList  $list  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private RoleLimitChoices $limits,
        private Factory $views,
        private GivenRolesList $list,
        private ListRegistry $lists,
        private ListBars $bars,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters, the list's cursor and the other cards' cursors in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(GivenRolesList::ROUTE, GivenRolesList::OPERATION);
        $cards = array_intersect_key($request->query->all(), array_flip(self::CARD_CURSORS));
        $asked = array_diff_key($request->query->all(), $cards);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $asked));
        $mended = $this->bars->mended($list, $asked, $query, null);
        if ($mended !== null) {
            $cards = array_filter($cards, static fn (mixed $value): bool => is_string($value) && $value !== '');

            return new RedirectResponse($cards === [] ? $mended : $mended.(str_contains($mended, '?') ? '&' : '?').http_build_query($cards), 303);
        }
        // Who is calling, alone; then the holdings and what their bar reads, together with the organization.
        $this->person->token();
        $this->bars->ask($list, $query);
        try {
            $holdings = $this->list->page($query);
        } catch (UnexpectedAnswer $failure) {
            $holdings = UnreadableAnswer::of($failure);
        }
        if ($holdings instanceof Refusal) {
            return $this->answers->refusedPage($holdings, 'listGivenRoles', 'Who has which role');
        }

        // Once the holdings are given, every card's read, together.
        $askedStopped = $this->pool->listGivenRoles(status: GivenRoleStatus::Stopped, cursor: FormInput::query($request, self::STOPPED_CURSOR), limit: self::STOPPED_PAGE, returnTotalSize: true);
        $askedShell = $this->person->mayCall('readSetting') ? $this->pool->readSetting(ShellAccess::SETTING) : null;
        $mayReadKeys = $this->person->mayCall('listIntegrationKeys');
        $askedReadingKeys = $mayReadKeys ? $this->askKeys(true, null, FormInput::query($request, self::READING_KEYS_CURSOR)) : null;
        $askedOutlivingKeys = $mayReadKeys ? $this->askKeys(null, true, FormInput::query($request, self::OUTLIVING_KEYS_CURSOR)) : null;
        $askedCertificationHoldings = $this->person->mayCall('listCertificationHoldings')
            ? $this->pool->listCertificationHoldings(carriesPermissions: true, cursor: FormInput::query($request, self::CERTIFICATION_HOLDINGS_CURSOR), limit: self::CERTIFICATION_HOLDINGS_PAGE, returnTotalSize: true) : null;
        $bar = $this->bars->bar($list, $query);
        $stopped = $this->stopped($askedStopped);
        $shell = $askedShell === null ? null : $this->shellAccess($askedShell);

        return new Response($this->views->make('admin.roles.holdings', [
            'holdings' => $holdings,
            'bar' => $bar,
            'filtered' => $query->withoutPage() !== [],
            'stopped' => $stopped,
            'limits' => $this->limits->forHoldings([...$holdings->items, ...($stopped instanceof GivenRoleList ? $stopped->items : [])]),
            'shell' => $shell,
            'readingKeys' => $askedReadingKeys === null ? null : $this->keys($askedReadingKeys),
            'outlivingKeys' => $askedOutlivingKeys === null ? null : $this->keys($askedOutlivingKeys),
            'mayChangeShell' => $this->person->mayCall('changeSetting'),
            'certificationHoldings' => $askedCertificationHoldings === null ? null : $this->certificationHoldings($askedCertificationHoldings),
        ])->render());
    }

    /**
     * One page of the holdings the API answers as stopped, since a certification their role needs does
     * not count for their holder, or the refusal of the read.
     *
     * @param  PendingCall<GivenRoleList>  $asked  The page, asked with the list's own cursor, from the page's query.
     */
    private function stopped(PendingCall $asked): GivenRoleList|ShownRefusal
    {
        try {
            $stopped = $asked->answer();
        } catch (UnexpectedAnswer $failure) {
            $stopped = UnreadableAnswer::of($failure);
        }

        return $stopped instanceof Refusal ? $this->refusals->forPerson($stopped, 'listGivenRoles') : $stopped;
    }

    /**
     * Who has a shell, or the refusal of either read it is made from.
     *
     * @param  PendingCall<Setting>  $asked  The setting of who has a shell, asked.
     */
    private function shellAccess(PendingCall $asked): ShellAccess|ShownRefusal
    {
        try {
            $listed = $asked->answer();
        } catch (UnexpectedAnswer $failure) {
            $listed = UnreadableAnswer::of($failure);
        }
        if ($listed instanceof Refusal) {
            return $this->refusals->forPerson($listed, 'readSetting');
        }
        $holders = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            try {
                $read = $this->pool->listPermissionHolders(PermissionKey::SystemGlobalAdmin->value, $cursor, self::PAGE)->answer();
            } catch (UnexpectedAnswer $failure) {
                $read = UnreadableAnswer::of($failure);
            }
            if ($read instanceof Refusal) {
                return $this->refusals->forPerson($read, 'listPermissionHolders');
            }
            $holders = [...$holders, ...$read->items];
            $cursor = $read->nextCursor;
            if ($cursor === null) {
                break;
            }
        }
        $noLonger = [];
        foreach (array_slice(ShellAccess::apart($holders, ShellAccess::listedIds($listed->value)), 0, self::MOST_ASKED) as $personId) {
            if ($this->holdsNoLonger($personId)) {
                $noLonger[] = $personId;
            }
        }

        return ShellAccess::of($holders, $listed->value, $noLonger, $listed->etag);
    }

    /**
     * Whether the API answers, for this viewer, that a person holds the global admin permission no
     * longer: false where it does not answer about them at all (a person they may not name, R129), where
     * the answer cannot be read, and where they hold it.
     *
     * @param  string  $personId  The person, as the shell list names them.
     */
    private function holdsNoLonger(string $personId): bool
    {
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            try {
                $read = $this->pool->listPersonPermissions($personId, $cursor, self::PAGE)->answer();
            } catch (UnexpectedAnswer) {
                return false;
            }
            if ($read instanceof Refusal) {
                return false;
            }
            foreach ($read->items as $held) {
                if ($held->permission === PermissionKey::SystemGlobalAdmin->value) {
                    return false;
                }
            }
            $cursor = $read->nextCursor;
            if ($cursor === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * One page of the keys not revoked that read personal data, or of those that have outlived their
     * maker, or the refusal of the read.
     *
     * @param  ?bool  $readsPersonalData  True for the keys that read personal data; null for either.
     * @param  ?bool  $outlivesMaker  True for the keys that have outlived their maker; null for either.
     * @param  ?string  $cursor  The list's own cursor, from the page's query.
     * @return PendingCall<IntegrationKeyList>
     */
    private function askKeys(?bool $readsPersonalData, ?bool $outlivesMaker, ?string $cursor): PendingCall
    {
        return $this->pool->listIntegrationKeys(revoked: false, readsPersonalData: $readsPersonalData, outlivesMaker: $outlivesMaker, cursor: $cursor, returnTotalSize: true);
    }

    /**
     * The page of keys asked, or the refusal of the read.
     *
     * @param  PendingCall<IntegrationKeyList>  $asked  The page, asked ({@see askKeys()}).
     */
    private function keys(PendingCall $asked): IntegrationKeyList|ShownRefusal
    {
        try {
            $keys = $asked->answer();
        } catch (UnexpectedAnswer $failure) {
            $keys = UnreadableAnswer::of($failure);
        }

        return $keys instanceof Refusal ? $this->refusals->forPerson($keys, 'listIntegrationKeys') : $keys;
    }

    /**
     * One page of the holdings of certifications that carry permissions, or the refusal of the read.
     *
     * @param  PendingCall<CertificationHoldingList>  $asked  The page, asked with the list's own cursor, from the page's query.
     */
    private function certificationHoldings(PendingCall $asked): CertificationHoldingList|ShownRefusal
    {
        try {
            $holdings = $asked->answer();
        } catch (UnexpectedAnswer $failure) {
            $holdings = UnreadableAnswer::of($failure);
        }

        return $holdings instanceof Refusal ? $this->refusals->forPerson($holdings, 'listCertificationHoldings') : $holdings;
    }
}
