{{--
    The form that adds a picture to a class review (docs/design.md EVT-47), the page of its own that Add picture
    on the card Pictures from the class opens with script off, in the portal's layout or the public one
    ($layout) for the page a review's link opens: the person's grant ($grant), then one picture field, which
    sends $key once and draws every picture again before it is sent where the browser can (App\Enums\PictureField,
    public/assets/camera.js). It sends to $action, as multipart form data; Cancel leads back to the review ($back).
    A refusal is drawn in the server's words ($refusal), and beside the field where it names it ($fileFault).
--}}
@use('App\Enums\PictureField')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\ClassReviewPictureWords')
<x-dynamic-component :component="'layouts.'.$layout" :title="ClassReviewPictureWords::ADD_TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="ClassReviewPictureWords::ADD_TITLE" id="classReviewPicture" testid="addClassReviewPicture" :save="ClassReviewPictureWords::ADD" files :refusal="$refusal" :back="$back" :action="$action">
        <p class="text-secondary">{{ $grant }}</p>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <x-field id="class-review-picture" :field="ClassReviewPictureWords::FILE_FIELD" label="Picture" type="file" :picture="PictureField::ClassReviewPicture" accept="image/jpeg,image/png,image/webp" required testid="classReviewPictureFile" :error="$fileFault"
                 :hint="ClassReviewPictureWords::HINT" />
    </x-modal-page>
</x-dynamic-component>
