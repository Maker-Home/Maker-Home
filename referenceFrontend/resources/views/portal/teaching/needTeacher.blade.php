{{--
    "Classes that need a teacher" on the page of classes (App\Services\Portal\TeachingBoard, EVT-18, POR-12),
    drawn where the person is on a course's list of instructors. $needs is the refusal of its read, drawn
    in its place, or its rows (App\Support\Portal\TeachingNeed): first each course that needs a teacher,
    marked "Requested", with how many people want it; then each coming class with no instructor, marked
    "Scheduled", with when and where. A row the person offered to teach is marked "You offered" and offers
    Withdraw, behind the kit's "are you sure"; any other offers Offer to teach, a link to its form, which
    opens in the modal. With none, "No classes need a teacher".
--}}
@use('App\Support\Api\ShownRefusal')
<x-card title="Classes that need a teacher" id="needTeacherTitle" testid="needTeacher" level="3" flush>
    @if ($needs instanceof ShownRefusal)
        <div class="card-body" data-testid="needTeacherRefused"><x-refusal :refusal="$needs" /></div>
    @elseif ($needs === [])
        <div class="card-body"><x-empty icon="calendar-event" testid="nothingNeedsTeacher">No classes need a teacher</x-empty></div>
    @else
        <div class="list-group list-group-flush">
            @foreach ($needs as $index => $need)
                <div class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="needTeacherRow">
                    <div class="flex-fill">
                        <span class="d-block fw-bold">{{ $need->title }}</span>
                        @if ($need->requested)
                            <span class="badge bg-warning-lt" data-testid="needRequested">Requested</span>
                        @else
                            <span class="badge bg-secondary-lt" data-testid="needScheduled">Scheduled</span>
                        @endif
                        @if ($need->withdraw !== null)
                            <span class="badge bg-success-lt" data-testid="youOffered">You offered</span>
                        @endif
                        <span class="d-block text-secondary" data-testid="needLine">{{ $need->line }}</span>
                    </div>
                    @if ($need->withdraw !== null)
                        <x-confirm-action :id="'withdrawOffer'.$index" testid="withdrawOffer" label="Withdraw" title="Withdraw your offer?" confirm="Withdraw" method="delete"
                                          :action="$need->withdraw" small :target="\App\Http\Controllers\Portal\Classes\ShowClasses::BOARD"
                                          :etag="old(\App\Http\Controllers\Portal\Teaching\WithdrawTeachingOffer::OFFER) === $need->offerId ? \App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Teaching\WithdrawTeachingOffer::FORM, $need->etag) : $need->etag">
                            <x-slot:fields><input type="hidden" name="{{ \App\Http\Controllers\Portal\Teaching\WithdrawTeachingOffer::OFFER }}" value="{{ $need->offerId }}"></x-slot:fields>
                        </x-confirm-action>
                    @elseif ($need->offer !== null)
                        <a class="btn btn-sm btn-outline-primary" href="{{ $need->offer }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Classes\ShowClasses::BOARD }}" data-testid="offerToTeach">Offer to teach</a>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</x-card>
