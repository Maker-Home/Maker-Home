{{--
    The head of a record's page that stands in sections (<x-record-section>): a page that is its form, as a
    program's (admin/programs/show.blade.php), or a page that is no form. It stays in view under the site's
    top bar while the page scrolls. Its first row is small buttons: on the left the way back to the list
    and stepping through it (`steps`, <x-stepping>, the page's one way back), on the right More and Save.
    Under the row stands the record's title (`title`, the page's h1) with `line` beside it for a status
    where the record has one, which a narrow screen draws as a mark pressed to read it, in the colour of
    the status's tone (`tone`, a case of App\Enums\Tone or its value, as <x-status> takes it). More is the
    kit's dropdown button (<x-dropdown>) and holds the page's acts on the whole record (`actions`, a slot of
    its lines: Delete, <x-confirm-action item>), each drawn disabled with the kit's words where the person
    may not use it. Under the title stand the page's tabs, one for each of its sections (`sections`, each id
    => its words, in the order an admin opens them), one line that scrolls sideways where it does not fit,
    never two; `flags` gives a section's id a word drawn beside its tab as a red badge, as <x-tabs> draws a
    tab's, where that section needs attention; `disabled` gives a section's id the few words that say why it
    cannot be opened, for a section the person lacks the permission for, as <x-tabs> takes them: that tab is
    drawn greyed with no link and says them, and the page draws no section for it. The line is a tab list (role tablist), each tab a link to its
    section (role tab, its id the section's id and "Tab", aria-controls naming the section), the first drawn
    selected.

    A record a person knows by a picture and a few facts needed on every view gives them: `picture`, drawn at
    the left of the title block, 48 pixels round (a person's photo, or the kit's mark for a person), with the
    name, its line and the facts in a column beside it; and `facts`, one line of small facts in the secondary
    tone under the title's line, a row that wraps (an email address, a phone number). `buttons` holds the
    small buttons of the page's common acts on the record (Message on a person), drawn before More from the
    kit's small breakpoint; below it they are not drawn, and the page gives each as a line of More marked
    `mh-record-head__narrow`, as Discard changes is. A slot left empty draws nothing, and the head stays as
    it is without them.

    On a wide screen, from the kit's small breakpoint, the row is the stepping, then "Unsaved changes",
    Discard, More and Save, the title and its status under it. Below it the head is two rows above the
    tabs: the stepping (Back as its arrow alone, its word for a screen reader), with More and Save at the
    right; then the title on one line, cut short with an ellipsis, and the mark of its status. Discard is
    then "Discard changes" in More, drawn disabled until a field changes, and "Unsaved changes" is heard by
    a screen reader alone, the dots of the tabs and Save saying it to the eye. More is drawn where it
    holds an act at that width: on a narrow screen Discard changes alone is one.

    `form` is the id of the page's form, which Save sends (the button's form attribute: Save stands outside
    the form, so it stays in view); null draws neither Save nor Discard. A record with no field of its own
    has no form, and its page gives `act` instead, a slot for its one main act (as Record a payment on an
    invoice), drawn where Save stands. `saveWhyOff` is the kit's few words where the person may change nothing of the
    record: Save is then drawn disabled with them (<x-permitted-action>), and Discard, which applies only
    once a field changes, is not drawn. `discard` is the page's own address, which Discard reads again to
    put every field back as the record stands (`redraw` names the parts it redraws,
    public/assets/parts.js); `part` is the head's id, a part of the page. `changed` marks a head drawn over
    a form sent back with a refusal, which starts with its changes not saved; a press that redraws the head
    and not the part that holds the form keeps that mark on the head it draws (public/assets/recordHead.js). `save` is Save's word: Save on
    a record's page, Create on a new record's page, and the act's own verb on an act's page.

    Enter in a field of the form does what Save does, and nothing else. A browser sends a form on Enter by
    its default button, the first submit button tied to it in the page's order, seen or not, and sends
    nothing where that button is disabled. The head is drawn before the form and More before Save, so a
    button of More that sends the form (a Preview) would be that button. So a head that names a form draws,
    before More, Save's twin for the keyboard (data-mh-record-enter): a button that sends the form as Save
    does, not seen, out of the tab order and hidden from a screen reader, drawn disabled where Save is and,
    marked data-mh-record-save where Save is, switched on and off with it by its script. Its script hands
    its press to Save itself. No button that sends the form stands before it.

    A record whose one form is saved in several ways, as a session of a run saves this session, this and the
    following ones, or all of them, gives `saves`, a list of the Saves beside the head's own, each with the
    `name` and `value` its button sends, its `words`, the choice of the form it is shown for (`shownWhen`,
    `name:value`, as <x-fits> takes it) and its `testid`; `saveShownWhen` is the choice the head's own Save is
    shown for, and `saveCurrent` that choice's value as the form is drawn, which decides which Save is drawn
    hidden. Each is a button of the head marked as Save is (data-mh-record-save), which sends the form by
    its form attribute and is drawn disabled with `saveWhyOff` as Save is. public/assets/formFits.js keeps
    each in step with its choice, reading the choice in the form the button names, and the head's
    script holds every Save back, and lets every one be pressed, together. With script off the Save drawn for
    the choice as it stood sends its pair. The Saves of `saves` stand after Save on a wide screen, and
    below the kit's small breakpoint in a row of their own under the first, so the row of the stepping and
    More still fits a narrow screen.

    A new record's page, and an act's, is a head over a form with Back alone (`steps`, Steps::backAlone(),
    to the page it was opened from), its `save`, and neither More nor Discard: it is given no `actions` and no
    `discard`, and Back is its way out. Its button can be pressed from the start, since such a page is often
    right as drawn, and the page still asks before it is left with changes not saved. Its form's answer is
    another address, so the form is sent as a page (data-mh-page). A page of one section is given no
    `sections`, and draws no tabs.

    `renews` marks a page whose presses on an attached record name their own parts and not the part that
    holds the form (a document's files): after such a press the head's script takes the record's new version
    tag into the open form where the page, read again, draws every field of the form as it was drawn, so what
    is typed stays and the next Save is not refused for the press (data-mh-record-renews). A page that does
    not give it keeps the tag the form was drawn with until the form is drawn again. A page that gives it
    keeps the rule written in public/assets/recordHead.js: every value its Save can write is carried by a
    field the renewal compares.

    The head is marked data-mh-record-head for its script, and names its form in data-mh-record-form where
    it has one. With script off Save is drawn to press, Discard is not shown, More opens in place, every
    section stands on the page and each tab jumps to its section. public/assets/recordHead.js does the
    rest: on every such page one section is shown at a time, the open tab's, its tab marked selected, the
    open tab kept in the address's fragment, and the head's height kept for the sections' place under it;
    where the head names a form, Save is disabled until a field changes, Discard shows and
    Discard changes can be pressed only then, "Unsaved changes" is written into its live region, a tab
    whose section holds a change carries a dot with words for a screen reader, the page asks before it is
    left with changes not saved, and a field at fault is scrolled to. Save is disabled until a field changes
    only where the head draws Discard.
--}}
@props(['title', 'steps' => null, 'form' => null, 'save' => 'Save', 'saveWhyOff' => null, 'sections' => [], 'flags' => [], 'disabled' => [], 'discard' => null, 'redraw' => null, 'part' => 'recordHead', 'changed' => false, 'line' => null, 'tone' => \App\Enums\Tone::Neutral, 'actions' => null, 'act' => null, 'renews' => false, 'saves' => [], 'saveShownWhen' => null, 'saveCurrent' => null, 'picture' => null, 'facts' => null, 'buttons' => null])
@php
    $markTone = $tone instanceof \App\Enums\Tone ? $tone : \App\Enums\Tone::from($tone);
    $hasAct = $act !== null && trim((string) $act) !== '';
    $acts = $actions !== null && trim((string) $actions) !== '';
    $discards = $form !== null && $saveWhyOff === null && $discard !== null;
    $pictured = $picture !== null && trim((string) $picture) !== '';
    $hasFacts = $facts !== null && trim((string) $facts) !== '';
    $hasButtons = $buttons !== null && trim((string) $buttons) !== '';
