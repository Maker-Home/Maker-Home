{{--
    "Programs that need teachers" on the page of classes (App\Services\Portal\TeachingBoard, EVT-41, POR-12),
    drawn for every person signed in: under About teaching for a person who teaches nothing, at the foot
    for one who teaches. $needed is the refusal of its read, drawn in its place, or its cards
    (App\Support\Portal\ProgramNeedingTeachers), each drawn with the parts of a program on the page of
    classes: the mark, the name and the start of the description. A program applied for is marked "Waiting
    for an answer" on the right; one the person is on the list of and has paused offers Resume my teaching there,
    one press. A person applies from the page's one button, Interested in teaching a program, never from a
    card. With none, "No programs need teachers now".
--}}
@use('App\Enums\CalendarTone')
@use('App\Http\Controllers\Portal\Teaching\ChangeActive')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Portal\ProgramNeedingTeachers')
<x-card title="Programs that need teachers" id="programsNeedTeachersTitle" testid="programsNeedTeachers" level="3" flush>
    @if ($needed instanceof ShownRefusal)
        <div class="card-body" data-testid="programsNeedTeachersRefused"><x-refusal :refusal="$needed" /></div>
    @elseif ($needed === [])
        <div class="card-body"><x-empty icon="calendar-event" testid="noProgramsNeedTeachers">No programs need teachers now</x-empty></div>
    @else
        <div class="list-group list-group-flush">
            @foreach ($needed as $program)
                <div class="list-group-item d-flex flex-wrap justify-content-between align-items-start gap-3" data-testid="programNeedsTeachers">
                    <span class="d-flex flex-column align-items-start gap-1">
                        <span class="{{ CalendarTone::Teaching->classes() }}">{{ $program->mark }}</span>
                        <span class="fw-bold" data-testid="programNeedsTeachersName">{{ $program->name }}</span>
                        @if ($program->start !== '')
                            <span class="text-secondary" data-testid="programNeedsTeachersStart">{{ $program->start }}</span>
                        @endif
                    </span>
                    <span class="d-flex flex-column align-items-end gap-2">
                        @if ($program->waiting)
                            <x-status tone="warning" data-testid="applicationWaiting">{{ ProgramNeedingTeachers::WAITING }}</x-status>
                        @elseif ($program->markActive !== null)
                            <form method="post" action="{{ $program->markActive }}" data-mh-target="{{ \App\Http\Controllers\Portal\Classes\ShowClasses::BOARD }}">
                                @csrf
                                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ChangeActive::FORM, null)" />
                                @method('PATCH')
                                <input type="hidden" name="{{ ChangeActive::ACTIVE }}" value="1">
                                <x-button small testid="needMarkActive">Resume my teaching</x-button>
                            </form>
                        @endif
                    </span>
                </div>
            @endforeach
        </div>
    @endif
</x-card>
