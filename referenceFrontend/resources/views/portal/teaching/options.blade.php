{{--
    The class's options (App\Http\Controllers\Portal\Teaching\ShowClassOptions, POR-12), which Class options
    in the head of the teaching card opens in the kit's modal: everything about the class that is not check-in, in
    sections with small headings, each drawn only where it has an act. A page of its own with script off, in the
    portal's layout. The title, "Class options", and under it the class's title with its when and where
    ($whenWhere).

    At the top, while a request of the class waits for an admin, its notice ($pending) with its reason, the day it
    was asked and Withdraw behind the kit's "are you sure", whose press redraws the card. People: Message the class
    (portal.teaching.messageAct). This session: Note (portal.teaching.noteAct) and Links (portal.teaching.linksAct),
    two up, then Ask to move and Ask to cancel ($ask), each opening its form in the same dialog, or Move and Cancel
    class where a change by the person is made at once ($ask['atOnce']), whose saved form leads to the card drawn
    whole; neither is drawn while a request waits unless they read Move and Cancel class. Check-in tablets: the
    card of the tablets (hardware.tablet.card), whose presses come back to this page, so it is drawn again in the
    dialog with the tablet's new state or the press's refusal. The class: Edit the class
    (portal.teaching.editProgramAct). Money: Ask for a reimbursement ($reimbursements), opening its form in the same
    dialog (portal.reimbursements.ask), drawn disabled with the kit's sentence for a person who may not ask. Close,
    back to the card ($back), the box's own (<x-modal-page>, drawn to read).

    The page stays in the modal (data-mh-modal-stays): a link of it marked for the modal opens its form in the same
    dialog, and a press whose answer leads to the card closes the dialog and redraws the parts Class options names
    (ShowTeachingCard::FOOT). Each act is drawn disabled with the kit's sentence where the person may not use it,
    never left out. A refusal of Withdraw that names no place is drawn at the top ($refused['foot']).
--}}
@use('App\Http\Controllers\Portal\Teaching\ShowTeachingCard')
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" :back="$back" read-only stays id="classOptions" testid="classOptionsSheet" class="mh-roster-sheet">
        <x-slot:line>{{ $session->title }}@if ($whenWhere !== '') · {{ $whenWhere }}@endif</x-slot:line>
        <div id="cardFoot" data-mh-part data-testid="classActs">
            @if ($refused['foot'] !== null)
                <div data-testid="footRefused"><x-refusal :refusal="$refused['foot']" /></div>
            @endif
            @if ($pending !== null)
                <x-alert tone="info" data-testid="changeRequestPending">
                    <p class="mb-1 fw-medium">{{ $pending['words'] }}</p>
                    @if ($pending['reason'] !== null)
                        <p class="mb-1" data-testid="changeRequestReason">{{ $pending['reason'] }}</p>
                    @endif
                    @if ($pending['asked'] !== null)
                        <p class="mb-2 text-secondary" data-testid="changeRequestAsked">Asked {{ $pending['asked'] }}</p>
                    @endif
                    <x-confirm-action id="withdrawChangeRequest" testid="withdrawBox" label="Withdraw" title="Withdraw this request?" confirm="Withdraw" method="delete"
                                      :action="$pending['withdraw']" small :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT"
                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Teaching\WithdrawChangeRequest::FORM, $pending['etag'] ?? null)" />
                </x-alert>
            @endif
            @if ($message !== null)
                <div class="mh-sheet-section" data-testid="optionsPeople">
                    <h2 class="mh-sheet-section__title">People</h2>
                    @include('portal.teaching.messageAct')
                </div>
            @endif
            @if ($noteAct !== null || $linksAct !== null || $ask !== null)
                <div class="mh-sheet-section" data-testid="optionsSession">
                    <h2 class="mh-sheet-section__title">This session</h2>
                    @if ($noteAct !== null || $linksAct !== null)
                        <div class="mh-sheet-section__pair">
                            @include('portal.teaching.noteAct')
                            @include('portal.teaching.linksAct')
                        </div>
                    @endif
                    @if ($ask !== null)
                        <div class="mh-sheet-section__pair" data-testid="askForChange">
                            @if ($ask['atOnce'])
                                <x-button class="w-100" :href="$ask['move']" modal testid="askToMove" data-mh-page>{{ $ask['moveWords'] }}</x-button>
                                <x-button class="w-100" :href="$ask['cancel']" modal testid="askToCancel" data-mh-page>{{ $ask['cancelWords'] }}</x-button>
                            @else
                                <x-button class="w-100" :href="$ask['move']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT" testid="askToMove">{{ $ask['moveWords'] }}</x-button>
                                <x-button class="w-100" :href="$ask['cancel']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT" testid="askToCancel">{{ $ask['cancelWords'] }}</x-button>
                            @endif
                        </div>
                    @endif
                </div>
            @endif
            @if ($tablets !== null)
                <div class="mh-sheet-section" data-testid="optionsTablets">
                    @include('hardware.tablet.card', ['tablets' => $tablets])
                </div>
            @endif
            @if ($editProgram !== null)
                <div class="mh-sheet-section" data-testid="optionsClass">
                    <h2 class="mh-sheet-section__title">The class</h2>
                    @include('portal.teaching.editProgramAct')
                </div>
            @endif
            @if ($reimbursements !== null)
                <div class="mh-sheet-section" data-testid="optionsMoney">
                    <h2 class="mh-sheet-section__title">Money</h2>
                    <x-permitted-action operation="createReimbursementRequest" :relationships="$reimbursements['relationships']" :label="ShowTeachingCard::ASK_FOR_REIMBURSEMENT" testid="askReimbursement" class="w-100">
                        <x-button class="w-100" :href="$reimbursements['ask']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT" testid="askReimbursement">{{ ShowTeachingCard::ASK_FOR_REIMBURSEMENT }}</x-button>
                    </x-permitted-action>
                </div>
            @endif
        </div>
    </x-modal-page>
</x-layouts.portal>
