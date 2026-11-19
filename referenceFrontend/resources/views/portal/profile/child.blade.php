{{--
    A child's contact details and emergency contact, kept by their guardian
    (App\Http\Controllers\Portal\Profile\ShowChild), a page to read. Its action, Edit their details, opens
    the form's own page (portal.profile.edit) in a modal over this one, and is that page with script off;
    while the old member system still keeps the details (MIG-25) it is offered too, for what the import
    does not bring. Saving closes the modal and redraws the head, which names the child, and the two cards
    of details in place (ShowChild::DETAILS, public/assets/parts.js).
--}}
@php
    $edit = route('portal.profile.child.edit', ['personId' => $child->id]);
@endphp
<x-layouts.portal :title="$child->displayName">
    <div id="childHead" data-mh-part>
        <x-page-header :title="$child->displayName" :back="route('portal.profile')" back-label="Your profile">
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ $edit }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowChild::DETAILS }}" data-testid="editDetails">Edit their details</a>
            </x-slot:actions>
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <x-grid>
        @include('portal.profile.details', ['person' => $child, 'own' => false])
    </x-grid>
</x-layouts.portal>
