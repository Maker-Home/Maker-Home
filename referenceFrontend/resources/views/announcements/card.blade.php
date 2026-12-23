{{--
    The Announcements card of the member's home and the visitor's home (MSG-12): $announcements, the newest
    the caller is given (App\Services\Announcements\HomeAnnouncements), each its title, the day it was
    posted and its body drawn with its marks as a document's text is drawn
    (<x-feature::documents.version-body>), so nothing in it runs or loads from elsewhere. Not drawn where
    there is none.
--}}
@if ($announcements !== [])
    <x-card title="Announcements" id="announcementsCardTitle" testid="announcementsCard" class="mb-3">
        @foreach ($announcements as $announcement)
            <article @class(['mb-3' => ! $loop->last]) data-testid="homeAnnouncement">
                <h3 class="h4 mb-1">{{ $announcement['title'] }}</h3>
                <p class="text-secondary mb-2">{{ $announcement['day'] }}</p>
                <x-feature::documents.version-body :body="$announcement['text']" :level="3" />
            </article>
        @endforeach
    </x-card>
@endif
