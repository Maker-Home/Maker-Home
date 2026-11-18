{{--
    The classes the person teaches (App\Http\Controllers\Portal\Teaching\ShowTeaching, POR-12): each
    ($classes, App\Support\Portal\TaughtClass) one link to its roster, with when and where and how many
    are registered and checked in, today's first, and the mark of a request to move or cancel it that waits. A
    class closed to its instructors with its attendance not submitted ($class->closed) is drawn with the
    line that says so, and its roster drawn disabled, never followed. With none, "No classes to teach". A refusal of the list
    ($refused) is shown in its place. The sentence of attendance just submitted is drawn at the top.
    Schedule a class leads to its form ($schedule), drawn only for a person who may schedule one.
--}}
@use('App\Http\Controllers\Portal\Teaching\ShowTeaching')
<x-layouts.portal :title="ShowTeaching::TITLE">
    <x-page-header :title="ShowTeaching::TITLE">
        <x-slot:actions>
            @if ($schedule !== null)
                <a class="btn btn-primary" href="{{ $schedule }}" data-testid="scheduleClass">Schedule a class</a>
            @endif
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')

    <x-card title="Classes" id="teachingTitle" testid="teachingClasses" flush>
        @if ($refused !== null)
            <div class="card-body"><x-refusal :refusal="$refused" /></div>
        @elseif ($classes === [])
            <div class="card-body"><x-empty icon="calendar-event" testid="nothingToTeach">No classes to teach</x-empty></div>
        @else
            <div class="list-group list-group-flush">
                @foreach ($classes as $class)
                    @if ($class->closed !== null)
                        <div class="list-group-item" data-testid="teachingClassClosed">
                            <span class="d-block fw-bold">{{ $class->title }}</span>
                            <span class="d-block text-secondary">{{ $class->whenAndWhere() }}</span>
                            <span class="d-block mb-2" data-testid="teachingClosed">{{ $class->closed }}</span>
                            <span class="btn btn-sm disabled" role="link" aria-disabled="true" data-testid="teachingRosterDisabled">Roster<span class="visually-hidden">, closed</span></span>
                        </div>
                    @else
                        <a class="list-group-item list-group-item-action" href="{{ $class->href }}" data-testid="teachingClass">
                            <span class="d-block fw-bold">{{ $class->title }}</span>
                            @if ($class->requested !== null)
                                <span class="badge bg-warning-lt" data-testid="changeRequested">{{ $class->requested }}</span>
                            @endif
                            <span class="d-block text-secondary">{{ $class->whenAndWhere() }}</span>
                            @if ($class->counts !== null)
                                <span class="d-block" data-testid="teachingCounts">{{ $class->counts }}</span>
                            @endif
                        </a>
                    @endif
                @endforeach
            </div>
        @endif
    </x-card>
</x-layouts.portal>
