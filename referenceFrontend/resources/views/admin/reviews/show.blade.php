{{--
    One session review as an admin reads it (App\Http\Controllers\Admin\Reviews\ShowSessionReview, EVT-47),
    a record to read (<x-modal-page readOnly>) that the list of reviews opens in the modal and that stands as
    a page of its own by its address, Close leading back to the list ($back): who wrote it, with their
    picture and a link to their page; the class with its day ($day); the program; where it stands; when it
    was asked, answered and closes; then every question with its answer and whether the words may be quoted
    (sessionReviews.answers), or, where it was not answered, that it was not. Then the section Pictures, the part
    adminSessionReviewPictures: each picture the person added as a thumbnail, with Approve, from the picture's
    version tag, or "Approved" and its moment, and Delete behind the kit's "are you sure" box, each acting in
    place and drawn disabled with the kit's words for an admin without its permission; a refusal drawn in it
    ($pictureRefusal). An admin who is not shown the review's pictures is drawn no section.
--}}
@use('App\ApiClient\SessionReviewState')
@use('App\Support\Admin\SessionReviewWords')
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" :back="$back" read-only testid="adminSessionReview" id="adminSessionReview">
        <dl class="mb-3" data-testid="adminSessionReviewFacts">
            <dt>Written by</dt>
            <dd>@if ($review->person !== null)<x-person-link :person="$review->person" />@else{{ '—' }}@endif</dd>
            <dt>Class</dt>
            <dd>{{ $day === null ? $review->session->title : $review->session->title.', '.$day }}</dd>
            <dt>Program</dt>
            <dd>{{ $review->program->name }}</dd>
            <dt>Status</dt>
            <dd><x-status :tone="SessionReviewWords::tone($review->state)">{{ SessionReviewWords::state($review->state) }}</x-status></dd>
            <dt>Asked</dt>
            <dd><x-moment :at="$review->askedAt" /></dd>
            @if ($review->answeredAt !== null)
                <dt>Answered</dt>
                <dd><x-moment :at="$review->answeredAt" /></dd>
            @else
                <dt>Closes</dt>
                <dd class="mb-0"><x-moment :at="$review->closesAt" /></dd>
            @endif
        </dl>
        @if ($review->state === SessionReviewState::Answered)
            @include('reviews.answers', ['review' => $review])
        @else
            <x-empty testid="adminSessionReviewUnanswered">Not answered</x-empty>
        @endif
        @if ($review->pictures !== null)
        <x-card title="Pictures" id="adminSessionReviewPicturesTitle" part="adminSessionReviewPictures" testid="adminSessionReviewPictures" :level="3" class="mt-3">
            @if ($pictureRefusal !== null)
                <div data-testid="adminSessionReviewPicturesRefused"><x-refusal :refusal="$pictureRefusal" /></div>
            @endif
            @if ($review->pictures === [])
                <x-empty testid="adminSessionReviewNoPictures">No pictures</x-empty>
            @else
                <x-gallery label="Pictures">
                    @foreach ($review->pictures as $picture)
                        <x-gallery.picture :picture="$picture" :alt="'Picture '.$loop->iteration" testid="adminSessionReviewPicture">
                            @if ($picture->approvedAt !== null)
                                <span class="text-secondary small" data-testid="adminSessionReviewPictureApproved">Approved <x-moment :at="$picture->approvedAt" /></span>
                            @else
                                <x-permitted-action operation="approveSessionReviewPicture" label="Approve" testid="approveSessionReviewPicture" small>
                                    <form method="post" action="{{ route('admin.reviews.pictures.approve', ['sessionReviewId' => $review->id, 'sessionReviewPictureId' => $picture->id]) }}" data-mh-target="adminSessionReviewPictures" data-testid="approveSessionReviewPictureForm">
                                        @csrf
                                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Reviews\ShowSessionReview::PICTURES_FORM, $picture->etag, $picture->id)" :of="$picture->id" />
                                        <x-button small testid="approveSessionReviewPicture" :of="'picture '.$loop->iteration">Approve</x-button>
                                    </form>
                                </x-permitted-action>
                            @endif
                            <x-permitted-action operation="removeSessionReviewPicture" label="Delete" testid="deleteSessionReviewPicture" small>
                                <x-confirm-action :id="'deleteSessionReviewPicture'.$loop->iteration" testid="deleteSessionReviewPicture" label="Delete" small :title="'Delete picture '.$loop->iteration.'?'" confirm="Delete" method="delete"
                                                  :action="route('admin.reviews.pictures.remove', ['sessionReviewId' => $review->id, 'sessionReviewPictureId' => $picture->id])" :level="3" target="adminSessionReviewPictures">
                                    <p class="mb-0">It is taken off the program's page too, if it was shown there.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        </x-gallery.picture>
                    @endforeach
                </x-gallery>
            @endif
        </x-card>
        @endif
    </x-modal-page>
</x-layouts.admin>
