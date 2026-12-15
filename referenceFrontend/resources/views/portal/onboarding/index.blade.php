{{--
    The first page of onboarding (App\Http\Controllers\Portal\Onboarding\ShowOnboarding, MEM-22, POR-12),
    made for a phone, opened by Orientation in the home's Utilities card (POR-22), with a way back to Home.
    At the top, Type a name, the kit's combobox, whose source is this page: as a person types it asks the
    page by POST and shows the rows it draws under the box ($words, what was typed), and under it Scan a
    code, the kit's scan panel (<x-feature::sessions.scan-panel>) with the camera's view, the one form a code read is sent by
    ($scan['action']) and the answer to the last scan ($scan['answer'], $scan['tone']). The panel is drawn
    hidden: public/assets/portal/scan.js shows it where the browser can open a camera, so with script off
    the scan is not offered and the name is typed.

    $results are the people found by the name (null where too little was typed), each a row of the
    combobox with their display name, their legal name where the two differ, the day they joined and, for
    an instructor who teaches several programs that onboard, the program they were found through; those who
    hold what entering requires are marked Onboarded, and Open is the link to their page. "No results." is
    drawn for none, the server's refusal in its words in place of the rows, and a last line where there are
    more. $waiting is Waiting: its rows (portal.onboarding.row), the newest joined first, and More
    ($waiting['more']), a link that adds the next page; for none, $waiting['empty'], "Nobody is waiting."
    or, where no certification is required to enter, that the list is empty for that; or, as a sentence,
    why it is not drawn for this person. Asked by the box's script, the page reads no Waiting.

    For an instructor ($sections, null for a caller who lists every person), Waiting is drawn for each
    program they teach that onboards members who have not completed it; where there is more than one, each
    card's title names its program, "{program} · Waiting"; where there is none, the sentence that says so
    ($sections['empty']), or the refusal of the programs, in place of Waiting.

    Where the person holds none of the permissions the steps act with ($permitted false), the page draws its title, the kit's
    sentence ($noPermission), and the box, Search and Scan a code disabled, and nothing else. Scan a code
    is drawn disabled too for a person who may not identify a person by a code (identifyPerson), such as
    an instructor who holds only a step's permission.

    Each press acts in place (public/assets/parts.js): Search, with the list of rows closed, redraws the
    results, and the address follows; More redraws Waiting; a scan redraws the panel, whose answer line
    holds a refusal, and a scan that finds a person goes to their page.
--}}
@use('App\Enums\ScanTone')
@use('App\Services\Sessions\RosterActions')
@use('App\Http\Controllers\Portal\Onboarding\ShowOnboarding')
<x-layouts.portal :title="$title">
    <x-slot:scripts>
        <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$title" :back="route('portal.home')" back-label="Home" />
    @if ($noPermission !== null)
        <p class="text-secondary" data-testid="onboardingNoPermission">{{ $noPermission }}</p>
    @endif
    <x-card title="Find a person" id="findTitle" testid="onboardingFind">
        <x-combobox :source="route('portal.onboarding')" label="Type a name" :words="$words" :disabled="! $permitted" id="onboardingName" testid="onboardingName" data-mh-target="{{ ShowOnboarding::RESULTS }}" />
        <div id="onboardingScan" data-mh-part>
            <x-permitted-action operation="identifyPerson" label="Scan a code" testid="scanPanelButton" class="w-100">
                <div id="scanPanel" data-mh-scan data-mh-scan-decoder="/assets/vendor/jsqr/jsQR.js?v={{ (int) filemtime(public_path('assets/vendor/jsqr/jsQR.js')) }}" hidden>
                    <x-feature::sessions.scan-panel id="scan" testid="scanPanel" :answer="$scan['answer']" :tone="$scan['tone']">
                        <video playsinline muted data-mh-scan-video></video>
                    </x-feature::sessions.scan-panel>
                    <form method="post" action="{{ $scan['action'] }}" id="scanForm" hidden data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboarding::SCAN }}">
                        @csrf
                        <input type="hidden" name="{{ RosterActions::CREDENTIAL }}" value="">
                    </form>
                    <template id="scanNoCamera"><x-icon :name="ScanTone::Warning->icon()" /> <span class="mh-scan__word visually-hidden">{{ ScanTone::Warning->word() }}:</span> The camera could not be opened. Type the name instead.</template>
                </div>
            </x-permitted-action>
        </div>
    </x-card>
    <div id="onboardingResults" data-mh-part>
        @if ($results !== null)
            <x-card title="Results" id="resultsTitle" testid="onboardingResultsCard">
                <x-combobox.rows :words="$words" :refusal="$results['refusal']" :more="$results['more']">
                    @foreach ($results['rows'] as $row)
                        <x-combobox.row :id="$row['id']" :name="$row['name']" :detail="implode(' · ', array_filter([$row['legalName'], $row['joined'], $row['program']]))" testid="onboardingPerson" :data-person-id="$row['id']">
                            @if ($row['onboarded'])
                                <x-status tone="success" data-testid="personOnboarded">Onboarded</x-status>
                            @endif
                            <x-button small :href="$row['open']" :of="$row['name']" data-mh-combobox-act testid="personOpen">Open</x-button>
                        </x-combobox.row>
                    @endforeach
                </x-combobox.rows>
            </x-card>
        @endif
    </div>
    <div id="onboardingWaiting" data-mh-part>
        @if ($waiting !== null)
            @include('portal.onboarding.waiting', ['list' => $waiting, 'heading' => 'Waiting', 'cardId' => 'waitingTitle'])
        @endif
        @if ($sections !== null)
            @if ($sections['refusal'] !== null || $sections['empty'] !== null)
                <x-card title="Waiting" id="waitingTitle" testid="onboardingWaitingCard">
                    @if ($sections['refusal'] !== null)
                        <x-refusal :refusal="$sections['refusal']" />
                    @else
                        <p class="text-secondary mb-0" data-testid="onboardingNoProgram">{{ $sections['empty'] }}</p>
                    @endif
                </x-card>
            @endif
            @foreach ($sections['programs'] as $section)
                @if ($section['waiting'] !== null)
                    @include('portal.onboarding.waiting', ['list' => $section['waiting'], 'heading' => $section['title'] === null ? 'Waiting' : $section['title'].' · Waiting', 'cardId' => 'waitingTitle-'.$section['id']])
                @endif
            @endforeach
        @endif
    </div>
</x-layouts.portal>
