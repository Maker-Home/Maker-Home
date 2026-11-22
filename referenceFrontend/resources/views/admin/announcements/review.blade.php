{{--
    The confirm before an announcement is posted (App\Http\Controllers\Admin\Announcements\ReviewAnnouncement,
    MSG-12): its title, then when it is shown, who sees it on the website and each tick, in plain words
    ($lines), so the person sees when and everywhere it goes
    before anything is sent, and that what is sent cannot be taken back. Its form carries the whole form,
    the form's idempotency key included ($input->hidden()), to Post, which posts it once and may ask the
    person to confirm it is them; Back, sent to the same address, posts nothing and draws the form again
    with what was typed and the same key. A form's own page
    (<x-modal-page>), which the modal that held the form shows in its place.
--}}
<x-layouts.admin title="Post this announcement?" width="reading">
    <x-modal-page title="Post this announcement?" id="announcementReview" testid="announcementReview" save="Post"
                  :back="route('admin.announcements.index')" :action="route('admin.announcements.store')">
        <x-slot:line>Nothing is posted or sent until you press Post.</x-slot:line>
        @foreach ($input->hidden() as $field)
            <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
        @endforeach
        <p class="fw-bold mb-2" data-testid="reviewTitle">{{ $input->title }}</p>
        <ul data-testid="reviewLines">
            @foreach ($lines as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
        <p class="text-secondary">What is sent can't be taken back. You may be asked to confirm it is you.</p>
        <x-slot:actions>
            <button type="submit" class="btn btn-secondary" name="press" value="{{ \App\Http\Controllers\Admin\Announcements\PostAnnouncement::BACK }}" data-testid="reviewBack">Back</button>
        </x-slot:actions>
    </x-modal-page>
</x-layouts.admin>
