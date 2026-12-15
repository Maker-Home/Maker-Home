{{--
    One link of a session (EVT-11), a row of <x-repeater> in the two forms that set them: the instructor's
    Links (portal.teaching.links) and the section Links of the admin's session page (admin.events.show). A
    link the session has is shown as people see it (<x-external-link>), with its description under it where it has one, and Edit, which opens its fields Title, Description and
    Web address under it (a <details>, which works with script off); a new row, and a row the refusal names, shows its
    fields open. Web address is a field of plain text, so the server's words on it are what the person
    reads. Its field Position (data-mh-order-position) sets the order with script off;
    public/assets/orderRows.js hides it and draws Move up and Move down. $place is the row's place, or
    App\Support\Kit\Repeater::PLACE in the template of an empty row; $row its values (`title`, `description`, `url`,
    `position`); $form the form's name, whose refusal of a field of the row is drawn under it ($faults).
--}}
@use('App\Support\Sessions\SessionLinkRows')
@php
    $prefix = SessionLinkRows::FIELD.'.'.$place.'.';
    $titleFault = $faults->fieldFor($form, $prefix.'title');
    $descriptionFault = $faults->fieldFor($form, $prefix.'description');
    $addressFault = $faults->fieldFor($form, $prefix.'url');
    $id = $form.'-'.$place;
    $shown = $row['title'] !== '' && $row['url'] !== '' && $titleFault === null && $descriptionFault === null && $addressFault === null;
@endphp
<div data-testid="classLink">
    @if ($shown)
        <p class="mb-1" data-testid="classLinkShown"><x-external-link :title="$row['title']" :address="$row['url']" testid="classLinkTitle" /></p>
        <x-feature::documents.description :description="$row['description']" testid="classLinkDescription" />
    @endif
    <details class="mb-1" @if (! $shown) open @endif data-testid="classLinkEdit">
        <summary @class(['btn', 'btn-sm', 'btn-outline-secondary', 'mb-2', 'd-none' => ! $shown])>Edit<span class="visually-hidden"> {{ $row['title'] }}</span></summary>
        <x-field :field="$prefix.'title'" :id="$id.'-title'" label="Title" width="long" :value="$row['title']" :error="$titleFault" autocomplete="off" data-mh-order-title-field testid="classLinkTitleField" />
        <x-field :field="$prefix.'description'" :id="$id.'-description'" label="Description" width="long" :value="$row['description']" :error="$descriptionFault" autocomplete="off" testid="classLinkDescriptionField" />
        <x-field :field="$prefix.'url'" :id="$id.'-address'" label="Web address" width="long" :value="$row['url']" :error="$addressFault" autocomplete="off" inputmode="url" spellcheck="false" testid="classLinkAddressField" />
    </details>
    <span class="mh-order-row__position" data-mh-order-position>
        <label class="form-label mb-0" for="{{ $id }}-position">Position<span class="visually-hidden"> of {{ $row['title'] }}</span></label>
        <input class="form-control form-control-sm" type="number" min="1" step="1" inputmode="numeric" id="{{ $id }}-position" name="{{ SessionLinkRows::FIELD }}[{{ $place }}][position]" value="{{ $row['position'] }}" data-testid="classLinkPosition">
    </span>
</div>
