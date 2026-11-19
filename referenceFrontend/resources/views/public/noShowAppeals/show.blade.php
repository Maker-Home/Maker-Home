{{--
    The page a no-show's appeal link opens (App\Http\Controllers\Public\NoShowAppeals\ShowNoShowAppealLink,
    EVT-22, SEC-32): the class ($classTitle), the day it ended ($day, where the class could be read) and
    the last day to appeal ($lastDay), then the field Reason and Send appeal, sending $idempotencyKey. It
    shows nothing else of the person or the registration. A refusal is shown above the form in the server's
    words, under Reason where it names the reason, with what was typed. Once sent ($sent) it says so alone.
    A refusal of the link's exchange or read that does not end the link ($readRefusal: a server that is
    down, too many requests) is drawn alone in the server's words.
    The page is the link's one record, so its form is a page of its own (`data-mh-page`).
--}}
@use('App\Http\Controllers\Portal\NoShows\NoShowAppealForm')
@use('App\Http\Controllers\Public\NoShowAppeals\ShowNoShowAppealLink')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.public :title="ShowNoShowAppealLink::TITLE" width="reading">
    <x-page-header :title="ShowNoShowAppealLink::TITLE" />
    <x-card :title="$sent ? 'Appeal sent' : ($readRefusal !== null ? 'Appeal' : $classTitle)" id="noShowAppealLinkTitle" testid="noShowAppealLink">
        @if ($readRefusal !== null)
            <div data-testid="noShowAppealLinkReadRefused"><x-refusal :refusal="$readRefusal" /></div>
        @elseif ($sent)
            <p class="mb-0" data-testid="noShowAppealLinkSent">{{ ShowNoShowAppealLink::SENT_WORDS }}</p>
        @else
            @php
                $form = ShowNoShowAppealLink::FORM;
                $fault = $faults->fieldFor($form, 'reason');
                $typed = $faults->form === $form ? old('reason', '') : '';
                $typed = is_string($typed) ? $typed : '';
            @endphp
            @if ($fault === null && $faults->refusalFor($form) !== null)
                <div data-testid="noShowAppealLinkRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
            @endif
            <dl class="mb-3" data-testid="noShowAppealLinkFacts">
                @if ($day !== null)
                    <dt>Day</dt>
                    <dd>{{ $day }}</dd>
                @endif
                <dt>Last day to appeal</dt>
                <dd>{{ $lastDay }}</dd>
            </dl>
            <form method="post" action="{{ $action }}" autocomplete="off" data-testid="noShowAppealLinkForm" data-mh-page>
                @csrf
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                <div class="mb-3">
                    <label class="form-label required" for="noShowAppealLink-reason">Reason</label>
                    <textarea @class(['form-control', 'is-invalid' => $fault !== null]) id="noShowAppealLink-reason" name="reason" rows="4" maxlength="{{ NoShowAppealForm::REASON_MAX }}" required
                              @if ($fault !== null) aria-invalid="true" aria-describedby="noShowAppealLink-reason-error" @endif>{{ $typed }}</textarea>
                    @if ($fault !== null)
                        <div class="invalid-feedback" id="noShowAppealLink-reason-error">{{ $fault }}</div>
                    @endif
                </div>
                <button type="submit" class="btn btn-primary" data-testid="noShowAppealLinkSend">Send appeal</button>
            </form>
        @endif
    </x-card>
</x-layouts.public>
