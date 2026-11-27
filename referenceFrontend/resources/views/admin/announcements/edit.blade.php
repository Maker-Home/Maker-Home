{{--
    The form that changes an announcement (App\Http\Controllers\Admin\Announcements\ShowAnnouncementEdit,
    MSG-12): its title and its body, with the marks it may use; Starts ($startsAt), which may be changed
    while it is scheduled ($startEditable) and is drawn disabled once it has started; Ends ($endsAt); each
    moment carrying beside it the moment it showed; Website, Everyone or Signed in only; and the version tag
    the save sends. Where it went is not offered, since the ticks are fixed. After a refusal what was typed
    is put back and each field the API names is marked. A form's own page (<x-modal-page>), which the
    announcement's page opens in a modal; each field takes the modal's whole width and the radios stand one
    under the other, so it fits a phone.
--}}
@use('App\ApiClient\AnnouncementWebsiteVisibility')
@use('App\Http\Controllers\Admin\Announcements\AnnouncementInput')
@use('App\Http\Controllers\Admin\Announcements\AnnouncementWords')
@use('App\Http\Controllers\Admin\Announcements\ChangeAnnouncement')
@php
    $form = ChangeAnnouncement::FORM;
    $chosen = $announcement->websiteVisibility instanceof AnnouncementWebsiteVisibility ? $announcement->websiteVisibility->value : $announcement->websiteVisibility;
    $website = $faults->form === $form ? old(AnnouncementInput::WEBSITE, $chosen) : $chosen;
@endphp
<x-layouts.admin :title="'Edit '.$announcement->title" width="reading">
    <x-modal-page :title="'Edit '.$announcement->title" id="announcementEdit" testid="announcementEdit" save="Save" method="patch"
                  :back="route('admin.announcements.show', ['announcementId' => $announcement->id])" :action="route('admin.announcements.change', ['announcementId' => $announcement->id])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $announcement->etag)">
        <x-slot:line>The homes show the change. What was sent stays sent.</x-slot:line>
        <x-field :form="$form" :faults="$faults" field="title" label="Title" :value="$announcement->title" required autocomplete="off" maxlength="200" testid="announcementTitle" />
        <x-field :form="$form" :faults="$faults" field="body" label="Body" type="textarea" :value="$announcement->body" required hint="Plain text with the marks below. Everything else shows exactly as typed, a tag or a script included." rows="8" testid="announcementBody" />
        @include('admin.announcements.marks')
        <x-field :form="$form" :faults="$faults" :field="AnnouncementInput::STARTS" :name="AnnouncementInput::STARTS" label="Starts" type="datetime-local" :value="$startsAt" :hint="$startEditable ? null : 'It has started.'" testid="announcementStarts" :disabled="! $startEditable" />
        <input type="hidden" name="{{ AnnouncementInput::STARTS.ChangeAnnouncement::SHOWN }}" value="{{ $announcement->startsAt->format(DATE_ATOM) }}">
        <x-field :form="$form" :faults="$faults" :field="AnnouncementInput::ENDS" :name="AnnouncementInput::ENDS" label="Ends" type="datetime-local" :value="$endsAt" required testid="announcementEnds" />
        <input type="hidden" name="{{ AnnouncementInput::ENDS.ChangeAnnouncement::SHOWN }}" value="{{ $announcement->endsAt->format(DATE_ATOM) }}">

        <fieldset class="mb-3" data-testid="website">
            <legend class="form-label">Website</legend>
            @foreach (AnnouncementWords::WEBSITE as $value => $words)
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="{{ AnnouncementInput::WEBSITE }}" value="{{ $value }}" @checked($website === $value) data-testid="website-{{ $value }}">
                    <span class="form-check-label">{{ $words }}</span>
                </label>
            @endforeach
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
