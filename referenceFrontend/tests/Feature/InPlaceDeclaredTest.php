<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Admin\Lists\ListBar;
use Tests\TestCase;

/**
 * A press acts in place, and the check of it can be run again on every change (docs/codingStandards.md,
 * Pages; public/assets/parts.js). Every template is read as Blade reads it, its comments removed, and
 * each tag as it is written, so a kit part's properties are read where the view gives them:
 *
 * - Every POST form, and every confirm box (<x-confirm-action>), names the parts of its page its answer
 *   redraws (data-mh-target, a box's `target`) or is marked a page of its own (data-mh-page, a box's
 *   `page`). A form that holds a password, or that is marked data-mh-sign-out, data-mh-shown-once or
 *   data-mh-passkey, is a page by that mark. A form inside a modal's body (<x-modal-page>, or an element
 *   marked data-mh-modal-body, where a step marked data-mh-step stands) is the modal's, since the link
 *   that opens the modal names its parts; a form outside it is not, whatever the view draws besides.
 * - Every link marked data-mh-modal names the parts of the page under the modal, or is marked a page. A
 *   kit part that draws such a link where it is given a target (MODAL_LINK_PARTS) is read where it is
 *   drawn, and a target it is given must be one the check can read.
 * - A target is read as written, or as a constant of a class of the frontend written whole in the view
 *   (`{{ \App\…::NAME }}`, or `:target="\App\…::NAME"` on a kit part), whose value the check reads. Any
 *   other expression names no part the check can see, and is refused as no target.
 * - No form is itself a part: the script leaves a sent form that its answer did not replace switched
 *   off where it carries a key, and a form that is a part keeps its own element when it is redrawn.
 * - Every part a target names by its literal id, or by a constant of a class of the frontend, is drawn
 *   as a part in some view: an element with that id and data-mh-part, a card or a side of the
 *   registration panel given it as `part`, the list's bar, which is the part `listBar`, or the list's
 *   results (<x-list-bar.results>), the part `listResults`.
 * - No form that is a page by its secret names a target, so the script never sends it.
 * - No script but parts.js and modal.js reads an answer as a document or writes markup as text
 *   (DOMParser, innerHTML, outerHTML, insertAdjacentHTML, createContextualFragment).
 *
 * The box's own view draws the one form every box sends, declared by the box's properties where it is
 * drawn, so it is read there and not in its own file.
 *
 * NOT_YET_SWEPT names each view the first two checks still find something in, by its file, so a new
 * view, or a view swept, that gains a press with no target fails at once; STILL_PARSING names each
 * script the last still finds. Each only shrinks, since an entry with nothing left to find fails the
 * check, and the last sweep removes both. SECRET_SAMPLES names the kit's samples of a form that is a page
 * by its secret and still names a target, which the kit's page draws so a walk in a browser can see the
 * script leave it to the browser, with how many it draws.
 */
