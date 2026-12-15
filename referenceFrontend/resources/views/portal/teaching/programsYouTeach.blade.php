{{--
    "Classes you teach" on the Teaching page (App\Services\Portal\TeachingBoard, CERT-11, POR-12), drawn
    where the person is on a program's list of instructors. $taught is the refusal of its read, drawn in its
    place, or its rows (App\Support\Portal\TaughtProgram): each program by name, which opens the program's page in
    the modal, where its instructors read its reviews (EVT-47), "Teaching" or "Paused",
    and one small button, Pause my teaching or Resume my teaching, one press with no "are you sure", which sends
    `active` as 0 or 1 (App\Http\Controllers\Portal\Teaching\ChangeActive), with an empty version tag: the
    person is given no row of the program's list of instructors, so the server asks none. Beside it, Edit the class,
    which opens the page of the program's description and picture in the modal and whose save redraws
    the board (App\Http\Controllers\Portal\Teaching\ShowProgramText), drawn disabled where the program
    answers that the person is not on its list of instructors. Under a program, each open offer of the
    person's to teach it (App\Support\Portal\OpenTeachingOffer, EVT-18), in one line with Withdraw behind
    the kit's "are you sure" (App\Http\Controllers\Portal\Teaching\WithdrawTeachingOffer); a refused
    read of the offers ($offersRefused) is drawn over the rows.
--}}
@use('App\Http\Controllers\Portal\Teaching\ChangeActive')
@use('App\Http\Controllers\Portal\Teaching\WithdrawTeachingOffer')
@use('App\Support\Api\ShownRefusal')
<x-card title="Classes you teach" id="programsYouTeachTitle" testid="programsYouTeach" level="3" flush>
    @if ($taught instanceof ShownRefusal)
        <div class="card-body" data-testid="programsYouTeachRefused"><x-refusal :refusal="$taught" /></div>
    @else
        @if ($offersRefused !== null)
            <div class="card-body" data-testid="offersRefused"><x-refusal :refusal="$offersRefused" /></div>
        @endif
        <div class="list-group list-group-flush">
            @foreach ($taught as $program)
                <div class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="taughtProgram">
                    <div class="flex-fill">
                        <a class="d-block fw-bold" href="{{ $program->page }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeaching::BOARD }}" data-testid="taughtProgramPage">{{ $program->name }}</a>
                        @if ($program->active)
                            <x-status tone="success" data-testid="programActive">Teaching</x-status>
                        @else
                            <x-status tone="neutral" data-testid="programNotActive">Paused</x-status>
                        @endif
                    </div>
                    <form method="post" action="{{ $program->change }}" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeaching::BOARD }}">
                        @csrf
                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ChangeActive::FORM, null)" />
                        @method('PATCH')
                        <input type="hidden" name="{{ ChangeActive::ACTIVE }}" value="{{ $program->active ? '0' : '1' }}">
                        <x-button small :testid="$program->active ? 'markNotActive' : 'markActive'">{{ $program->active ? 'Pause my teaching' : 'Resume my teaching' }}</x-button>
                    </form>
                    <x-permitted-action :when="$program->editable" :label="\App\Http\Controllers\Portal\Teaching\ShowProgramText::TITLE" testid="editTaughtProgram" small :words="\App\Http\Controllers\Portal\Teaching\ShowProgramText::ONLY_INSTRUCTORS">
                        <x-button small :href="$program->edit" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeaching::BOARD" testid="editTaughtProgram">{{ \App\Http\Controllers\Portal\Teaching\ShowProgramText::TITLE }}</x-button>
                    </x-permitted-action>
                    @foreach ($program->offers as $offer)
                        <div class="w-100 d-flex flex-wrap align-items-center gap-2" data-testid="openOffer">
                            <span class="flex-fill text-secondary" data-testid="openOfferLine">{{ $offer->line }}</span>
                            <x-confirm-action :id="'withdrawOffer'.$offer->id" testid="withdrawOffer" label="Withdraw" title="Withdraw your offer?" confirm="Withdraw" method="delete"
                                              :action="$offer->withdraw" small :target="\App\Http\Controllers\Portal\Teaching\ShowTeaching::BOARD"
                                              :etag="old(WithdrawTeachingOffer::OFFER) === $offer->id ? \App\Support\Admin\RecordTags::forForm(request(), WithdrawTeachingOffer::FORM, $offer->etag) : $offer->etag">
                                <x-slot:fields><input type="hidden" name="{{ WithdrawTeachingOffer::OFFER }}" value="{{ $offer->id }}"></x-slot:fields>
                            </x-confirm-action>
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif
</x-card>
