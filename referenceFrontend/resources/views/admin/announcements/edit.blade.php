{{--
    The form that changes an announcement (App\Http\Controllers\Admin\Announcements\ShowAnnouncementEdit,
    MSG-12): its title and its body, with the marks it may use, and the version tag the save sends. Where it
    went is not offered, since what was sent stays sent. After a refusal what was typed is put back and each
    field the API names is marked. A form's own page (<x-modal-page>), which the announcement's page opens
    in a modal.
--}}
@use('App\Http\Controllers\Admin\Announcements\ChangeAnnouncement')
@php
    $form = ChangeAnnouncement::FORM;
@endphp
<x-layouts.admin :title="'Edit '.$announcement->title" width="reading">
    <x-modal-page :title="'Edit '.$announcement->title" id="announcementEdit" testid="announcementEdit" save="Save" method="patch"
                  :back="route('admin.announcements.show', ['announcementId' => $announcement->id])" :action="route('admin.announcements.change', ['announcementId' => $announcement->id])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $announcement->etag)">
        <x-slot:line>The homes show the change. What was sent stays sent.</x-slot:line>
        @include('admin.shared.field', ['form' => $form, 'field' => 'title', 'name' => 'title', 'label' => 'Title', 'required' => true, 'autocomplete' => 'off', 'maxlength' => 200, 'value' => $announcement->title, 'testid' => 'announcementTitle'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'body', 'name' => 'body', 'label' => 'Body', 'type' => 'textarea', 'rows' => 8, 'required' => true, 'value' => $announcement->body, 'testid' => 'announcementBody',
            'hint' => 'Plain text with the marks below. Everything else shows exactly as typed, a tag or a script included.'])
        @include('admin.announcements.marks')
    </x-modal-page>
</x-layouts.admin>
