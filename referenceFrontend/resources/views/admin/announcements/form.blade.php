{{--
    New announcement (App\Http\Controllers\Admin\Announcements\ShowAnnouncementForm, MSG-12, D317), a new record's
    page that is its form: the record head (<x-record-head>, the part #announcementNewHead) with Back alone to
    Announcements ($steps), Post where Save stands, and no More and no Discard; its button can be pressed from
    the start. Where the person may not post announcements ($saveWhyOff) the fields and Post are drawn disabled
    with the kit's words. It is one section, the card Announcement, so the head draws no links: the line that
    nothing is posted or sent until the person confirms, then the announcement's fields
    (admin.announcements.fields), with Starts ($startsAt, filled with now) and its drawn value ($startsAtShown),
    Ends ($endsAt, empty on a fresh form), $website chosen on a fresh form, and each transport in $transports,
    or $transportsRefused. $typed is what was typed and ticked, kept after a refusal or brought back from the
    review; null for a form opened afresh.

    The form (#announcementNewForm) is sent as a page (data-mh-page) to the review, which names each tick before
    anything is sent. It carries $idempotencyKey, which the review carries on to the press that posts. A refusal
    is drawn at the top of the form, and each field it names is marked, with what was typed kept.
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
