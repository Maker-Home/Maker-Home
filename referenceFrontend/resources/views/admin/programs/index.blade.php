{{--
    The programs not retired, by name or by when each was last offered, as the list's Sort asks
    (App\Http\Controllers\Admin\Programs\ListPrograms, EVT-1, ADM-1), paged by the API's cursor: each named
    by a link to its page that carries the list's address ($bar->from), so the page steps through the list; its
    type, Class or Event; the day of its last session and of its next session, each a link to the session
    where $classLinks has its address, "Never" and "None scheduled" muted where it has none; how many
    instructors it has, in the warning tone at one or none, a column drawn only where the API gives the count
    ($countsInstructors, CERT-11), blank for an Event program, which has none; and the defaults it gives its
    sessions, a default it does not give told apart from zero. Over the list stands the list's bar
    (<x-list-bar>, $bar), drawn from what the list declares (App\Http\Controllers\Admin\Programs\ProgramList):
    the search, then one form with Type, Scheduled, Needs a teacher and Deleted, the rest under Add filter,
    sent by its one Apply, which redraws the bar and the results in place; then Clear all. Views holds the
    built-in views Classes, Events and Deleted and the saved views of the list's report; a refusal of a saved
    view's form, such as one that holds a filter the person may not use, is shown above the bar. $filtered
    says whether anything is set, and $kept and $cursor are the address's filters and page, for the pager.
    New program leads to a new program's page, the program's page empty, its Type asked first, and is drawn
    disabled for a person who may not call createProgram.
--}}
@use('App\Http\Controllers\Admin\Programs\ProgramWords')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $firstPage = $cursor !== null ? route('admin.programs.index', $kept) : null;
    $zone = $organization->zone();
    $headings = ['Name', 'Type', 'Last offered', 'Next session', ...($countsInstructors ? ['Instructors'] : []), 'A member\'s price', 'A nonmember\'s price', 'Materials fee', 'Length', 'Seats'];
@endphp
<x-layouts.admin title="Programs">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Programs">
        A program is what its sessions are created from, a class or an event: a description, default prices, length and seats, and who may attend by age. A session keeps what it took from its program.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.programs.create')" testid="newProgram" operation="createProgram">New program</x-button>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
    <x-list-bar :bar="$bar" label="Programs" class="mb-3" />
    <x-list-bar.results>
        <section class="card" aria-labelledby="programsTitle">
            <div class="card-header"><h2 class="card-title" id="programsTitle">Every program</h2></div>
            @if ($programs->items === [] && \App\Support\Admin\Lists\ListFilter::retiredAlone($kept))
                <div class="card-body">
                    <x-empty icon="calendar-event" testid="noRetired">No deleted programs.</x-empty>
                </div>
            @elseif ($programs->items === [] && $filtered)
                <div class="card-body">
                    <x-empty icon="calendar-event" testid="noProgramsMatch">
                        No results.
                        <x-slot:action><x-button :href="route('admin.programs.index')" :target="\App\Support\Admin\Lists\ListBar::TARGET">Show every program</x-button></x-slot:action>
                    </x-empty>
                </div>
            @elseif ($programs->items === [])
                <div class="card-body">
                    <x-empty icon="calendar-event" testid="noPrograms">
                        No program yet. Create one, and its sessions can then be created from it.
                        <x-slot:action>
                            <x-button :href="route('admin.programs.create')" testid="newProgramEmpty" operation="createProgram">New program</x-button>
                        </x-slot:action>
                    </x-empty>
                </div>
            @else
                <x-table label="The programs" :headings="$headings" data-testid="programs">
                    @foreach ($programs->items as $program)
                        <tr>
                            <td><a href="{{ route('admin.programs.show', ['programId' => $program->id, ...$bar->from]) }}" data-testid="programLink">{{ $program->name }}</a></td>
                            <td data-testid="programType">{{ \App\Support\Admin\Sessions\SessionWords::programType($program->type) }}</td>
                            @foreach ([[$program->lastSession, 'Never', 'lastOffered'], [$program->nextSession, 'None scheduled', 'nextClass']] as [$class, $none, $testid])
                                <td data-testid="{{ $testid }}">
                                    @if ($class === null || $class->startsAt === null)
                                        <span class="text-secondary">{{ $none }}</span>
                                    @elseif (isset($classLinks[$class->id]))
                                        <a href="{{ $classLinks[$class->id] }}">{{ ProgramWords::day($class->startsAt, $zone) }}</a>
                                    @else
                                        {{ ProgramWords::day($class->startsAt, $zone) }}
                                    @endif
                                </td>
                            @endforeach
                            @if ($countsInstructors)
                                <td data-testid="instructorCount">
                                    @if ($program->instructorCount !== null && ProgramWords::fewInstructors($program->instructorCount))
                                        <span class="badge bg-warning-lt" title="One instructor or none">{{ $program->instructorCount }}</span>
                                    @else
                                        {{ $program->instructorCount }}
                                    @endif
                                </td>
                            @endif
                            <td>{{ ProgramWords::across($program->pricingLevels, 'memberPrice') }}</td>
                            <td>{{ ProgramWords::across($program->pricingLevels, 'nonmemberPrice') }}</td>
                            <td>{{ ProgramWords::across($program->pricingLevels, 'materialsFee') }}</td>
                            <td>{{ ProgramWords::length($program->lengthSeconds) }}</td>
                            <td>{{ ProgramWords::seats($program->seats, $program->pricingLevels) }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-pager :list="$programs" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage" :previous="$programs->previousCursor !== null ? route('admin.programs.index', [...$kept, 'cursor' => $programs->previousCursor]) : null" :next="$programs->nextCursor !== null ? route('admin.programs.index', [...$kept, 'cursor' => $programs->nextCursor]) : null" label="Pages of the programs" />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
