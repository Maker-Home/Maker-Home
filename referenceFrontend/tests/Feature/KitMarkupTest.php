<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Admin\Events\PricingLevelForm;
use App\Support\Admin\FormFaults;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ViewMarkup;
use Tests\TestCase;

/**
 * The kit draws a button, a field, a status, an alert and the notice, and every page has a head
 * (docs/codingStandards.md, Pages). Every view is walked, its comments removed, and each is read for
 * what it writes by hand that a component draws:
 * - `notice`: a done line, or a refusal that names no form, drawn by a view and not by `<x-notices>` in
 *   the shell: the include admin.shared.done, the components that drew one, or an element marked
 *   data-mh-notice that is not `<x-refusal>`;
 * - `button`: a `<button>`, an element of the class btn, or an input that sends a form, not `<x-button>`;
 * - `field`: an input a person fills in, a select or a textarea, not `<x-field>`;
 * - `badge`: an element of the class badge, not `<x-status>`;
 * - `alert`: an element of the class alert, not `<x-alert>` or `<x-refusal>`;
 * - `head`: a page, a view that opens a layout and is not a box of the modal (`<x-modal-page>`, or a box
 *   that stays in the modal and draws its head with `<x-modal-header>`), with no `<x-page-header>` (or
 *   `<x-record-head>`, the head of a record's page that is its form); or any page that writes an `h1` by
 *   hand, outside those heads;
 * - `buttonPlace`: a button of a page that stands outside the page's head, a card, a row, a tab or a
 *   form, or a sample in a part of the kit's group pages (<x-kit.part>). Only a page is read for this: a
 *   view a page includes stands wherever the page puts it.
 * - `dropdown`: a menu that drops down from a button, drawn by hand and not by `<x-dropdown>`: a
 *   `<summary>` of the class btn or mh-pill, or one that holds the chevron icon, whatever its class but a
 *   card's header that folds its card open in place, and
 *   the kit's class dropdown-menu anywhere but the search box's results. A script under public/assets that
 *   writes a class of the menus once drawn by hand ({@see self::MENU_CLASSES_GONE}) fails it too.
 * - `format`: a moment or a day written in words by hand, a `->format(` of a view outside the kit's
 *   components whose format is not one a machine reads (DATE_ATOM, DateTimeInterface::ATOM, Y-m-d), where
 *   `<x-moment>` or the day's helper (App\Support\Admin\MembershipWords::day()) draws it; or a number by
 *   `number_format`, where App\Support\Admin\SystemWords::number() or count() writes it.
 * A component's own view is not read for the markup it is, and a theme page of the component pages
 * (kit/theme/) not for the theme's own buttons, fields, badges, alerts and menus, which it shows as the
 * theme draws them; its head and its buttons' places are held as any page's.
 *
 * What breaks a rule today is named in {@see NOT_MOVED}, each list in order. A view named there that now
 * keeps the rule fails the test, so each list only shrinks.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class KitMarkupTest extends TestCase
{
    /**
     * The views that draw by hand what the kit draws, for each rule, each list in order.
     *
     * @var array<string, list<string>>
     */
    private const array NOT_MOVED = [
        'notice' => [
            'admin/courses/show.blade.php',
            'admin/events/show.blade.php',
            'components/refusal.blade.php',
        ],
        'button' => [
            'admin/events/listings/card.blade.php',
            'admin/events/repeatFields.blade.php',
            'admin/money/paymentSettings/index.blade.php',
            'admin/people/identityChecksCard.blade.php',
            'components/calendar/event.blade.php',
            'components/confirm-action.blade.php',
            'components/list-bar/pill.blade.php',
            'components/modal-page.blade.php',
            'components/permitted-action.blade.php',
            'components/stepping.blade.php',
            'components/tour/start.blade.php',
            'devBar/callPart.blade.php',
            'events/linkRow.blade.php',
            'features/badge/badge-dialog.blade.php',
            'features/events/roster/sheet.blade.php',
            'features/onboarding/onboarding/step.blade.php',
            'features/permissions/permissions/info.blade.php',
            'features/permissions/permissions/row.blade.php',
            'hardware/tablet/sign.blade.php',
            'kit/tour.blade.php',
            'portal/classes/index.blade.php',
            'portal/referrals/show.blade.php',
            'portal/registrations/calendarFeed.blade.php',
            'public/events/nonmemberSide.blade.php',
        ],
        'field' => [
            'admin/announcements/fields.blade.php',
            'admin/broadcasts/fields.blade.php',
            'admin/certifications/fields.blade.php',
            'admin/clients/registered.blade.php',
            'admin/courses/rosterScopeFields.blade.php',
            'admin/documents/carriedFields.blade.php',
            'admin/documents/textFields.blade.php',
            'admin/events/facts.blade.php',
            'admin/events/listings/card.blade.php',
            'admin/events/listings/choices.blade.php',
            'admin/events/listings/defaults.blade.php',
            'admin/events/rangeChoice.blade.php',
            'admin/events/repeatFields.blade.php',
            'admin/hardware/credentialTypeTicks.blade.php',
            'admin/hooks/hookChoices.blade.php',
            'admin/hooks/secret.blade.php',
            'admin/instructorPay/approved.blade.php',
            'admin/keys/made.blade.php',
            'admin/keys/networks.blade.php',
            'admin/memberships/planAreasFields.blade.php',
            'admin/money/paymentSettings/index.blade.php',
            'admin/roles/fields.blade.php',
            'admin/roles/holdings.blade.php',
            'admin/settings/index.blade.php',
            'admin/shared/eventAccessFields.blade.php',
            'admin/shared/eventAccessUnlock.blade.php',
            'admin/shared/profileFieldInput.blade.php',
            'admin/store/assign.blade.php',
            'admin/store/listedFields.blade.php',
            'admin/taskLists/settings.blade.php',
            'events/completion.blade.php',
            'events/linkRow.blade.php',
            'features/permissions/permissions/all.blade.php',
            'features/permissions/permissions/box.blade.php',
            'features/permissions/permissions/row.blade.php',
            'features/permissions/permissions/single.blade.php',
            'features/permissions/permissions/toolbar.blade.php',
            'portal/classes/times.blade.php',
            'portal/notifications/edit.blade.php',
            'portal/referrals/show.blade.php',
            'portal/registrations/calendarFeed.blade.php',
            'portal/secondFactors/setUp.blade.php',
            'portal/security/made.blade.php',
            'portal/security/show.blade.php',
            'portal/teaching/pay/show.blade.php',
            'public/events/attendees.blade.php',
            'public/lists/manage.blade.php',
        ],
        'badge' => [
            'admin/audit/index.blade.php',
            'admin/courses/index.blade.php',
            'admin/courses/show.blade.php',
            'admin/directorySyncs/index.blade.php',
            'admin/documents/carriedList.blade.php',
            'admin/documents/index.blade.php',
            'admin/events/index.blade.php',
            'admin/hardware/index.blade.php',
            'admin/home/index.blade.php',
            'admin/imports/show.blade.php',
            'admin/noShows/tables.blade.php',
            'admin/plugins/index.blade.php',
            'admin/reports/show.blade.php',
            'admin/roles/index.blade.php',
            'components/tabs.blade.php',
            'features/permissions/permissions/card.blade.php',
            'features/permissions/permissions/single.blade.php',
            'kit/registerParts.blade.php',
            'portal/classes/index.blade.php',
            'portal/security/show.blade.php',
        ],
        'alert' => [],
        'format' => [],
        'head' => [
            'kit/sketch.blade.php',
            'kit/sketches/badge.blade.php',
            'portal/badge/show.blade.php',
            'portal/classes/course.blade.php',
            'public/home.blade.php',
        ],
        // A row of links that unfolds its own fields, a row of <x-repeater>: no list drops from it.
        'dropdown' => [
            'events/linkRow.blade.php',
        ],
        'buttonPlace' => [
            'admin/certifications/find.blade.php',
            'admin/closures/index.blade.php',
            'admin/courses/findInstructor.blade.php',
            'admin/events/attendance.blade.php',
            'admin/events/findInstructor.blade.php',
            'admin/events/findRegistrant.blade.php',
            'admin/home/index.blade.php',
            'admin/instructorPay/payment.blade.php',
            'admin/instructorPay/recordPayment.blade.php',
            'admin/instructorPay/void.blade.php',
            'admin/lists/findPerson.blade.php',
            'admin/money/payments/show.blade.php',
            'admin/people/find.blade.php',
            'admin/refused.blade.php',
            'admin/reports/views.blade.php',
            'admin/taskLists/findAssignee.blade.php',
            'confirmLink/refused.blade.php',
            'kit/inPlace.blade.php',
            'kit/inPlaceGuests.blade.php',
            'kit/shell.blade.php',
            'kit/sketch.blade.php',
            'portal/classes/course.blade.php',
            'portal/membership/review.blade.php',
            'portal/notifications/texts.blade.php',
            'portal/onboarding/grant.blade.php',
            'portal/onboarding/person.blade.php',
            'portal/store/keep.blade.php',
            'portal/teaching/card.blade.php',
            'portal/teaching/rosterChooser.blade.php',
            'public/donate/show.blade.php',
            'public/join/plan.blade.php',
            'public/join/purchase.blade.php',
            'signIn/nothingToFinish.blade.php',
            'signIn/refused.blade.php',
            'signIn/secondFactor/stopped.blade.php',
            'signIn/signOutNotFinished.blade.php',
        ],
    ];

    /**
     * The component views that are the kit's own markup for a rule, by the rule.
     *
     * @var array<string, list<string>>
     */
    private const array KIT = [
        'notice' => ['components/notices.blade.php'],
        'button' => ['components/button.blade.php', 'components/chips.blade.php', 'components/dropdown.blade.php', 'components/dropdown/item.blade.php', 'components/popover/button.blade.php'],
        'field' => ['components/choices.blade.php', 'components/choose-file.blade.php', 'components/field.blade.php', 'components/list-bar.blade.php', 'components/list-bar/choices.blade.php', 'components/search-box.blade.php', 'components/combobox.blade.php', 'components/time-before.blade.php'],
        'badge' => ['components/status.blade.php'],
        'alert' => ['components/alert.blade.php', 'components/refusal.blade.php', 'components/notices.blade.php'],
        'format' => [],
        'head' => [],
        'buttonPlace' => [],
        'dropdown' => ['components/confirm-action.blade.php', 'components/dropdown.blade.php', 'components/menu/group.blade.php'],
    ];

    /** The folder of the views that draw the theme's own elements, with the theme's own markup: the theme's pages of the component pages. */
    private const string THEME = 'kit/theme/';

    /**
     * The rules a theme page keeps by drawing the theme's own markup, which the kit's components wrap
     * elsewhere: each element is shown as the theme draws it. Its head, the place of its buttons, its
     * notices and its formats are held as any page's are.
     *
     * @var list<string>
     */
    private const array THEME_RULES = ['button', 'field', 'badge', 'alert', 'dropdown'];

    /** The one view, other than the dropdown's own, that draws the kit's class dropdown-menu: the search box's results, no button's list. */
    private const string SEARCH_RESULTS = 'components/search-box.blade.php';

    /**
     * The classes of the menus once drawn by hand, which no script writes now.
     *
     * @var list<string>
     */
    private const array MENU_CLASSES_GONE = ['mh-account__menu', 'mh-bar__divider', 'mh-bar__heading', 'mh-bar__list', 'mh-bar__menu', 'mh-onboarding__more-acts', 'mh-record-head__item', 'mh-record-head__list', 'mh-record-head__more', 'mh-record-head__rule', 'mh-theme-menu__list'];

    /** The views and components that draw a done line of their own. */
    private const string NOTICE_DRAWERS = '/@include\(\s*[\'"]admin\.shared\.done[\'"]|<x-admin\.flash\b|<x-admin\.feedback\b|<x-admin-notices\b/';

    /**
     * The tags that hold a button where it may stand: a head, a card, a row (a combobox's among them), a tab and a form,
     * and an entry of the component pages, a component's or a theme element's, which shows a button as a sample wherever it stands.
     *
     * @var list<string>
     */
    private const array PLACES = ['x-page-header', 'x-record-head', 'x-list-bar', 'x-card', 'tr', 'li', 'x-tabs', 'x-tab-panel', 'form', 'x-modal-page', 'x-confirm-action', 'x-repeater', 'x-table', 'x-combobox.row', 'x-kit.part', 'x-kit.element'];

    /**
     * The classes that make an element a place a button may stand.
     *
     * @var list<string>
     */
    private const array PLACE_CLASSES = ['mh-page-header', 'card', 'card-header', 'card-body', 'card-footer', 'card-actions', 'list-group-item', 'tab-pane'];

    /** A view's includes, each by the view's dotted name. */
    private const string INCLUDES = '/@include(?:If|When|Unless)?\(\s*(?:[^\'"()]*,\s*)?[\'"]([\w.-]+)[\'"]/';

    /** The formats a view may give `->format(`: the ones a machine reads, never words for a person. */
    private const string MACHINE_FORMAT = '/^(?:\\\\?DateTimeInterface::ATOM|DATE_ATOM|\'Y-m-d\'|\'Y-m-d\\\\TH:i:s\\\\Z\')$/';

    /** The elements that hold nothing, and so never hold a button. */
    private const string VOID = '/^(?:area|base|br|col|embed|hr|img|input|link|meta|source|track|wbr)$/';

    public function test_every_view_draws_through_the_kit_what_the_kit_draws(): void
    {
        $found = $this->walk(ViewMarkup::views(resource_path('views')));

        foreach (self::NOT_MOVED as $rule => $notMoved) {
            $sorted = $notMoved;
            sort($sorted);
            $this->assertSame($sorted, array_values(array_unique($notMoved)), "The list {$rule} of NOT_MOVED is in order, each view once.");
            $this->assertSame([], array_values(array_diff($found[$rule], $notMoved)), "Each of these breaks the rule {$rule}: draw it through the kit.");
            $this->assertSame([], array_values(array_diff($notMoved, $found[$rule])), "Each of these keeps the rule {$rule} now: take it out of NOT_MOVED.");
        }
        foreach (glob(public_path('assets/*.js')) ?: [] as $script) {
            $script = (string) file_get_contents($script);
            foreach (self::MENU_CLASSES_GONE as $gone) {
                $this->assertDoesNotMatchRegularExpression('/(?<![\w-])'.preg_quote($gone, '/').'(?![\w-])/', $script, "A script writes {$gone}, a class of a menu once drawn by hand: write the classes of <x-dropdown>.");
            }
        }
    }

    public function test_the_check_finds_each_thing_drawn_by_hand_and_passes_the_kit(): void
    {
        $byHand = $this->walk(['byHand.blade.php' => ViewMarkup::withoutComments(<<<'BLADE'
            <x-layouts.admin title="People">
                @include('admin.shared.done')
                <span class="badge bg-green">Active</span>
                <div class="alert alert-info" role="status">{{ $line }}</div>
                <button type="button" class="btn">Edit</button>
                <form method="post"><input type="text" name="name"><button>Save</button></form>
                <details><summary class="btn">More</summary><div class="dropdown-menu"><a class="dropdown-item" href="/">Duplicate</a></div></details>
            </x-layouts.admin>
            BLADE)]);
        $handTitle = $this->walk([
            'handTitle.blade.php' => '<x-layouts.admin title="People"><x-page-header title="People" /><h1 class="h2">People</h1></x-layouts.admin>',
            'box.blade.php' => '<x-layouts.admin title="Find"><section class="mh-modal-page" data-mh-modal-body><x-modal-header title="Find a person" id="findTitle" /></section></x-layouts.admin>',
        ]);
        $theme = $this->walk(['kit/theme/sample.blade.php' => ViewMarkup::withoutComments(<<<'BLADE'
            <x-layouts.admin title="Components">
                <x-kit.element element="themeBadge"><span class="badge">New</span><div class="alert alert-info">A line</div><button class="btn">Edit</button><input class="form-control" aria-label="Name"></x-kit.element>
                <button class="btn">Outside</button>
            </x-layouts.admin>
            BLADE)]);
        $plainSummary = $this->walk(['bare.blade.php' => '<details><summary>Views<x-icon name="chevron-down" /></summary><div>{{ $list }}</div></details>']);
        $kit = $this->walk(['kit.blade.php' => ViewMarkup::withoutComments(<<<'BLADE'
            <x-layouts.admin title="People">
                {{-- <button class="btn badge alert">A comment is not read</button> --}}
                <x-page-header title="People"><x-slot:actions><a class="btn" href="{{ $add->href() }}">New person</a></x-slot:actions></x-page-header>
                <x-card title="Details" id="details"><x-status tone="success">Active</x-status><x-alert tone="info">A line</x-alert></x-card>
                <form method="post"><input type="hidden" name="_token"><x-field form="f" field="name" label="Name" /><button>Save</button></form>
                <x-card title="Record" id="record"><x-dropdown label="More" align="end"><x-dropdown.item :href="$duplicate">Duplicate</x-dropdown.item><x-dropdown.divider /><x-confirm-action item id="d" label="Delete" title="Delete it?" confirm="Delete" :action="$delete" /></x-dropdown></x-card>
                <details><summary class="card-header">Details</summary><p>{{ $key }}</p></details>
            </x-layouts.admin>
            BLADE)]);

        foreach (['notice', 'button', 'field', 'badge', 'alert', 'head', 'buttonPlace', 'dropdown'] as $rule) {
            $this->assertSame(['byHand.blade.php'], $byHand[$rule], "The view by hand breaks the rule {$rule}.");
        }
        $formats = $this->walk([
            'day.blade.php' => '<td>{{ $signedAt->setTimezone($zone)->format(\'j M Y\') }}</td>',
            'count.blade.php' => '<td>{{ number_format($rows) }}</td>',
            'machine.blade.php' => '<input type="hidden" name="shown" value="{{ $at->format(DATE_ATOM) }}"><td><x-moment :at="$at" /></td>',
            'components/calendar/day.blade.php' => '<span>{{ $date->format(\'j\') }}</span>',
        ]);
        $this->assertSame(['day.blade.php', 'count.blade.php'], $formats['format'], 'A day or a number written by hand breaks the rule format; a machine\'s format and the kit\'s own components keep it.');
        $this->assertSame(['handTitle.blade.php'], $handTitle['head'], 'A page that writes an h1 by hand breaks the rule head, whatever head it draws too; a box of the modal headed by <x-modal-header> keeps it.');
        $this->assertSame(['bare.blade.php'], $plainSummary['dropdown'], 'A menu written again with a bare summary breaks the rule dropdown by its chevron.');
        $this->assertSame(['head' => ['kit/theme/sample.blade.php'], 'buttonPlace' => ['kit/theme/sample.blade.php']], array_filter($theme), 'A theme page draws the theme\'s own markup, and keeps its head and its buttons\' places as any page does.');
        $this->assertSame(['button' => ['kit.blade.php']], array_filter($kit), 'A view of the kit breaks only the rule of the button it still draws by hand.');
    }

    public function test_a_repeater_given_columns_draws_one_head_and_a_tbody_for_each_row_and_for_its_template(): void
    {
        $blank = PricingLevelForm::BLANK;
        $html = (string) $this->blade('<x-repeater name="pricingLevels" thing="pricing level" :rows="$rows" :blank="$blank" row="admin.shared.pricingLevelRow" testid="levelRow" :columns="[\'Level and description\' => \'text\', \'Member\' => \'money\', \'Seats\' => \'count\']" :with="$with" />', [
            'rows' => [0 => ['name' => 'Regular'] + $blank, 1 => ['name' => 'Kit'] + $blank],
            'blank' => $blank,
            'with' => ['form' => 'course', 'faults' => new FormFaults, 'currency' => 'USD', 'taxChoices' => null],
        ]);
        $template = (int) strpos($html, '<template');
        $rows = substr($html, 0, $template);

        $this->assertSame(1, substr_count($html, '<thead>'), 'The head is drawn once.');
        $this->assertMatchesRegularExpression('#<th scope="col" class="mh-repeater-table__col--money">Member</th>.*<th scope="col" class="mh-repeater-table__col--actions"><span class="visually-hidden">Actions</span></th>#s', $html, 'The component adds the column of Remove, its heading for a screen reader alone.');
        $this->assertSame(2, preg_match_all('#<tbody data-mh-repeater-row\s+data-testid="levelRow"#', $rows), 'Each row is a <tbody>.');
        $this->assertSame(1, substr_count(substr($html, $template), '<tbody data-mh-repeater-row'), 'The template holds one <tbody>.');
        $this->assertSame(3, preg_match_all('#<td class="mh-repeater-table__actions"><button[^>]*data-mh-repeater-remove>Remove</button>\s*</td>#', $html), 'Remove is the last cell of each row.');
    }

    public function test_a_repeater_with_no_rows_draws_none_and_add_alone_with_the_template_add_copies(): void
    {
        $html = (string) $this->blade('<x-repeater name="children" thing="child" :rows="[]" :blank="[]" row="public.events.childRow" :with="$with" />', ['with' => ['faults' => new FormFaults]]);
        $template = (int) strpos($html, '<template');

        $this->assertSame(0, preg_match_all('#data-mh-repeater-row(?!s)#', substr($html, 0, $template)), 'With none, no row is drawn.');
        $this->assertSame(1, preg_match_all('#data-mh-repeater-row(?!s)#', substr($html, $template)), 'The template holds the empty row Add copies.');
        $this->assertStringContainsString('data-mh-repeater-next="0"', $html, 'The first row added takes the first place.');
        $this->assertMatchesRegularExpression('#value="add children" formnovalidate data-mh-repeater-add>\+ Add child</button>#', $html, 'Under the rows, + Add alone.');
    }

    /**
     * The views that break each rule, each list in order.
     *
     * @param  array<string, string>  $views  The views, by path, their comments removed.
     * @return array<string, list<string>>
     */
    private function walk(array $views): array
    {
        $found = array_fill_keys(array_keys(self::NOT_MOVED), []);
        foreach ($views as $path => $blade) {
            $tags = ViewMarkup::tags($blade);
            $broken = [
                'notice' => preg_match(self::NOTICE_DRAWERS, $blade) === 1,
                'button' => false,
                'field' => false,
                'badge' => false,
                'alert' => false,
                'format' => $this->formatsByHand($path, $blade),
                'head' => false,
                'buttonPlace' => false,
                'dropdown' => preg_match('/(?<![\w-])dropdown-menu(?![\w-])/', $blade) === 1 && $path !== self::SEARCH_RESULTS,
            ];
            $page = false;
            $formPage = false;
            $headed = false;
            $handTitle = false;
            foreach ($tags as $tag) {
                if ($tag['closing']) {
                    continue;
                }
                $page = $page || str_starts_with($tag['name'], 'x-layouts.');
                $formPage = $formPage || in_array($tag['name'], ['x-modal-page', 'x-modal-header'], true);
                $handTitle = $handTitle || $tag['name'] === 'h1';
                $headed = $headed || in_array($tag['name'], ['x-page-header', 'x-record-head'], true);
                $classes = ViewMarkup::classes($tag['attributes']);
                $broken['notice'] = $broken['notice'] || ($tag['name'] !== 'x-refusal' && preg_match('/(?<![\w-])data-mh-notice(?![\w-])/', $tag['attributes']) === 1);
                $broken['button'] = $broken['button'] || $this->isHandButton($tag['name'], $tag['attributes'], $classes);
                $broken['field'] = $broken['field'] || $this->isHandField($tag['name'], $tag['attributes']);
                $broken['badge'] = $broken['badge'] || in_array('badge', $classes, true);
                $broken['alert'] = $broken['alert'] || in_array('alert', $classes, true);
                $broken['dropdown'] = $broken['dropdown'] || ($tag['name'] === 'summary' && $this->isHandMenu($blade, $tag, $classes));
            }
            $page = $page && ! str_starts_with($path, 'components/') && ! str_starts_with($path, 'features/');
            $broken['head'] = $page && ($handTitle || (! $formPage && ! $headed && ! $this->includesHead($blade, $views, 3)));
            $broken['buttonPlace'] = $page && $this->buttonOutsideItsPlaces($tags);
            foreach ($broken as $rule => $breaks) {
                if ($breaks && ! in_array($path, self::KIT[$rule], true) && ! (str_starts_with($path, self::THEME) && in_array($rule, self::THEME_RULES, true))) {
                    $found[$rule][] = $path;
                }
            }
        }

        return $found;
    }

    /**
     * Whether a view writes a moment, a day or a number in words by hand: a `->format(` outside the kit's
     * components with a format no machine reads, or `number_format` anywhere.
     *
     * @param  string  $path  The view's path.
     * @param  string  $blade  The view's source, its comments removed.
     */
    private function formatsByHand(string $path, string $blade): bool
    {
        if (preg_match('/(?<![\w$>])number_format\s*\(/', $blade) === 1) {
            return true;
        }
        if (str_starts_with($path, 'components/') || str_starts_with($path, 'features/')) {
            return false;
        }
        preg_match_all('/->format\(\s*([^()]*?)\s*\)/', $blade, $formats);
        foreach ($formats[1] as $format) {
            if (preg_match(self::MACHINE_FORMAT, $format) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a view draws a page's head through a view it includes, to a depth.
     *
     * @param  string  $blade  The view's source.
     * @param  array<string, string>  $views  Every view, by path.
     * @param  int  $depth  How many includes deep to look.
     */
    private function includesHead(string $blade, array $views, int $depth): bool
    {
        preg_match_all(self::INCLUDES, $blade, $included);
        foreach ($included[1] as $name) {
            $view = $views[str_replace('.', '/', $name).'.blade.php'] ?? '';
            if (str_contains($view, '<x-page-header') || ($depth > 1 && $this->includesHead($view, $views, $depth - 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a tag is a button written by hand: a `<button>`, an element of the class btn, or an input
     * that sends a form.
     *
     * @param  string  $name  The tag's name.
     * @param  string  $attributes  Its attributes.
     * @param  list<string>  $classes  Its classes.
     */
    private function isHandButton(string $name, string $attributes, array $classes): bool
    {
        if ($name === 'button' || in_array('btn', $classes, true)) {
            return ! str_starts_with($name, 'x-');
        }
        $type = ViewMarkup::attribute($attributes, 'type');

        return $name === 'input' && $type !== null && in_array(strtolower($type['value']), ['submit', 'button', 'reset', 'image'], true);
    }

    /**
     * Whether a `<summary>` opens a menu drawn by hand: it is of the class btn or mh-pill, or it holds
     * the chevron icon, whatever its class, but a card's header (card-header): a card that folds open in
     * place, under which no list drops.
     *
     * @param  string  $blade  The view's source, its comments removed.
     * @param  array{name: string, attributes: string, closing: bool, selfClosing: bool, start: int, end: int}  $tag  The summary's opening tag.
     * @param  list<string>  $classes  Its classes.
     */
    private function isHandMenu(string $blade, array $tag, array $classes): bool
    {
        if (array_intersect(['btn', 'mh-pill'], $classes) !== []) {
            return true;
        }
        if (in_array('card-header', $classes, true)) {
            return false;
        }
        $close = strpos($blade, '</summary>', $tag['end']);

        return str_contains(substr($blade, $tag['end'], $close === false ? null : $close - $tag['end']), 'chevron-down');
    }

    /**
     * Whether a tag is a field written by hand: an input a person fills in, a select or a textarea.
     *
     * @param  string  $name  The tag's name.
     * @param  string  $attributes  Its attributes.
     */
    private function isHandField(string $name, string $attributes): bool
    {
        if ($name === 'select' || $name === 'textarea') {
            return true;
        }
        $type = ViewMarkup::attribute($attributes, 'type');

        return $name === 'input' && ! in_array(strtolower($type['value'] ?? 'text'), ['hidden', 'submit', 'button', 'reset', 'image'], true);
    }

    /**
     * Whether a page draws a button outside its head, a card, a row, a tab and a form.
     *
     * @param  list<array{name: string, attributes: string, closing: bool, selfClosing: bool, start: int, end: int}>  $tags  The page's tags.
     */
    private function buttonOutsideItsPlaces(array $tags): bool
    {
        /** @var list<array{string, bool}> $open The open elements, each with whether it is a place. */
        $open = [];
        foreach ($tags as $tag) {
            if ($tag['closing']) {
                for ($at = count($open) - 1; $at >= 0; $at--) {
                    if ($open[$at][0] === $tag['name']) {
                        $open = array_slice($open, 0, $at);
                        break;
                    }
                }

                continue;
            }
            $classes = ViewMarkup::classes($tag['attributes']);
            $button = $this->isHandButton($tag['name'], $tag['attributes'], $classes) || in_array($tag['name'], ['x-button', 'x-permitted-action', 'x-confirm-action'], true);
            if ($button && ! in_array(true, array_column($open, 1), true)) {
                return true;
            }
            if (! $tag['selfClosing'] && preg_match(self::VOID, $tag['name']) !== 1) {
                $open[] = [$tag['name'], in_array($tag['name'], self::PLACES, true) || array_intersect($classes, self::PLACE_CLASSES) !== []];
            }
        }

        return false;
    }
}
