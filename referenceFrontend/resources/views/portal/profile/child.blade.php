{{--
    A child's contact details and emergency contact, kept by their guardian
    (App\Http\Controllers\Portal\Profile\ShowChild), a page to read. Its action, Edit their details, opens
    the form's own page (portal.profile.edit) in a modal over this one, and is that page with script off;
    it is not offered while the old member system still keeps the details (MIG-25).
--}}
@php
    $edit = $child->inChargeElsewhere === true ? null : route('portal.profile.child.edit', ['personId' => $child->id]);
@endphp
<x-layouts.portal :title="$child->displayName">
    <x-page-header :title="$child->displayName" :back="route('portal.profile')" back-label="Your profile">
        <x-slot:actions>
            @if ($edit !== null)
                <a class="btn btn-primary" href="{{ $edit }}" data-mh-modal data-testid="editDetails">Edit their details</a>
            @endif
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-grid>
        @include('portal.profile.details', ['person' => $child, 'own' => false])
    </x-grid>
</x-layouts.portal>
