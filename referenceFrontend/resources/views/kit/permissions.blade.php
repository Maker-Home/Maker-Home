{{--
    The permissions component (App\Http\Controllers\Kit\ShowPermissionParts), in the admin's layout, drawn
    from the kit's sample catalogues ($grid) with the Events starting role's permissions ($role): the form,
    with Advanced, for a maker who holds $maker, sending to $send, whose answer redraws the list sent
    (#permissionsSent) with what it was sent ($sent, null before a send); the list of permissions, read
    only, with "Who has it" ($whoHasIt); a person's holding, "From Treasurer" ($from); a key's page, with
    $unusable given and not usable now ($notUsable); and a certification's form within an area. Each part
    stands under its own second-level heading, so each area's title is a third-level heading whose button
    opens and closes its card, with All, None and the count beside it. Its script is
    public/assets/permissions.js. $components is the component page in the admin's layout.
--}}
<x-layouts.admin title="Permission parts" width="full">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Permission parts" :back="$components" back-label="Frontend components">
        The permissions, as every screen that shows or sets them draws them, from sample catalogues.
    </x-page-header>

    <section class="mh-kit-part" aria-labelledby="permissionsFormTitle" data-testid="permissionsFormPart">
        <h2 class="mh-kit-part__title" id="permissionsFormTitle">A role's form</h2>
        <p class="mh-kit-part__line">The Events role's permissions, for a maker whose roles give neither All permissions, nor a permission of Money, nor a date of birth. An area's title opens and closes its card; All and None beside it set the card whole, open or closed.</p>
        <form method="post" action="{{ $send }}" data-mh-target="{{ \App\Http\Controllers\Kit\ShowPermissionParts::SENT }}" data-testid="permissionsForm">
            @csrf
            <x-feature::permissions.permissions :grid="$grid" id="permsForm" :given="$role" :holds="$maker" :advanced="true" :name="\App\Http\Controllers\Kit\ShowPermissionParts::FIELD" testid="permsForm" />
            <x-button variant="primary" class="mt-3">Send</x-button>
        </form>
        <div class="mt-3" id="{{ \App\Http\Controllers\Kit\ShowPermissionParts::SENT }}" data-mh-part data-testid="permissionsSent">
            @if ($sent !== null)
                <p class="mb-1">The form sent {{ count($sent) }} {{ count($sent) === 1 ? 'permission' : 'permissions' }}.</p>
                <ul class="mb-0">
                    @foreach ($sent as $key)
                        <li><code>{{ $key }}</code></li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="permissionsCatalogueTitle" data-testid="permissionsCataloguePart">
        <h2 class="mh-kit-part__title" id="permissionsCatalogueTitle">The list of permissions</h2>
        <p class="mh-kit-part__line">Read only, with a neutral mark where a permission is.</p>
        <x-feature::permissions.permissions :grid="$grid" id="permsCatalogue" :mode="\App\Support\Admin\Permissions\PermissionsMode::Catalogue" :aside="$whoHasIt" :advanced="true" testid="permsCatalogue" />
    </section>

    <section class="mh-kit-part" aria-labelledby="permissionsHeldTitle" data-testid="permissionsHeldPart">
        <h2 class="mh-kit-part__title" id="permissionsHeldTitle">What a person holds</h2>
        <p class="mh-kit-part__line">Filled where all under a cell is held, half filled where some is.</p>
        <x-feature::permissions.permissions :grid="$grid" id="permsHeld" :mode="\App\Support\Admin\Permissions\PermissionsMode::Held" :given="$role" :aside="$from" testid="permsHeld" />
    </section>

    <section class="mh-kit-part" aria-labelledby="permissionsKeyTitle" data-testid="permissionsKeyPart">
        <h2 class="mh-kit-part__title" id="permissionsKeyTitle">An API key's page</h2>
        <p class="mh-kit-part__line">Filled where given; amber where given and not usable now.</p>
        <x-feature::permissions.permissions :grid="$grid" id="permsKey" :mode="\App\Support\Admin\Permissions\PermissionsMode::Key" :given="$role" :unusable="$unusable" :aside="$notUsable" testid="permsKey" />
    </section>

    <section class="mh-kit-part" aria-labelledby="permissionsCertificationTitle" data-testid="permissionsCertificationPart">
        <h2 class="mh-kit-part__title" id="permissionsCertificationTitle">A certification within an area</h2>
        <p class="mh-kit-part__line">What a holding within an area can't carry is disabled.</p>
        <x-feature::permissions.permissions :grid="$grid" id="permsCertification" limited-to="area" :advanced="true" testid="permsCertification" />
    </section>
</x-layouts.admin>