final class InPlaceDeclaredTest extends TestCase
{
    /** @var list<string> Each view, from the frontend's folder, the first two checks still find something in. */
    private const array NOT_YET_SWEPT = [
        'resources/views/admin/agreements/index.blade.php',
        'resources/views/admin/certifications/find.blade.php',
        'resources/views/admin/certifications/index.blade.php',
        'resources/views/admin/certifications/personCard.blade.php',
        'resources/views/admin/certifications/requiresCard.blade.php',
        'resources/views/admin/certifications/show.blade.php',
        'resources/views/admin/classDemand/applications.blade.php',
        'resources/views/admin/classDemand/close.blade.php',
        'resources/views/admin/classDemand/offers.blade.php',
        'resources/views/admin/classDemand/suggestions.blade.php',
        'resources/views/admin/clients/index.blade.php',
        'resources/views/admin/clients/show.blade.php',
        'resources/views/admin/closures/events.blade.php',
        'resources/views/admin/closures/period.blade.php',
        'resources/views/admin/closures/review.blade.php',
        'resources/views/admin/closures/show.blade.php',
        'resources/views/admin/courses/findInstructor.blade.php',
        'resources/views/admin/courses/index.blade.php',
        'resources/views/admin/courses/show.blade.php',
        'resources/views/admin/eventCategories/index.blade.php',
        'resources/views/admin/events/changeRequest.blade.php',
        'resources/views/admin/events/classTime.blade.php',
        'resources/views/admin/events/edit.blade.php',
        'resources/views/admin/events/findInstructor.blade.php',
        'resources/views/admin/events/findRegistrant.blade.php',
        'resources/views/admin/events/holds.blade.php',
        'resources/views/admin/events/index.blade.php',
        'resources/views/admin/events/instructors.blade.php',
        'resources/views/admin/events/registrations.blade.php',
        'resources/views/admin/events/show.blade.php',
        'resources/views/admin/hardware/index.blade.php',
        'resources/views/admin/hooks/delivery.blade.php',
        'resources/views/admin/hooks/incomingOne.blade.php',
        'resources/views/admin/hooks/new.blade.php',
        'resources/views/admin/hooks/subscription.blade.php',
        'resources/views/admin/imports/confirmLink.blade.php',
        'resources/views/admin/imports/show.blade.php',
        'resources/views/admin/imports/unplacedActions.blade.php',
        'resources/views/admin/instructorPay/card.blade.php',
        'resources/views/admin/jobs/index.blade.php',
        'resources/views/admin/jobs/queue.blade.php',
        'resources/views/admin/jobs/schedulable.blade.php',
        'resources/views/admin/keys/index.blade.php',
        'resources/views/admin/keys/show.blade.php',
        'resources/views/admin/limits/blocked.blade.php',
        'resources/views/admin/limits/checkout.blade.php',
        'resources/views/admin/memberships/cancelForm.blade.php',
        'resources/views/admin/memberships/endForm.blade.php',
        'resources/views/admin/memberships/plan.blade.php',
        'resources/views/admin/memberships/plans.blade.php',
        'resources/views/admin/memberships/reviewPlanChange.blade.php',
        'resources/views/admin/memberships/show.blade.php',
        'resources/views/admin/money/accounts/payoutOrder.blade.php',
        'resources/views/admin/money/accounts/show.blade.php',
        'resources/views/admin/money/billing/payer.blade.php',
        'resources/views/admin/money/discountCodes/claimRows.blade.php',
        'resources/views/admin/money/discountCodes/index.blade.php',
        'resources/views/admin/money/discountCodes/show.blade.php',
        'resources/views/admin/money/disputes/show.blade.php',
        'resources/views/admin/money/invoices/show.blade.php',
        'resources/views/admin/money/payments/charge.blade.php',
        'resources/views/admin/money/payments/refundOrder.blade.php',
        'resources/views/admin/money/payments/show.blade.php',
        'resources/views/admin/money/recovery/index.blade.php',
        'resources/views/admin/money/recovery/show.blade.php',
        'resources/views/admin/money/taxes/index.blade.php',
        'resources/views/admin/noShows/endBlock.blade.php',
        'resources/views/admin/noShows/show.blade.php',
        'resources/views/admin/noShows/tables.blade.php',
        'resources/views/admin/notifications/show.blade.php',
        'resources/views/admin/pages/index.blade.php',
        'resources/views/admin/pages/show.blade.php',
        'resources/views/admin/people/agreementsCard.blade.php',
        'resources/views/admin/people/channelsCard.blade.php',
        'resources/views/admin/people/detailsCard.blade.php',
        'resources/views/admin/people/find.blade.php',
        'resources/views/admin/people/guardiansCard.blade.php',
        'resources/views/admin/people/head.blade.php',
        'resources/views/admin/people/identityChecksCard.blade.php',
        'resources/views/admin/people/importCard.blade.php',
        'resources/views/admin/people/index.blade.php',
        'resources/views/admin/people/membershipsCard.blade.php',
        'resources/views/admin/people/merge.blade.php',
        'resources/views/admin/people/orientationPhotoCard.blade.php',
        'resources/views/admin/people/signInCard.blade.php',
        'resources/views/admin/places/index.blade.php',
        'resources/views/admin/places/show.blade.php',
        'resources/views/admin/plugins/sections/importRuns.blade.php',
        'resources/views/admin/plugins/show.blade.php',
        'resources/views/admin/queues/index.blade.php',
        'resources/views/admin/queues/show.blade.php',
        'resources/views/admin/reports/schedules.blade.php',
        'resources/views/admin/reports/show.blade.php',
        'resources/views/admin/roles/form.blade.php',
        'resources/views/admin/roles/holdings.blade.php',
        'resources/views/admin/roles/index.blade.php',
        'resources/views/admin/roles/person.blade.php',
        'resources/views/admin/roles/review.blade.php',
        'resources/views/admin/roles/show.blade.php',
        'resources/views/admin/searchEngine/index.blade.php',
        'resources/views/admin/sessions/index.blade.php',
        'resources/views/admin/settings/show.blade.php',
        'resources/views/admin/store/index.blade.php',
        'resources/views/admin/store/personCard.blade.php',
        'resources/views/admin/store/recurringItem.blade.php',
        'resources/views/admin/store/show.blade.php',
        'resources/views/admin/store/unit.blade.php',
        'resources/views/checkout/show.blade.php',
        'resources/views/components/calendar/event.blade.php',
        'resources/views/components/calendar/month.blade.php',
        'resources/views/components/certification.blade.php',
        'resources/views/components/confirm-dialog.blade.php',
        'resources/views/components/dev-bar.blade.php',
        'resources/views/components/recurring.blade.php',
        'resources/views/components/register/waiver.blade.php',
        'resources/views/confirmLink/opened.blade.php',
        'resources/views/confirmLink/sent.blade.php',
        'resources/views/portal/classes/course.blade.php',
        'resources/views/portal/classes/index.blade.php',
        'resources/views/portal/home.blade.php',
        'resources/views/portal/lists/show.blade.php',
        'resources/views/portal/membership/cancel.blade.php',
        'resources/views/portal/membership/people.blade.php',
        'resources/views/portal/membership/review.blade.php',
        'resources/views/portal/notifications/show.blade.php',
        'resources/views/portal/passkeys/show.blade.php',
        'resources/views/portal/payments/membership.blade.php',
        'resources/views/portal/payments/show.blade.php',
        'resources/views/portal/profile/child.blade.php',
        'resources/views/portal/profile/details.blade.php',
        'resources/views/portal/profile/more.blade.php',
        'resources/views/portal/profile/show.blade.php',
        'resources/views/portal/registrations/calendarFeed.blade.php',
        'resources/views/portal/registrations/index.blade.php',
        'resources/views/portal/secondFactors/setUp.blade.php',
        'resources/views/portal/secondFactors/show.blade.php',
        'resources/views/portal/security/show.blade.php',
        'resources/views/portal/signInSecurity/reauthenticationLink.blade.php',
        'resources/views/portal/store/buy.blade.php',
        'resources/views/public/donate/purchase.blade.php',
        'resources/views/public/donate/show.blade.php',
        'resources/views/public/donate/stop.blade.php',
        'resources/views/public/events/memberSide.blade.php',
        'resources/views/public/events/nonmemberSide.blade.php',
        'resources/views/public/events/waitlistButtons.blade.php',
        'resources/views/public/join/agreement.blade.php',
        'resources/views/public/join/plan.blade.php',
        'resources/views/public/join/purchase.blade.php',
        'resources/views/public/links/pay.blade.php',
        'resources/views/public/lists/confirm.blade.php',
        'resources/views/public/lists/manage.blade.php',
        'resources/views/public/membershipInvitation/show.blade.php',
        'resources/views/public/registrations/confirmAddress.blade.php',
        'resources/views/public/registrations/show.blade.php',
        'resources/views/public/signing/show.blade.php',
        'resources/views/signIn/form.blade.php',
        'resources/views/signIn/links/emailedLink.blade.php',
        'resources/views/signIn/links/reset.blade.php',
        'resources/views/signIn/secondFactor/step.blade.php',
    ];

