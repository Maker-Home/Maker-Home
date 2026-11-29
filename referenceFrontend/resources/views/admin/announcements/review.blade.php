{{--
    The review before an announcement is posted (App\Http\Controllers\Admin\Announcements\ReviewAnnouncement,
    MSG-12), a step of New announcement drawn as a page of its own: its title, then when it is shown, who sees it
    on the website and each tick, in plain words ($lines), so the person sees when and everywhere it goes before
    anything is sent, and that what is sent cannot be taken back. Its one form carries the whole of the New
    page's form, its idempotency key included ($input->hidden()), to the New page's own address: Post posts it
    once and may ask the person to confirm it is them, the dialog drawn over the New page; Back posts nothing and
    draws the New page again with what was typed and the same key.
--}}
@use('App\Http\Controllers\Admin\Announcements\PostAnnouncement')
<x-layouts.admin title="Post this announcement?">
    <x-page-header title="Post this announcement?">Nothing is posted or sent until you press Post.</x-page-header>
    <form method="post" action="{{ route('admin.announcements.store') }}" data-mh-page data-testid="announcementReview">
        @csrf
        @foreach ($input->hidden() as $field)
            <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
        @endforeach
        <x-card title="Announcement" id="announcementReviewTitle" testid="announcementReviewCard" class="mb-3">
            <p class="fw-bold mb-2" data-testid="reviewTitle">{{ $input->title }}</p>
            <ul class="mb-0" data-testid="reviewLines">
                @foreach ($lines as $line)
                    <li>{{ $line }}</li>
                @endforeach
            </ul>
        </x-card>
        <p class="form-hint">What is sent can't be taken back. You may be asked to confirm it is you.</p>
        <div class="btn-list">
            <x-button variant="primary" testid="reviewPost">Post</x-button>
            <x-button name="press" :value="PostAnnouncement::BACK" testid="reviewBack">Back</x-button>
        </div>
    </form>
</x-layouts.admin>
