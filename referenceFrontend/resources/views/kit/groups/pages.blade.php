{{--
    The kit's group Pages and records (App\Enums\KitGroup::Pages), in the layout of the face $face names
    (App\Support\Admin\Face): a record's head, sections and aside, each drawn on a page of their own and
    linked here, stepping through a list, a detail page's two columns, tabs and their panel, the event's
    panel, linked to the sketches that draw it, a version's text ($versionBody,
    App\Support\Kit\ComponentSamples) and the invoice. Each component is an <x-kit.part>. The sample tabs
    lead out of this page, so each is a page of its own.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part tag="record-head" testid="recordPartsLink" :usage="['title' => 'the record\'s name, the h1', 'line' => 'its status', 'tone' => 'the status\'s colour', 'steps' => 'the way back and stepping', 'sections' => 'each tab\'s id and words', 'flags' => 'a word beside a tab', 'disabled' => 'a tab the person may not open', 'form' => 'the form Save sends', 'save' => 'Save\'s words', 'saves' => 'several Saves', 'actions' => 'the lines of More', 'act' => 'the main act of a record with no form']" :pages="['Money', 'People', 'Events', 'Courses', 'Store']" more>
        <div class="btn-list">
            <x-button :href="route('kit.record')">Record parts</x-button>
            <x-button :href="route('kit.record.saves')">Several Saves</x-button>
        </div>
    </x-kit.part>

    <x-kit.part tag="record-section" testid="recordSavesLink" :usage="['id' => 'the section\'s id, its tab\'s', 'title' => 'its heading, the tab\'s words', 'side' => 'cards of a second column', 'card' => 'one card of its own name', 'flush' => 'no padding', 'reviewed' => 'saved through a review']" :pages="['Money', 'People', 'Events', 'Courses', 'Store']" more>
        <p class="mh-kit-part__line mb-0">Drawn on the record parts' pages above.</p>
    </x-kit.part>

    <x-kit.part tag="record-aside" :usage="['lead' => 'the first cards', 'slot' => 'the rest']" :pages="['People', 'Money', 'Hardware', 'Events', 'Courses']" more>
        <p class="mh-kit-part__line mb-0">Drawn on the record parts' page above.</p>
    </x-kit.part>

    <x-kit.part tag="stepping" testid="steppingParts" :usage="['steps' => 'Back, Previous, Next and the place']" :pages="['People', 'Courses', 'Events', 'Payments']" more>
        <p class="mh-kit-part__line">Opened from a list, at its last record; and opened any other way, with Back alone.</p>
        <div class="mb-3" data-testid="sampleStepsFromList">
            <x-stepping :steps="new \App\Support\Admin\Lists\Steps($here, $here, 'Sample Person', null, null, '143 of 143', true)" />
        </div>
        <div data-testid="sampleStepsBackAlone">
            <x-stepping :steps="\App\Support\Admin\Lists\Steps::backAlone($here, 'the components')" />
        </div>
    </x-kit.part>

    <x-kit.part tag="split" :usage="['slot' => 'the main column', 'side' => 'the summary', 'sticky' => 'false for a tall side']" :pages="['Events', 'Classes', 'Reports']">
        <x-split>
            <x-slot:side>
                <x-card title="Summary" id="sampleSummary" level="3">
                    <dl class="mb-0">
                        <dt>Standing</dt>
                        <dd><x-status tone="success">Current</x-status></dd>
                        <dt>Plan</dt>
                        <dd class="mb-0">First plan</dd>
                    </dl>
                </x-card>
            </x-slot:side>
            <x-card title="Contact details" id="sampleContact" level="3">
                <p class="mb-0">someone@example.org</p>
            </x-card>
            <x-card title="Memberships" id="sampleMemberships" :href="$here" level="3" class="mt-3">
                <p class="mb-0">First plan, paid through the end of the month.</p>
            </x-card>
        </x-split>
    </x-kit.part>

    <x-kit.part tag="tabs" :usage="['label' => 'its name for a screen reader', 'tabs' => 'each route and its words', 'current' => 'the tab shown', 'flags' => 'a word beside a tab', 'disabled' => 'a tab the person may not open', 'queries' => 'a tab\'s query', 'pages' => 'tabs that lead out', 'nested' => 'a strip inside another']" :pages="['Hooks', 'Money', 'Jobs', 'Roles', 'Security']" more>
        <x-tabs label="Sample pages" :tabs="['kit.components' => 'Frontend components', 'public.home' => 'Home', 'signIn.start' => 'Sign in']" current="kit.components" :pages="['kit.components', 'public.home', 'signIn.start']" />
        <x-tab-panel>
            <p class="mh-kit-part__line mb-0">These tabs lead out of this page, so each is a page of its own. <a href="{{ route('kit.tabs') }}" data-testid="tabsInPlaceLink">Tabs that switch in place</a> are on a page of their own.</p>
        </x-tab-panel>
    </x-kit.part>

    <x-kit.part tag="tab-panel" :usage="['slot' => 'what the tab shown draws']" :pages="['Class demand', 'Jobs', 'Roles', 'Money', 'Security']" more>
        <p class="mh-kit-part__line mb-0">The tabs above stand over one.</p>
    </x-kit.part>

    <x-kit.part tag="event-panel" :usage="['title' => 'the course\'s name', 'back' => 'Close\'s address', 'mark' => 'the first mark', 'tone' => 'its colour', 'marks' => 'more marks', 'facts' => 'its facts', 'notice' => 'one sentence', 'sides' => 'the registration panel', 'foot' => 'the closing line', 'jumpTo' => 'the member\'s side']" :pages="['Classes']">
        <div class="btn-list">
            <x-button :href="route('kit.sketch', ['sketch' => 'visitorPanel'])" modal data-mh-page>The panel for a visitor</x-button>
            <x-button :href="route('kit.sketch', ['sketch' => 'memberPanel'])" modal data-mh-page>The panel for a member</x-button>
        </div>
    </x-kit.part>

    <x-kit.part tag="version-body" :usage="['body' => 'the version\'s text', 'level' => 'the heading it stands under', 'files' => 'the files it may name', 'address' => 'each file\'s address', 'empty' => 'words for no text', 'links' => 'false for text alone']" :pages="['Documents', 'Agreements', 'Signing', 'Events', 'Join']" more>
        <div class="card"><div class="card-body"><x-version-body :body="$versionBody" :level="3" /></div></div>
    </x-kit.part>

    <x-kit.part tag="invoice-document" :usage="['invoice' => 'the invoice as read', 'actions' => 'a view for each line\'s last cell', 'with' => 'what that view takes', 'paymentLinks' => 'each receipt a link']" :pages="['Money', 'Payments']">
        <p class="mh-kit-part__line mb-0">It is drawn from an invoice the server answers: open one under Payments.</p>
    </x-kit.part>
</x-layouts.face>