    /** @var list<string> Each script, from the frontend's folder, that still reads an answer as a document. */
    private const array STILL_PARSING = [
        'public/assets/search.js',
    ];

    /** @var list<string> The views whose form or link is declared by the properties of the kit part each draws, read where the part is drawn. */
    private const array DRAWN_BY_PROPERTIES = ['resources/views/components/confirm-action.blade.php', 'resources/views/components/onboarding/step.blade.php'];

    /** @var list<string> The kit parts that draw a link to a modal where they are given a target, which is then read where the part is drawn. */
    private const array MODAL_LINK_PARTS = ['x-onboarding.step'];

    /** @var list<string> The scripts that read an answer as a document. */
    private const array PARSERS = ['public/assets/parts.js', 'public/assets/modal.js'];

    /** What a script that reads markup or writes it as text calls. */
    private const string MARKUP_CALLS = '/\b(?:DOMParser|innerHTML|outerHTML|insertAdjacentHTML|createContextualFragment)\b/';

    /** @var array<string, int> The kit's samples of a form that is a page by its secret and names a target, by view, with how many. */
    private const array SECRET_SAMPLES = ['resources/views/kit/inPlace.blade.php' => 2];

    /** What a Blade echo or a directive's arguments are read as: nothing of them is markup. */
    private const string BLANK = "\u{1}";

