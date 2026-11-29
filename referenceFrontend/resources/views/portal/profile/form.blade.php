{{--
    The form of a profile, one's own (App\Http\Controllers\Portal\Profile\ShowProfile) or a child's their
    guardian keeps (ShowChild), which the page draws inside the part that every press that moves the record's
    version tag redraws (#profileDetails, #childDetails): the form $formId, a PATCH to the page's own address ($action), which the head's Save
    sends and Discard draws again, acting in place and redrawing the head and this part, and on one's own, for a person who signs in, the
    section Email (ShowProfile::EMAIL where they sign in, ShowProfile::DETAILS where not, ShowChild::DETAILS). One's own is sent as a file, for
    the photo. It carries $etag, the record's version tag as the page read it (App\Support\Admin\RecordTags).
    Above its one section, the refusal of the form where it is not said beside a group of its own, the photo or
    More about you, and, where a later call was refused after an earlier one saved, $othersSaved, the line
    that says so (App\Support\Admin\SeveralCallSave). The section Details holds Name and contact and
    Emergency contact (portal.profile.detailsFields), and on one's own More about you
    (portal.profile.moreFields), with the card Photo beside them (portal.profile.photoFields). No other form
    stands inside this one: the address for messages is a section of its own after it.
--}}
@use('App\Http\Controllers\Portal\Profile\UpdateProfile')
@php
    $refusal = $faults->refusalFor($form);
    $besideItsGroup = $refusal !== null && in_array($refusal->message, array_intersect_key($refusal->fields, [UpdateProfile::PHOTO_FIELD => true, UpdateProfile::VALUES_FIELD => true]), true);
@endphp
<form id="{{ $formId }}" class="mh-record__form" method="post" action="{{ $action }}"
      @if ($own) @if ($person->signInAddress !== null) data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::EMAIL }}" @else data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::DETAILS }}" @endif enctype="multipart/form-data" data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}" @else data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowChild::DETAILS }}" @endif data-testid="{{ $form }}Form">
    @csrf
    @method('PATCH')
    <x-record-tag :etag="$etag" />
    @if ($refusal !== null && ! $besideItsGroup)
        <div class="mh-record__refusal" data-testid="detailsRefused"><x-refusal :refusal="$refusal" /></div>
    @endif
    @if ($othersSaved !== null)
        <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
    @endif
    <x-record-section id="detailsSection" title="Details" testid="sectionDetails">
        @include('portal.profile.detailsFields')
        @if ($own)
            @include('portal.profile.moreFields')
            <x-slot:side>
                @include('portal.profile.photoFields')
            </x-slot:side>
        @endif
    </x-record-section>
</form>
