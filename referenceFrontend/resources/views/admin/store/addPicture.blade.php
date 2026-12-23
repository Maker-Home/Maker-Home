{{--
    The form that adds a picture to an item (SVC-1), a form's own page (<x-modal-page>) sent as multipart form
    data: one picture field (App\Enums\PictureField), which sends $pictureKey once, with its limits under it.
    A picture longer than the kit draws, or larger in bytes than the API takes, is made smaller in the browser
    before it is sent. Its save redraws the card Pictures.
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
    <x-modal-page operation="addItemPicture" :title="ShowAddItemPicture::TITLE" id="itemPicture" testid="addPicture" save="Add picture" files :refusal="$refusal"
                  :back="route('admin.store.show', ['itemId' => $itemId])" :action="route('admin.store.pictures.add', ['itemId' => $itemId])">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $pictureKey }}">
        <x-field id="item-picture" :field="AddItemPicture::FILE_FIELD" label="Picture" type="file" :picture="PictureField::ItemPicture" accept="image/jpeg,image/png,image/webp" required testid="pictureFile" :error="$fileFault"
                 hint="JPEG, PNG or WebP, up to 10 MB. Shown to everyone who can see the item." />
    </x-modal-page>
</x-layouts.admin>