    /** A form's marks that make it a page of its own by the secret it holds or the answer it gives. */
    private const string SECRET_MARKS = '/\sdata-mh-(?:sign-out|shown-once|passkey)\b/';

    public function test_every_post_form_and_confirm_box_names_its_parts_or_is_a_page(): void
    {
        $found = [];
        foreach (array_diff_key($this->views(), array_flip(self::DRAWN_BY_PROPERTIES)) as $path => $source) {
            foreach (self::undeclaredPresses($source) as $press) {
                if (! self::stillToSweep($path)) {
                    $found[] = $path.': '.$press;
                }
            }
        }

        $this->assertSame([], $found, 'Each of these is sent without naming the parts its answer redraws. Give it data-mh-target (a box its target) with the ids of the parts, or mark it data-mh-page where it is a page by the rules.');
    }

    public function test_every_link_to_a_modal_names_the_parts_under_it_or_is_a_page(): void
    {
        $found = [];
        foreach (array_diff_key($this->views(), array_flip(self::DRAWN_BY_PROPERTIES)) as $path => $source) {
            foreach (self::undeclaredModalLinks($source) as $link) {
                if (! self::stillToSweep($path)) {
                    $found[] = $path.': '.$link;
                }
            }
        }

        $this->assertSame([], $found, 'Each of these opens a modal without naming the parts of the page under it that a save redraws. Give it data-mh-target, or mark it data-mh-page.');
    }

    public function test_every_part_a_target_names_is_drawn_as_a_part(): void
    {
        $targets = [];
        $parts = [];
        foreach ($this->views() as $path => $source) {
            foreach (self::targetsNamed($source) as $id) {
                $targets[$id][] = $path;
            }
            $parts = [...$parts, ...self::partsDrawn($source)];
        }
        $missing = array_diff_key($targets, array_flip($parts));

        $this->assertArrayHasKey('inPlaceRoster', $targets, 'The kit\'s targets are read.');
        $this->assertSame([], array_map(static fn (array $paths): string => implode(', ', array_unique($paths)), $missing), 'These ids are named as targets and drawn as a part in no view.');
    }

