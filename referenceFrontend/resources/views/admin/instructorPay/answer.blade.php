{{--
    Answer (App\Http\Controllers\Admin\InstructorPay\ShowAnswerQuestion, INS-7): "Answer {name}", with the
    line's class, amount and status as the server answers them, the instructor's question ($question) and
    when it was asked ($time), then Answer, the treasurer's words to the instructor, and Send. It is a form's
    own page (<x-modal-page>), carrying the page of the tab it was opened from ($cursor). A refusal is drawn
    at the top in the server's words, and beside Answer where it names the note, what was typed kept. A
    question answered already, opened by its address or after an Answer sent again, is drawn with its
    answer and no form, and with no refusal: a second Answer is refused as not found only because the
    first was taken.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs')
@use('App\Http\Controllers\Admin\InstructorPay\ShowAnswerQuestion')
@php
    $form = ShowAnswerQuestion::FORM;
    $title = 'Answer '.$line->instructor->name;
    $back = InstructorPayTabs::atPage(route('admin.instructorPay.questions'), $cursor);
@endphp
<x-layouts.admin :title="$title" width="reading">
    @if ($question->answer !== null)
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ $title }}" data-mh-modal-title-id="answerQuestionTitle" aria-labelledby="answerQuestionTitle" data-testid="questionAnsweredAlready">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="answerQuestionTitle">{{ $title }}</h1>
            </header>
            <div class="mh-modal__answer">
                <p>This question is answered already.</p>
                <p class="mb-0" data-testid="answerGiven">{{ $question->answer }}</p>
            </div>
            <footer class="mh-modal__actions">
                <a class="btn btn-outline-secondary" href="{{ $back }}" data-mh-modal-close>Close</a>
            </footer>
        </section>
    @else
        <x-modal-page :title="$title" id="answerQuestion" testid="answerQuestionForm" save="Send" method="put" :back="$back"
                      :action="route('admin.instructorPay.answer', ['eventId' => $line->event->id, 'instructorEarningId' => $line->id])" :refusal="$faults->refusalFor($form)"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $line->etag)">
            <x-slot:line>The instructor reads the answer with the line on their page of pay.</x-slot:line>
            @if ($cursor !== null)
                <input type="hidden" name="cursor" value="{{ $cursor }}">
            @endif
            <dl class="row mb-3">
                <dt class="col-5">Class</dt>
                <dd class="col-7" data-testid="answerClass">{{ $line->event->title }}</dd>
                <dt class="col-5">Amount</dt>
                <dd class="col-7" data-testid="answerAmount">{{ EarningWords::amount($line) }}</dd>
                <dt class="col-5">Status</dt>
                <dd class="col-7">{{ EarningWords::status($line) }}</dd>
            </dl>
            <h2 class="h4">The question</h2>
            <p class="mb-1" data-testid="answerQuestionNote">{{ $question->note }}</p>
            <p class="text-secondary" data-testid="answerAskedAt">Asked {{ $time->show($question->askedAt) }}</p>
            @include('admin.shared.field', ['form' => $form, 'field' => 'note', 'name' => 'note', 'label' => 'Answer', 'type' => 'textarea', 'required' => true, 'value' => '', 'testid' => 'answerNote'])
        </x-modal-page>
    @endif
</x-layouts.admin>
