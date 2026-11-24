{{--
    The first page of onboarding (App\Http\Controllers\Portal\Onboarding\ShowOnboarding, MEM-22, POR-12),
    made for a phone, opened by Orientation in the home's Utilities card (POR-22), with a way back to Home.
    At the top, Type a name ($name), a search sent to this page ($search), and under it
    Scan a code, the kit's scan panel (<x-scan-panel>) with the camera's view, the one form a code read is
    sent by ($scan['action']) and the answer to the last scan ($scan['answer'], $scan['tone']). The panel
    is drawn hidden: public/assets/portal/scan.js shows it where the browser can open a camera, so with
    script off the scan is not offered and the name is typed.

    $results are the people found by the name (null where none was typed): their rows
    (portal.onboarding.row), those who hold what entering requires marked Onboarded, "Nobody found." for
    none, and the server's refusal in its words. $waiting is Waiting: its rows, the newest joined first,
    and More ($waiting['more']), a link that adds the next page; for none, $waiting['empty'], "Nobody is
    waiting." or, where no certification is required to enter, that the list is empty for that; or, as a
    sentence, why it is not drawn for this person.

    For an instructor ($sections, null for a caller who lists every person), the results and Waiting are
    drawn for each course they teach that onboards members who have not completed it; where there is more
    than one, each card's title names its course, "{course} · Results" and "{course} · Waiting"; where there is none, the sentence that says so
    ($sections['empty']), or the refusal of the courses, in place of Waiting.

    Where the person holds none of the permissions the steps act with ($permitted false), the page draws its title, the kit's
    sentence ($noPermission), and the field, Search and Scan a code disabled, and nothing else. Scan a code
    is drawn disabled too for a person who may not identify a person by a code (identifyPerson), such as
    an instructor who holds only a step's permission.

    Each press acts in place (public/assets/parts.js): the name's form redraws the results, and the
    address follows; More redraws Waiting; a scan redraws the panel, whose answer line holds a refusal,
    and a scan that finds a person goes to their page.
--}}
@use('App\Enums\ScanTone')
@use('App\Services\Events\RosterActions')
@use('App\Http\Controllers\Portal\Onboarding\ShowOnboarding')
<x-layouts.portal :title="$title">
    <x-slot:scripts>
        <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$title" :back="route('portal.home')" back-label="Home" />
    @include('admin.shared.done')
    @if ($noPermission !== null)
        <p class="text-secondary" data-testid="onboardingNoPermission">{{ $noPermission }}</p>
    @endif
    <x-card title="Find a person" id="findTitle" testid="onboardingFind">
        <form method="get" action="{{ $search }}" role="search" aria-label="Find a person" class="mb-3" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboarding::RESULTS }}">
            <label class="form-label" for="onboardingName">Type a name</label>
            <div class="input-group">
                <input type="search" class="form-control" id="onboardingName" name="{{ ShowOnboarding::NAME }}" value="{{ $name }}" autocomplete="off" data-testid="onboardingName" @disabled(! $permitted)>
                <x-permitted-action :when="$permitted" label="Search" testid="onboardingSearch">
                    <button type="submit" class="btn btn-primary" data-testid="onboardingSearch">Search</button>
                </x-permitted-action>
            </div>
        </form>
        <div id="onboardingScan" data-mh-part>
            <x-permitted-action operation="identifyPerson" label="Scan a code" testid="scanPanelButton" class="w-100">
                <div id="scanPanel" data-mh-scan data-mh-scan-decoder="/assets/vendor/jsqr/jsQR.js?v={{ (int) filemtime(public_path('assets/vendor/jsqr/jsQR.js')) }}" hidden>
                    <x-scan-panel id="scan" testid="scanPanel" :answer="$scan['answer']" :tone="$scan['tone']">
                        <video playsinline muted data-mh-scan-video></video>
                    </x-scan-panel>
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
            @include('portal.onboarding.results', ['found' => $results, 'heading' => 'Results', 'testid' => 'onboardingResultsCard', 'cardId' => 'resultsTitle'])
        @endif
        @foreach ($sections['courses'] ?? [] as $section)
            @if ($section['results'] !== null)
                @include('portal.onboarding.results', ['found' => $section['results'], 'heading' => $section['title'] === null ? 'Results' : $section['title'].' · Results', 'testid' => 'onboardingResultsCard', 'cardId' => 'resultsTitle-'.$section['id']])
            @endif
        @endforeach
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
                        <p class="text-secondary mb-0" data-testid="onboardingNoCourse">{{ $sections['empty'] }}</p>
                    @endif
                </x-card>
            @endif
            @foreach ($sections['courses'] as $section)
                @include('portal.onboarding.waiting', ['list' => $section['waiting'], 'heading' => $section['title'] === null ? 'Waiting' : $section['title'].' · Waiting', 'cardId' => 'waitingTitle-'.$section['id']])
            @endforeach
        @endif
    </div>
</x-layouts.portal>