    public function test_no_form_that_is_a_page_by_its_secret_names_a_target(): void
    {
        $found = [];
        $samples = [];
        foreach (array_diff_key($this->views(), array_flip(self::DRAWN_BY_PROPERTIES)) as $path => $source) {
            $secrets = self::secretsWithTargets($source);
            if (isset(self::SECRET_SAMPLES[$path])) {
                $samples[$path] = count($secrets);

                continue;
            }
            foreach ($secrets as $form) {
                $found[] = $path.': '.$form;
            }
        }

        $this->assertSame([], $found, 'A form that holds a sign-in secret, shows a secret once or signs out is a page of its own, and the script never sends it.');
        $this->assertSame(self::SECRET_SAMPLES, $samples, 'The kit draws its samples of such a form, and no more.');
    }

    public function test_no_form_is_itself_a_part(): void
    {
        $found = [];
        foreach ($this->views() as $path => $source) {
            foreach (self::forms(self::markup($source)) as [$tag]) {
                if (preg_match('/\sdata-mh-part(?=[\s>])/', $tag) === 1) {
                    $found[] = $path.': '.self::shown($tag);
                }
            }
        }

        $this->assertSame([], $found, 'A form that is a part keeps its element when it is redrawn, so a key it sent would stay on it: make the element around it the part.');
    }

    public function test_no_script_but_the_parts_and_the_modal_reads_an_answer_as_a_document(): void
    {
        $found = array_values(array_diff($this->parsingScripts(), self::PARSERS, self::STILL_PARSING));

        $this->assertContains('public/assets/parts.js', $this->parsingScripts(), 'The scripts are read.');
        $this->assertSame([], $found, 'Only public/assets/parts.js and public/assets/modal.js take parts from an answer, and no script writes markup as text.');
    }

    public function test_each_entry_of_the_two_lists_still_has_something_to_find(): void
    {
        $unswept = [];
        foreach (array_diff_key($this->views(), array_flip(self::DRAWN_BY_PROPERTIES)) as $path => $source) {
            if (self::undeclaredPresses($source) !== [] || self::undeclaredModalLinks($source) !== []) {
                $unswept[$path] = true;
            }
        }

        $this->assertSame([], array_values(array_filter(self::NOT_YET_SWEPT, static fn (string $entry): bool => ! isset($unswept[$entry]))), 'These are swept: take them off the list.');
        $this->assertSame([], array_values(array_diff(self::STILL_PARSING, $this->parsingScripts())), 'These no longer read an answer as a document: take them off the list.');
    }

    public function test_the_check_finds_a_press_and_a_link_that_name_nothing_and_passes_those_declared(): void
    {
        $undeclared = <<<'BLADE'
            {{-- <form method="post" action="/in/a/comment"></form> --}}
            <form method="post" action="{{ $row->checkIn }}">@csrf<button type="submit">Check in</button></form>
            <x-confirm-action id="end" label="End" title="End it?" confirm="End it" :action="$end"><p>Sure?</p></x-confirm-action>
            <a href="{{ $edit }}" data-mh-modal>Edit</a>
            <section data-mh-modal-body><form method="post" action="/in/the/body" data-mh-step>@csrf</form></section>
            <form method="post" action="/after/the/body" data-mh-step>@csrf</form>
            <form method="post" action="/dynamic" data-mh-target="{{ $parts }}">@csrf</form>
            <x-confirm-action id="end" label="End" title="End it?" confirm="End it" :action="$end" :target="$parts"><p>Sure?</p></x-confirm-action>
            <x-onboarding.step id="step" mark="toDo" title="Step" action="Do it" :href="$form" :target="$parts" />
            BLADE;
        $declared = <<<'BLADE'
            <form method="post" action="{{ $row->checkIn }}" @if ($row->late) class="late" @endif data-mh-target="cardRoster cardFacts">@csrf</form>
            <form method="post" action="/checkout" data-mh-page>@csrf</form>
            <form method="post" action="/signOut" data-mh-sign-out>@csrf</form>
            <form method="post" action="/password"><input type="password" name="password"></form>
            <form method="get" action="/list"><input name="search"></form>
            <section data-mh-modal-body><div><form method="post" action="/guests" data-mh-step>@csrf</form></div></section>
            <x-confirm-action id="end" label="End" title="End it?" confirm="End it" :action="$end" target="cardFoot"><p>Sure?</p></x-confirm-action>
            <x-confirm-action id="out" label="Sign out" title="Sign out?" confirm="Sign out" :action="$out" sign-out><p>Sure?</p></x-confirm-action>
            <a href="{{ $edit }}" data-mh-modal data-mh-target="cardFacts">Edit</a>
            <a href="{{ $panel }}" data-mh-modal data-mh-page>Open</a>
            <x-modal-page title="Edit" :back="$back" :action="$save" save="Save"><input name="name"></x-modal-page>
            <x-onboarding.step id="step" mark="toDo" title="Step" action="Do it" :href="$form" target="cardFacts" />
            <x-onboarding.step id="other" mark="toDo" title="Other" action="Open it" :href="$page" />
            BLADE;

        $this->assertCount(5, self::undeclaredPresses($undeclared), 'A form with no target, a box with none, a step outside a modal\'s body, and a target the check cannot read.');
        $this->assertCount(2, self::undeclaredModalLinks($undeclared), 'A link with no target, and a kit part given a target the check cannot read.');
        $this->assertSame([], self::undeclaredPresses($declared), 'A target, a page, a secret, a GET and a modal\'s page are each declared.');
        $this->assertSame([], self::undeclaredModalLinks($declared));
    }

