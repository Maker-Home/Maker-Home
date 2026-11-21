{{--
    Ask about this (App\Http\Controllers\Portal\Teaching\Pay\ShowAskAboutEarning, INS-7), a page of its own
    made for a phone (<x-modal-page>): "Ask the treasurer about this line", the line's Class, Amount and
    Status where it is among the person's own ($line; nothing of any line where it is null), Your
    question, and Send. It
    carries the page of lines and the year it was opened from ($kept), so Send goes back to them. A refusal
    is drawn at the top in the server's words (asked already, or a line that is not found) and beside Your
    question where it names the note, what was typed kept. It carries $etag, the line's version tag as the
    page read it (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="askAboutEarning" testid="askAboutEarningForm" save="Send" method="put"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)" :etag="$etag">
        <x-slot:line>The treasurer reads it and answers on Your pay.</x-slot:line>
        @if ($line !== null)
            <dl class="row mb-3" data-testid="askLine">
                <dt class="col-5">Class</dt>
                <dd class="col-7" data-testid="askClass">{{ $line->event->title }}</dd>
                <dt class="col-5">Amount</dt>
                <dd class="col-7" data-testid="askAmount">{{ EarningWords::amount($line) }}</dd>
                <dt class="col-5">Status</dt>
                <dd class="col-7" data-testid="askStatus">{{ EarningWords::status($line) }}</dd>
            </dl>
        @endif
        @foreach ($kept as $field => $value)
            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
        @endforeach
        @include('admin.shared.field', ['form' => $form, 'field' => 'note', 'name' => 'note', 'label' => 'Your question', 'type' => 'textarea', 'required' => true, 'maxlength' => 2000, 'testid' => 'question'])
    </x-modal-page>
</x-layouts.portal>
