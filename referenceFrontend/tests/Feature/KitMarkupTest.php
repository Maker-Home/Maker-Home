<?php

declare(strict_types=1);

namespace Tests\Feature;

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
 * - `head`: a page, a view that opens a layout and is not a form's own page, with no `<x-page-header>`
 *   (or `<x-record-head>`, the head of a record's page that is its form);
 * - `buttonPlace`: a button of a page that stands outside the page's head, a card, a row, a tab or a
 *   form. Only a page is read for this: a view a page includes stands wherever the page puts it.
 * A component's own view is not read for the markup it is.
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
            'admin/events/show.blade.php',
            'admin/money/paymentSettings/index.blade.php',
            'admin/people/identityChecksCard.blade.php',
            'admin/settings/show.blade.php',
            'components/badge-dialog.blade.php',
            'components/calendar/event.blade.php',
            'components/confirm-action.blade.php',
            'components/list-bar.blade.php',
            'components/list-bar/pill.blade.php',
            'components/modal-page.blade.php',
            'components/onboarding/step.blade.php',
            'components/open-link.blade.php',
            'components/permissions/info.blade.php',
            'components/permissions/row.blade.php',
            'components/permitted-action.blade.php',
            'components/record-head.blade.php',
            'components/roster/row.blade.php',
            'components/roster/sheet.blade.php',
            'components/stepping.blade.php',
            'components/theme-choice.blade.php',
            'components/theme-menu.blade.php',
            'components/tour/again.blade.php',
            'components/tour/start.blade.php',
            'devBar/callPart.blade.php',
            'events/linkRow.blade.php',
            'hardware/tablet/sign.blade.php',
            'kit/sketchParts.blade.php',
            'kit/sketches/visitorHome.blade.php',
            'kit/tour.blade.php',
            'portal/classes/index.blade.php',
            'portal/payments/show.blade.php',
            'portal/referrals/show.blade.php',
            'portal/registrations/calendarFeed.blade.php',
            'public/events/nonmemberSide.blade.php',
        ],
        'field' => [
            'admin/announcements/fields.blade.php',
            'admin/broadcasts/form.blade.php',
            'admin/certifications/form.blade.php',
            'admin/clients/registered.blade.php',
            'admin/courses/fields.blade.php',
            'admin/courses/rosterScopeFields.blade.php',
            'admin/documents/carriedFields.blade.php',
            'admin/documents/form.blade.php',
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
            'admin/queues/settings.blade.php',
            'admin/roles/fields.blade.php',
            'admin/roles/holdings.blade.php',
            'admin/sessions/made.blade.php',
            'admin/settings/index.blade.php',
            'admin/shared/eventAccessFields.blade.php',
            'admin/shared/eventAccessUnlock.blade.php',
            'admin/shared/profileFieldInput.blade.php',
            'admin/store/assign.blade.php',
            'admin/store/listedFields.blade.php',
            'components/permissions/all.blade.php',
            'components/permissions/box.blade.php',
            'components/permissions/row.blade.php',
            'components/permissions/single.blade.php',
            'components/permissions/toolbar.blade.php',
            'components/photo-field.blade.php',
            'events/completion.blade.php',
            'events/linkRow.blade.php',
            'hardware/tablet/class.blade.php',
            'kit/inPlace.blade.php',
            'portal/classes/times.blade.php',
            'portal/membership/people.blade.php',
            'portal/notifications/edit.blade.php',
            'portal/profile/detailsFields.blade.php',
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
            'admin/documents/versions.blade.php',
            'admin/events/index.blade.php',
            'admin/hardware/index.blade.php',
            'admin/home/index.blade.php',
            'admin/imports/show.blade.php',
            'admin/money/recovery/show.blade.php',
            'admin/noShows/tables.blade.php',
            'admin/people/messagesCard.blade.php',
            'admin/plugins/index.blade.php',
            'admin/reports/show.blade.php',
            'admin/roles/index.blade.php',
            'admin/sessions/index.blade.php',
            'components/permissions/card.blade.php',
            'components/permissions/single.blade.php',
            'components/tabs.blade.php',
            'kit/parts.blade.php',
            'kit/registerParts.blade.php',
            'portal/classes/index.blade.php',
            'portal/security/show.blade.php',
        ],
        'alert' => [],
        'head' => [
            'admin/certifications/find.blade.php',
            'admin/courses/findInstructor.blade.php',
            'admin/events/findInstructor.blade.php',
            'admin/events/findRegistrant.blade.php',
            'admin/instructorPay/payment.blade.php',
            'admin/lists/findPerson.blade.php',
            'admin/people/find.blade.php',
            'admin/refused.blade.php',
            'admin/reports/views.blade.php',
            'confirm/again.blade.php',
            'confirm/nothing.blade.php',
            'confirm/sent.blade.php',
            'confirm/unreachable.blade.php',
            'confirmLink/elsewhere.blade.php',
            'confirmLink/notWorking.blade.php',
            'confirmLink/nothing.blade.php',
            'confirmLink/opened.blade.php',
            'confirmLink/refused.blade.php',
            'confirmLink/sent.blade.php',
            'devBar/call.blade.php',
            'devBar/callNotFound.blade.php',
            'errors/404.blade.php',
            'errors/419.blade.php',
            'errors/4xx.blade.php',
            'errors/5xx.blade.php',
            'errors/busy.blade.php',
            'errors/mayHaveGoneThrough.blade.php',
            'hardware/nothingToShow.blade.php',
            'hardware/tablet/class.blade.php',
            'hardware/tablet/sign.blade.php',
            'kit/inPlaceGuests.blade.php',
            'kit/sketch.blade.php',
            'kit/sketches/badge.blade.php',
            'portal/badge/show.blade.php',
            'portal/classes/course.blade.php',
            'portal/home.blade.php',
            'portal/refused.blade.php',
            'portal/shell/offline.blade.php',
            'portal/shell/updateBrowser.blade.php',
            'portal/teaching/rosterChooser.blade.php',
            'public/events/members.blade.php',
            'public/events/show.blade.php',
            'public/home.blade.php',
            'signIn/form.blade.php',
            'signIn/links/emailedLink.blade.php',
            'signIn/links/linkNotWorking.blade.php',
            'signIn/links/linkSent.blade.php',
            'signIn/links/newPassword.blade.php',
            'signIn/links/reset.blade.php',
            'signIn/nothingToFinish.blade.php',
            'signIn/refused.blade.php',
            'signIn/secondFactor/step.blade.php',
            'signIn/secondFactor/stopped.blade.php',
            'signIn/signOutNotFinished.blade.php',
        ],
        'buttonPlace' => [
            'admin/certifications/find.blade.php',
            'admin/closures/index.blade.php',
            'admin/courses/findInstructor.blade.php',
            'admin/directorySyncs/form.blade.php',
            'admin/documents/version.blade.php',
            'admin/events/attendance.blade.php',
            'admin/events/findInstructor.blade.php',
            'admin/events/findRegistrant.blade.php',
            'admin/home/index.blade.php',
            'admin/instructorPay/payment.blade.php',
            'admin/instructorPay/recordPayment.blade.php',
            'admin/instructorPay/void.blade.php',
            'admin/lists/findPerson.blade.php',
            'admin/memberships/show.blade.php',
            'admin/money/accounts/payoutOrder.blade.php',
            'admin/money/disputes/show.blade.php',
            'admin/money/invoices/show.blade.php',
            'admin/money/payments/refundOrder.blade.php',
            'admin/money/payments/show.blade.php',
            'admin/people/find.blade.php',
            'admin/refused.blade.php',
            'admin/reports/views.blade.php',
            'confirmLink/refused.blade.php',
            'devBar/call.blade.php',
            'kit/inPlace.blade.php',
            'kit/inPlaceGuests.blade.php',
            'kit/shell.blade.php',
            'kit/sketch.blade.php',
            'portal/classes/course.blade.php',
            'portal/membership/review.blade.php',
            'portal/notifications/texts.blade.php',
            'portal/onboarding/grant.blade.php',
            'portal/onboarding/person.blade.php',
            'portal/signInSecurity/show.blade.php',
            'portal/store/keep.blade.php',
            'portal/teaching/card.blade.php',
            'portal/teaching/courseText.blade.php',
            'portal/teaching/links.blade.php',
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
        'button' => ['components/button.blade.php'],
        'field' => ['components/choices.blade.php', 'components/field.blade.php', 'components/list-bar.blade.php', 'components/list-bar/choices.blade.php', 'components/search-box.blade.php'],
        'badge' => ['components/status.blade.php'],
        'alert' => ['components/alert.blade.php', 'components/refusal.blade.php', 'components/notices.blade.php'],
        'head' => [],
        'buttonPlace' => [],
    ];

    /** The views and components that draw a done line of their own. */
    private const string NOTICE_DRAWERS = '/@include\(\s*[\'"]admin\.shared\.done[\'"]|<x-admin\.flash\b|<x-admin\.feedback\b|<x-admin-notices\b/';

    /**
     * The tags that hold a button where it may stand: a head, a card, a row, a tab and a form.
     *
     * @var list<string>
     */
    private const array PLACES = ['x-page-header', 'x-record-head', 'x-list-bar', 'x-card', 'tr', 'li', 'x-tabs', 'x-tab-panel', 'form', 'x-modal-page', 'x-confirm-action', 'x-repeater', 'x-table'];

    /**
     * The classes that make an element a place a button may stand.
     *
     * @var list<string>
     */
    private const array PLACE_CLASSES = ['mh-page-header', 'card', 'card-header', 'card-body', 'card-footer', 'card-actions', 'list-group-item', 'tab-pane'];

    /** A view's includes, each by the view's dotted name. */
    private const string INCLUDES = '/@include(?:If|When|Unless)?\(\s*(?:[^\'"()]*,\s*)?[\'"]([\w.-]+)[\'"]/';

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
            </x-layouts.admin>
            BLADE)]);
        $kit = $this->walk(['kit.blade.php' => ViewMarkup::withoutComments(<<<'BLADE'
            <x-layouts.admin title="People">
                {{-- <button class="btn badge alert">A comment is not read</button> --}}
                <x-page-header title="People"><x-slot:actions><a class="btn" href="{{ $add->href() }}">New person</a></x-slot:actions></x-page-header>
                <x-card title="Details" id="details"><x-status tone="success">Active</x-status><x-alert tone="info">A line</x-alert></x-card>
                <form method="post"><input type="hidden" name="_token"><x-field form="f" field="name" label="Name" /><button>Save</button></form>
            </x-layouts.admin>
            BLADE)]);

        foreach (['notice', 'button', 'field', 'badge', 'alert', 'head', 'buttonPlace'] as $rule) {
            $this->assertSame(['byHand.blade.php'], $byHand[$rule], "The view by hand breaks the rule {$rule}.");
        }
        $this->assertSame(['button' => ['kit.blade.php']], array_filter($kit), 'A view of the kit breaks only the rule of the button it still draws by hand.');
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
                'head' => false,
                'buttonPlace' => false,
            ];
            $page = false;
            $formPage = false;
            $headed = false;
            foreach ($tags as $tag) {
                if ($tag['closing']) {
                    continue;
                }
                $page = $page || str_starts_with($tag['name'], 'x-layouts.');
                $formPage = $formPage || $tag['name'] === 'x-modal-page';
                $headed = $headed || in_array($tag['name'], ['x-page-header', 'x-record-head'], true);
                $classes = ViewMarkup::classes($tag['attributes']);
                $broken['notice'] = $broken['notice'] || ($tag['name'] !== 'x-refusal' && preg_match('/(?<![\w-])data-mh-notice(?![\w-])/', $tag['attributes']) === 1);
                $broken['button'] = $broken['button'] || $this->isHandButton($tag['name'], $tag['attributes'], $classes);
                $broken['field'] = $broken['field'] || $this->isHandField($tag['name'], $tag['attributes']);
                $broken['badge'] = $broken['badge'] || in_array('badge', $classes, true);
                $broken['alert'] = $broken['alert'] || in_array('alert', $classes, true);
            }
            $page = $page && ! str_starts_with($path, 'components/');
            $broken['head'] = $page && ! $formPage && ! $headed && ! $this->includesHead($blade, $views, 3);
            $broken['buttonPlace'] = $page && $this->buttonOutsideItsPlaces($tags);
            foreach ($broken as $rule => $breaks) {
                if ($breaks && ! in_array($path, self::KIT[$rule], true)) {
                    $found[$rule][] = $path;
                }
            }
        }

        return $found;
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
