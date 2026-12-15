{{--
    The card Pictures from the class (docs/design.md EVT-47), which the person's page of their review in the
    portal and the page its link opens share, the part sessionReviewPictures: the person's grant under the title
    (App\Support\Portal\SessionReviewPictureWords::grant(), naming $organization), Add picture in its head and each
    picture of $review as a thumbnail with Remove behind the kit's "are you sure" box, acting in place.
    Add opens the form's own page ($new) in the modal, a page of its own with script off: its picture field, with
    Take a picture, draws every picture again before it is sent, so none leaves with its camera's metadata. It is
    drawn while the review is open to pictures ($open); a sixth is drawn disabled with "Five pictures at most.".
    $remove gives a picture's Remove its address. A refusal of the card's presses ($refusal) is drawn in it in
    the server's words. $src gives a thumbnail's address where the reader holds no person's credentials, as the
    link's reader does; null draws it at the pictures' one address.
--}}
@use('App\Support\Portal\SessionReviewPictureWords')
<x-card :title="SessionReviewPictureWords::TITLE" id="sessionReviewPicturesTitle" part="sessionReviewPictures" testid="sessionReviewPictures">
    @if ($open)
        <x-slot:actions>
            <x-permitted-action :when="count($review->pictures ?? []) < SessionReviewPictureWords::MOST" :label="SessionReviewPictureWords::ADD" :words="SessionReviewPictureWords::AT_MOST" testid="addSessionReviewPicture" small>
                <x-button small :href="$new" modal target="sessionReviewPictures" testid="addSessionReviewPicture">{{ SessionReviewPictureWords::ADD }}</x-button>
            </x-permitted-action>
        </x-slot:actions>
    @endif
    <p class="text-secondary" data-testid="sessionReviewPicturesGrant">{{ SessionReviewPictureWords::grant($organization) }}</p>
    @if ($refusal !== null)
        <div data-testid="sessionReviewPicturesRefused"><x-refusal :refusal="$refusal" /></div>
    @endif
    @if (($review->pictures ?? []) === [])
        <x-empty testid="noSessionReviewPictures">{{ SessionReviewPictureWords::NONE }}</x-empty>
    @else
        <x-gallery :label="SessionReviewPictureWords::TITLE">
            @foreach ($review->pictures ?? [] as $picture)
                <x-gallery.picture :picture="$picture" :src="$src === null ? null : $src($picture)" :alt="SessionReviewPictureWords::alt($loop->iteration)" testid="sessionReviewPicture">
                    @if ($remove !== null)
                        <x-confirm-action :id="'removeSessionReviewPicture'.$loop->iteration" testid="removeSessionReviewPicture" label="Remove" small :title="'Remove picture '.$loop->iteration.'?'" confirm="Remove" method="delete"
                                          :action="$remove($picture)" :level="3" target="sessionReviewPictures">
                            <p class="mb-0">{{ SessionReviewPictureWords::REMOVE_WORDS }}</p>
                        </x-confirm-action>
                    @endif
                </x-gallery.picture>
            @endforeach
        </x-gallery>
    @endif
</x-card>