    public function test_the_check_reads_the_targets_and_the_parts_and_finds_a_secret_with_a_target(): void
    {
        $source = <<<'BLADE'
            <form method="post" action="/x" data-mh-target="{{ \App\Http\Controllers\Kit\ShowInPlaceParts::ROSTER }}">@csrf</form>
            <x-admin.pager :first="$first" :next="$next" :target="\App\Http\Controllers\Kit\ShowInPlaceParts::LIST" />
            <div id="inPlaceRoster" data-mh-part></div>
            <x-card title="Note" id="noteTitle" part="inPlaceNote">A note.</x-card>
            <x-list-bar :bar="$bar" label="People" />
            <x-list-bar.results><p>None.</p></x-list-bar.results>
            <form method="post" action="/signOut" data-mh-sign-out data-mh-target="cardRoster">@csrf</form>
            BLADE;

        $this->assertSame(['inPlaceRoster', 'inPlaceCount', 'listBar', 'listResults', 'cardRoster'], self::targetsNamed($source));
        $this->assertSame(['inPlaceRoster', 'inPlaceNote', 'listBar', 'listResults'], self::partsDrawn($source));
        $this->assertCount(1, self::secretsWithTargets($source));
    }

    /**
     * Whether a view is still to be swept.
     *
     * @param  string  $path  The view, from the frontend's folder.
     */
    private static function stillToSweep(string $path): bool
    {
        return in_array($path, self::NOT_YET_SWEPT, true);
    }

    /**
     * Whether a tag names a target the check can read: written as text, or as a constant read for it.
     *
     * @param  string  $tag  The tag, as markup reads it.
     * @param  string  $attribute  The attribute that names it.
     */
    private static function namesTarget(string $tag, string $attribute): bool
    {
        return preg_match('/\s'.preg_quote($attribute, '/').'="([^"]+)"/', $tag, $named) === 1 && ! str_contains($named[1], self::BLANK) && trim($named[1]) !== '';
    }

    /**
     * Markup without the bodies of a modal: each <x-modal-page>, and each element marked
     * data-mh-modal-body, from its opening tag to the tag that closes it.
     *
     * @param  string  $markup  The markup.
     */
    private static function withoutModalBodies(string $markup): string
    {
        $markup = (string) preg_replace('/<x-modal-page\b.*?<\/x-modal-page>/s', '', $markup);
        $opening = '/<([a-z][\w-]*)(?=[\s>])(?:[^>"\']|"[^"]*"|\'[^\']*\')*?\sdata-mh-modal-body(?=[\s>=])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i';
        while (preg_match($opening, $markup, $found, PREG_OFFSET_CAPTURE) === 1) {
            $name = $found[1][0];
            $start = $found[0][1];
            $end = strlen($markup);
            $depth = 1;
            preg_match_all('/<(\/?)'.preg_quote($name, '/').'(?=[\s>\/])/i', $markup, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $start + strlen($found[0][0]));
            foreach ($tags as $tag) {
                $depth += $tag[1][0] === '/' ? -1 : 1;
                if ($depth === 0) {
                    $end = $tag[0][1] + strlen('</'.$name.'>');
                    break;
                }
            }
            $markup = substr($markup, 0, $start).substr($markup, $end);
        }

        return $markup;
    }

