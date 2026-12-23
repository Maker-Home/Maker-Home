{{--
    New announcement, a new record's page that is its form, sent to the review before anything is posted
    (MSG-12). $steps is the way back, $saveWhyOff why Post is drawn disabled, $startsAt, $startsAtShown,
    $endsAt and $website the moments and the audience the fields start with, $transports the message transports
    or $transportsRefused the server's words where they could not be read, $typed what was typed and ticked
    after a refusal or back from the review, null for a form opened afresh, and $idempotencyKey the key the
    review carries on to the press that posts. Post can be pressed from the start, and a refusal is drawn at the
    top of the form with each field it names marked and what was typed kept.
--}}
@use('App\Http\Controllers\Admin\Announcements\PostAnnouncement')
@use('App\Http\Controllers\Admin\Announcements\ShowAnnouncementForm')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = PostAnnouncement::FORM;
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.admin :title="ShowAnnouncementForm::TITLE">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="ShowAnnouncementForm::TITLE" :steps="$steps" :form="ShowAnnouncementForm::FORM_ID" save="Post" :save-why-off="$saveWhyOff" part="announcementNewHead" :changed="$faults->form === $form" />
    <div class="mh-record">
        <form id="{{ ShowAnnouncementForm::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.announcements.review') }}" data-mh-page data-testid="announcementForm">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @if ($refusal !== null)
                <div class="mh-record__refusal" data-testid="announcementRefused"><x-refusal :refusal="$refusal" /></div>
            @endif
            @if ($saveWhyOff !== null)
                <div class="form-hint mb-3" data-testid="announcementNoPermission">{{ $saveWhyOff }}</div>
            @endif
            <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                <x-record-section id="announcementNewSection" title="Announcement" card testid="sectionAnnouncement">
                    <p class="text-secondary" data-testid="announcementLine">Nothing is posted or sent until you confirm.</p>
                    @include('admin.announcements.fields', ['form' => $form, 'typed' => $typed, 'period' => 'startsAndEnds', 'startsAt' => $startsAt, 'startsAtShown' => $startsAtShown, 'endsAt' => $endsAt,
                        'website' => $website, 'transports' => $transports, 'transportsRefused' => $transportsRefused])
                </x-record-section>
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
