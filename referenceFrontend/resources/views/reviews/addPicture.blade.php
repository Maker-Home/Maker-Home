{{--
    The form that adds a picture to a session review (docs/design.md EVT-47), which Add picture on the card
    Pictures from the class opens in the modal, or as a page of its own with script off, in the portal's layout or the public one
    ($layout) for the page a review's link opens: the person's grant ($grant), then one picture field, which
    sends $key once and draws every picture again before it is sent where the browser can (App\Enums\PictureField,
    public/assets/camera.js). It sends to $action, as multipart form data; Cancel leads back to the review ($back).
    A refusal is drawn in the server's words ($refusal), and beside the field where it names it ($fileFault).
--}}
@use('App\Enums\PictureField')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\SessionReviewPictureWords')
<x-dynamic-component :component="'layouts.'.$layout" :title="SessionReviewPictureWords::ADD_TITLE" width="reading">
    <x-modal-page :title="SessionReviewPictureWords::ADD_TITLE" id="sessionReviewPicture" testid="addSessionReviewPicture" :save="SessionReviewPictureWords::ADD" files :refusal="$refusal" :back="$back" :action="$action">
        <p class="text-secondary">{{ $grant }}</p>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <x-field id="class-review-picture" :field="SessionReviewPictureWords::FILE_FIELD" label="Picture" type="file" :picture="PictureField::SessionReviewPicture" accept="image/jpeg,image/png,image/webp" required testid="sessionReviewPictureFile" :error="$fileFault"
                 :hint="SessionReviewPictureWords::HINT" />
    </x-modal-page>
</x-dynamic-component>
