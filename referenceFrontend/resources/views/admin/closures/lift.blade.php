{{--
    Lifting a closure, an act's page that is its form, sent to the review before the closure is lifted (EVT-27). $steps is the way back to the closure's page, keeping $kept, the page that page was opened from;
    $saveWhyOff why the button is drawn disabled, the kit's words or that posting announcements is needed;
    $typed the reopening announcement's fields as typed, with Ends alone of its moments; $transports the message
    transports or $transportsRefused; $idempotencyKey and $etag, the closure's version tag, which the review
    carries on to the press that lifts it. The button can be pressed from the start, and a refusal that names
    the announcement's fields as `announcement.title` is marked on the field it names, with what was typed kept.
--}}
@use('App\Http\Controllers\Admin\Closures\LiftClosure')
@use('App\Http\Controllers\Admin\Closures\ShowLiftClosure')
@use('App\Services\Admin\Closures\ClosurePages')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = LiftClosure::FORM;
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.admin :title="ShowLiftClosure::TITLE">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="ShowLiftClosure::TITLE" :steps="$steps" :form="ShowLiftClosure::FORM_ID" save="Lift the closure" :save-why-off="$saveWhyOff" part="liftHead" :changed="$faults->form === $form" />
    <div class="mh-record">
        <p class="text-secondary mh-record__line" data-testid="liftLine">For the closure from <x-moment :at="$closure->startsAt" /> until <x-moment :at="$closure->endsAt" />. The reopening announcement is posted when it is lifted.</p>
        <form id="{{ ShowLiftClosure::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.closures.reviewReopening', ['closureId' => $closure->id, ...$kept]) }}" data-mh-page data-testid="liftForm">
            @csrf
            <x-record-tag :etag="$etag" />
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @if ($refusal !== null)
                <div class="mh-record__refusal" data-testid="liftRefused"><x-refusal :refusal="$refusal" /></div>
            @endif
            @if ($saveWhyOff !== null)
                <div class="form-hint mb-3" data-testid="liftNoPermission">{{ $saveWhyOff }}</div>
            @endif
            <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                <x-record-section id="liftAnnouncement" title="Reopening announcement" card testid="sectionReopening">
                    @include('admin.announcements.fields', ['form' => $form, 'faultPrefix' => ClosurePages::ANNOUNCEMENT, 'typed' => $typed, 'period' => 'ends', 'endsAt' => $typed->endsAt,
                        'website' => $typed->websiteVisibility, 'transports' => $transports, 'transportsRefused' => $transportsRefused])
                </x-record-section>
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
