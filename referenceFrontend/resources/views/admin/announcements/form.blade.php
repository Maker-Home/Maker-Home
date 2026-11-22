{{--
    The form of a new announcement (App\Http\Controllers\Admin\Announcements\ShowAnnouncementForm, MSG-12):
    the announcement's fields (admin.announcements.fields), with Starts ($startsAt, filled with now) and its
    drawn value ($startsAtShown), Ends ($endsAt, empty on a fresh form), $website chosen on a fresh form,
    and each transport in $transports, or $transportsRefused. $typed is what was typed and ticked, kept
    after a refusal or brought back from the confirm; null for a form opened afresh. The form carries
    $idempotencyKey, which its confirm carries on to the press that posts. Post opens the confirm, which
    names each tick before anything is sent. A form's own page (<x-modal-page>), which the list opens in a
    modal.
--}}
@use('App\Http\Controllers\Admin\Announcements\PostAnnouncement')
@use('App\Support\Admin\IdempotencyKeys')
@php($form = PostAnnouncement::FORM)
<x-layouts.admin title="New announcement" width="reading">
    <x-modal-page title="New announcement" id="announcementForm" testid="announcementForm" save="Post"
                  :back="route('admin.announcements.index')" :action="route('admin.announcements.review')" :refusal="$faults->refusalFor($form)">
        <x-slot:line>Nothing is posted or sent until you confirm.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.announcements.fields', ['form' => $form, 'typed' => $typed, 'period' => 'startsAndEnds', 'startsAt' => $startsAt, 'startsAtShown' => $startsAtShown, 'endsAt' => $endsAt,
            'website' => $website, 'transports' => $transports, 'transportsRefused' => $transportsRefused])
    </x-modal-page>
</x-layouts.admin>
