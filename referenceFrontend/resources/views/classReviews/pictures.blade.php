{{--
    The card Pictures from the class (docs/design.md EVT-47), which the person's page of their review in the
    portal and the page its link opens share, the part classReviewPictures: the person's grant under the title
    (App\Support\Portal\ClassReviewPictureWords::grant(), naming $organization), Add picture in its head and each
    picture of $review as a thumbnail with Remove behind the kit's "are you sure" box, acting in place.
    Add opens the file chooser and sends the picture as it is chosen (<x-choose-file>, a picture field that draws
    every picture again before it is sent, so none leaves with its camera's metadata); with script off it opens
    the form's own page ($new). It is drawn while the review is open to pictures ($open); a sixth is drawn
    disabled with "Five pictures at most.". $add is the address Add sends to, with the idempotency key $key;
    $remove gives a picture's Remove its address. A refusal of the card's presses ($refusal) is drawn in it in
    the server's words. $src gives a thumbnail's address where the reader holds no person's credentials, as the
    link's reader does; null draws it at the pictures' one address.
--}}
@use('App\Enums\PictureField')
@use('App\Support\Portal\ClassReviewPictureWords')
<x-card :title="ClassReviewPictureWords::TITLE" id="classReviewPicturesTitle" part="classReviewPictures" testid="classReviewPictures">
    @if ($open)
        <x-slot:actions>
            <x-permitted-action :when="count($review->pictures ?? []) < ClassReviewPictureWords::MOST" :label="ClassReviewPictureWords::ADD" :words="ClassReviewPictureWords::AT_MOST" testid="addClassReviewPicture" small>
                <x-button small :href="$new" target="classReviewPictures" testid="addClassReviewPicture" data-mh-choose-file="classReviewPictureFile">{{ ClassReviewPictureWords::ADD }}</x-button>
                <x-choose-file id="classReviewPictureFile" :action="$add" :field="ClassReviewPictureWords::FILE_FIELD" :key="$key" :picture="PictureField::ClassReviewPicture" accept="image/jpeg,image/png,image/webp" />
            </x-permitted-action>
        </x-slot:actions>
    @endif
    <p class="text-secondary" data-testid="classReviewPicturesGrant">{{ ClassReviewPictureWords::grant($organization) }}</p>
    @if ($refusal !== null)
        <div data-testid="classReviewPicturesRefused"><x-refusal :refusal="$refusal" /></div>
    @endif
    @if (($review->pictures ?? []) === [])
        <x-empty testid="noClassReviewPictures">{{ ClassReviewPictureWords::NONE }}</x-empty>
    @else
        <x-gallery :label="ClassReviewPictureWords::TITLE">
            @foreach ($review->pictures ?? [] as $picture)
                <x-gallery.picture :picture="$picture" :src="$src === null ? null : $src($picture)" :alt="ClassReviewPictureWords::alt($loop->iteration)" testid="classReviewPicture">
                    @if ($remove !== null)
                        <x-confirm-action :id="'removeClassReviewPicture'.$loop->iteration" testid="removeClassReviewPicture" label="Remove" small :title="'Remove picture '.$loop->iteration.'?'" confirm="Remove" method="delete"
                                          :action="$remove($picture)" :level="3" target="classReviewPictures">
                            <p class="mb-0">{{ ClassReviewPictureWords::REMOVE_WORDS }}</p>
                        </x-confirm-action>
                    @endif
                </x-gallery.picture>
            @endforeach
        </x-gallery>
    @endif
</x-card>