@endphp
<div {{ $attributes->class(['mh-record-head']) }} id="{{ $part }}" data-mh-part data-mh-record-head @if ($form !== null) data-mh-record-form="{{ $form }}" @endif @if ($changed) data-mh-record-changed @endif @if ($renews && $form !== null) data-mh-record-renews @endif data-testid="recordHead">
    <div class="mh-record-head__row">
        @if ($steps !== null)
            <x-stepping :steps="$steps" class="mh-record-head__steps" />
        @endif
        <div class="mh-record-head__title">
            @if ($pictured)
                <div class="mh-record-head__picture" data-testid="recordPicture">{{ $picture }}</div>
                <div class="mh-record-head__who">
            @endif
            @if ($line !== null && trim((string) $line) !== '')
                <div class="mh-record-head__name">
                    <h1 class="page-title">{{ $title }}</h1>
                    <x-button type="button" variant="link" class="mh-record-head__mark mh-record-head__mark--{{ $markTone->value }}" data-mh-record-mark aria-expanded="false" :aria-controls="$part.'Line'" hidden testid="statusMark"><x-icon name="alert-circle" /><span class="visually-hidden">Status</span></x-button>
                </div>
                <span class="mh-record-head__line" id="{{ $part }}Line">{{ $line }}</span>
            @else
                <h1 class="page-title">{{ $title }}</h1>
            @endif
            @if ($hasFacts)
                <div class="mh-record-head__facts small text-secondary" data-testid="recordFacts">{{ $facts }}</div>
            @endif
            @if ($pictured)
                </div>
            @endif
        </div>
        <div class="mh-record-head__actions">
            @if ($form !== null && $saveWhyOff === null)
                <span class="mh-record-head__unsaved" role="status" data-mh-record-unsaved data-testid="unsavedChanges"></span>
                @if ($discards)
                    <x-button small :href="$discard" :target="$redraw" class="mh-record-head__discard" data-mh-record-discard hidden testid="discard">Discard</x-button>
                @endif
            @endif
            @if ($form !== null)
                <x-button :form="$form" class="visually-hidden" tabindex="-1" aria-hidden="true" :data-mh-record-save="$saveWhyOff === null" :disabled="$saveWhyOff !== null" data-mh-record-enter testid="saveOnEnter">{{ $save }}</x-button>
            @endif
            @if ($hasButtons)
                <div class="mh-record-head__buttons" data-testid="recordButtons">{{ $buttons }}</div>
            @endif
            @if ($acts || $discards)
                <x-dropdown label="More" small align="end" testid="more" :class="$acts ? '' : 'mh-record-head__more--narrow'">
                    @if ($discards)
                        <x-dropdown.item :href="$discard" :target="$redraw" class="mh-record-head__narrow" disabled data-mh-record-discard-item hidden testid="discardItem">Discard changes</x-dropdown.item>
                    @endif
                    @if ($acts && $discards)
                        <x-dropdown.divider class="mh-record-head__narrow" />
                    @endif
                    @if ($acts)
                        {{ $actions }}
                    @endif
                </x-dropdown>
            @endif
            @if ($hasAct)
                {{ $act }}
            @endif
            @if ($form !== null && $saveWhyOff === null)
                <x-button small variant="primary" :form="$form" :id="$part.'Save'" data-mh-record-save :shown-when="$saveShownWhen" :current="$saveCurrent" testid="save">{{ $save }}</x-button>
            @elseif ($form !== null)
                <x-permitted-action :when="false" :label="$save" testid="save" small :words="$saveWhyOff" />
            @endif
        </div>
        @if ($form !== null && $saves !== [])
            <div class="mh-record-head__saves" data-testid="recordSaves">
                @foreach ($saves as $other)
                    @if ($saveWhyOff === null)
                        <x-button small variant="primary" :form="$form" :name="$other['name']" :value="$other['value']" data-mh-record-save :shown-when="$other['shownWhen'] ?? null" :current="$saveCurrent" :testid="$other['testid'] ?? null">{{ $other['words'] }}</x-button>
                    @else
                        <x-permitted-action :when="false" :label="$other['words']" :testid="$other['testid'] ?? 'save'" small :words="$saveWhyOff" />
                    @endif
                @endforeach
            </div>
        @endif
    </div>
    @if ($sections !== [])
        <nav class="mh-record-head__links" aria-label="Sections of this page" data-testid="sectionLinks">
            <ul role="tablist">
                @foreach ($sections as $sectionId => $words)
                    @php($why = (string) ($disabled[$sectionId] ?? ''))
                    @if ($why !== '')
                        <li role="presentation"><a class="opacity-50" id="{{ $sectionId }}Tab" role="tab" aria-disabled="true" aria-selected="false" title="{{ $why }}" data-testid="sectionOff">{{ $words }}<span class="visually-hidden">, {{ $why }}</span></a></li>
                        @continue
                    @endif
                    <li role="presentation"><a href="#{{ $sectionId }}" id="{{ $sectionId }}Tab" role="tab" aria-controls="{{ $sectionId }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" data-mh-record-link="{{ $sectionId }}">{{ $words }}@if ((string) ($flags[$sectionId] ?? '') !== '') <x-status tone="danger" class="ms-1" data-testid="sectionFlag">{{ $flags[$sectionId] }}</x-status>@endif<span class="mh-record-head__dot" data-mh-record-dot hidden><span class="visually-hidden">, unsaved changes</span></span></a></li>
                @endforeach
            </ul>
        </nav>
    @endif
</div>
