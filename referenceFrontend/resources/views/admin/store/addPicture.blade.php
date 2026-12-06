{{--
    The form that adds a picture to an item of the Store (App\Http\Controllers\Admin\Store\ShowAddItemPicture,
    SVC-1): one picture field, which sends $pictureKey once, with its limits under it; a refusal is drawn
    in the API's words where the box draws one, and beside the field where it names the field. Its field is a picture field (App\Enums\PictureField,
    public/assets/camera.js, which this page and the item's page load): a chosen picture longer than the kit
    draws one, or larger in bytes than the API takes, is made smaller in the browser before it is sent. A
    form's own page (<x-modal-page>), sent as multipart form data, which Add picture on the item's card
    Pictures opens in a modal; its save redraws the card (itemPictures).
--}}
@use('App\Enums\PictureField')
@use('App\Http\Controllers\Admin\Store\AddItemPicture')
@use('App\Http\Controllers\Admin\Store\ShowAddItemPicture')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refusal = $faults->refusalFor(AddItemPicture::FORM);
    $fileFault = $faults->fieldFor(AddItemPicture::FORM, AddItemPicture::FILE_FIELD);
@endphp
<x-layouts.admin :title="ShowAddItemPicture::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page operation="addItemPicture" :title="ShowAddItemPicture::TITLE" id="itemPicture" testid="addPicture" save="Add picture" files :refusal="$refusal"
                  :back="route('admin.store.show', ['itemId' => $itemId])" :action="route('admin.store.pictures.add', ['itemId' => $itemId])">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $pictureKey }}">
        <x-field id="item-picture" :field="AddItemPicture::FILE_FIELD" label="Picture" type="file" :picture="PictureField::ItemPicture" accept="image/jpeg,image/png,image/webp" required testid="pictureFile" :error="$fileFault"
                 hint="JPEG, PNG or WebP, up to 10 MB. Shown to everyone who can see the item." />
    </x-modal-page>
</x-layouts.admin>