    /**
     * The POST forms and confirm boxes of a view that name no target and are no page, each as written.
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    private static function undeclaredPresses(string $source): array
    {
        $markup = self::withoutModalBodies(self::markup($source));
        $found = [];
        foreach (self::forms($markup) as [$tag, $body]) {
            $declared = self::namesTarget($tag, 'data-mh-target') || preg_match('/\sdata-mh-page\b/', $tag) === 1
                || preg_match(self::SECRET_MARKS, $tag) === 1 || preg_match('/type="password"/', $body) === 1;
            if (preg_match('/\smethod="post"/i', $tag) === 1 && ! $declared) {
                $found[] = self::shown($tag);
            }
        }
        foreach (self::tags($markup, 'x-confirm-action') as $tag) {
            if (! self::namesTarget($tag, 'target') && preg_match('/\s:?(?:page|sign-out)(?=[\s=>\/])/', $tag) !== 1) {
                $found[] = self::shown($tag);
            }
        }

        return $found;
    }

    /**
     * The links of a view marked data-mh-modal that name no target and are no page, each as written.
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    private static function undeclaredModalLinks(string $source): array
    {
        $found = [];
        $markup = self::markup($source);
        foreach (self::tags($markup, 'a') as $tag) {
            if (preg_match('/\sdata-mh-modal(?=[\s>])/', $tag) === 1 && ! self::namesTarget($tag, 'data-mh-target') && preg_match('/\sdata-mh-page\b/', $tag) !== 1) {
                $found[] = self::shown($tag);
            }
        }
        foreach (self::MODAL_LINK_PARTS as $part) {
            foreach (self::tags($markup, $part) as $tag) {
                if (preg_match('/\s:?target=/', $tag) === 1 && ! self::namesTarget($tag, 'target')) {
                    $found[] = self::shown($tag);
                }
            }
        }

        return $found;
    }

    /**
     * The ids a view's targets name, where they are written as text or as a constant of a class.
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    private static function targetsNamed(string $source): array
    {
        $ids = [];
        preg_match_all('/\s(?:data-mh-target|target)="([^"]*)"/', self::markup($source), $named);
        foreach ($named[1] as $value) {
            if (! str_contains($value, self::BLANK)) {
                $ids = [...$ids, ...preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: []];
            }
        }

        return $ids;
    }

    /**
     * The ids a view draws as parts: an element with an id and data-mh-part, a card's or a side's
     * `part`, the list's bar, and the list's results.
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    private static function partsDrawn(string $source): array
    {
        $markup = self::markup($source);
        $ids = [];
        preg_match_all('/<[a-z][\w.-]*\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', $markup, $tags);
        foreach ($tags[0] as $tag) {
            if (preg_match('/^<x-(?:card|register\.side)\b/', $tag) === 1 && preg_match('/\spart="([^"'.self::BLANK.']+)"/', $tag, $part) === 1) {
                $ids[] = $part[1];
            } elseif (preg_match('/^<x-list-bar(?=[\s>\/])/', $tag) === 1) {
                $ids[] = ListBar::PART;
            } elseif (preg_match('/^<x-list-bar\.results(?=[\s>\/])/', $tag) === 1) {
                $ids[] = ListBar::RESULTS;
            } elseif (preg_match('/\sdata-mh-part(?=[\s>])/', $tag) === 1 && preg_match('/\sid="([^"'.self::BLANK.']+)"/', $tag, $id) === 1) {
                $ids[] = $id[1];
            }
        }

        return $ids;
    }

    /**
     * The forms of a view that are pages by their secret and still name a target, each as written.
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    private static function secretsWithTargets(string $source): array
    {
        $found = [];
        foreach (self::forms(self::markup($source)) as [$tag, $body]) {
            $secret = preg_match(self::SECRET_MARKS, $tag) === 1 || preg_match('/type="password"/', $body) === 1;
            if ($secret && preg_match('/\sdata-mh-target\b/', $tag) === 1) {
                $found[] = self::shown($tag);
            }
        }

        return $found;
    }

    /**
     * A view as markup: its comments and its PHP blocks removed, each echo and each directive's
     * arguments read as nothing, so a `>` inside them never ends a tag. A target written as a constant of
     * a class of the frontend is first written out as its value.
     *
     * @param  string  $source  The view.
     */
    private static function markup(string $source): string
    {
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
        $source = (string) preg_replace('/@php\b(?!\s*\().*?@endphp/s', '', $source);
        $constant = static function (array $named): ?string {
            $name = ltrim($named[1], '\\').'::'.$named[2];

            return defined($name) && is_string(constant($name)) ? constant($name) : null;
        };
        $source = (string) preg_replace_callback('/\{\{\s*(\\\\?App\\\\[\w\\\\]+)::([A-Z][A-Z0-9_]*)\s*\}\}/', static fn (array $named): string => $constant($named) ?? $named[0], $source);
        $source = (string) preg_replace_callback('/\s:target="(\\\\?App\\\\[\w\\\\]+)::([A-Z][A-Z0-9_]*)"/', static fn (array $named): string => ($value = $constant($named)) === null ? $named[0] : ' target="'.$value.'"', $source);
        $source = (string) preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}/s', self::BLANK, $source);

        return (string) preg_replace('/(@\w+)\s*(\((?:[^()]++|(?2))*\))/', '$1('.self::BLANK.')', $source);
    }

    /**
     * The opening tags of an element in markup, each as written.
     *
     * @param  string  $markup  The markup.
     * @param  string  $name  The element's name.
     * @return list<string>
     */
    private static function tags(string $markup, string $name): array
    {
        preg_match_all('/<'.preg_quote($name, '/').'(?=[\s>\/])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $markup, $tags);

        return $tags[0];
    }

    /**
     * The forms in markup, each its opening tag and what it holds.
     *
     * @param  string  $markup  The markup.
     * @return list<array{string, string}>
     */
    private static function forms(string $markup): array
    {
        preg_match_all('/(<form(?=[\s>])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)(.*?)<\/form>/s', $markup, $forms, PREG_SET_ORDER);

        return array_map(static fn (array $form): array => [$form[1], $form[2]], $forms);
    }

    /**
     * A tag as a finding shows it: on one line, an echo shown as an ellipsis.
     *
     * @param  string  $tag  The tag.
     */
    private static function shown(string $tag): string
    {
        return (string) preg_replace('/\s+/', ' ', str_replace(self::BLANK, '…', $tag));
    }

    /**
     * Every template, by its path from the frontend's folder.
     *
     * @return array<string, string>
     */
    private function views(): array
    {
        $views = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.blade.php')) {
                $views[substr($file->getPathname(), strlen(base_path()) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($views);

        return $views;
    }

    /**
     * The frontend's own scripts that read an answer as a document, by their path from its folder; the
     * committed libraries left out.
     *
     * @return list<string>
     */
    private function parsingScripts(): array
    {
        $found = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(public_path('assets'), \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            $path = $file instanceof \SplFileInfo ? substr($file->getPathname(), strlen(base_path()) + 1) : '';
            if (str_ends_with($path, '.js') && ! str_starts_with($path, 'public/assets/vendor/') && preg_match(self::MARKUP_CALLS, (string) file_get_contents(base_path($path))) === 1) {
                $found[] = $path;
            }
        }
        sort($found);

        return $found;
    }
}
