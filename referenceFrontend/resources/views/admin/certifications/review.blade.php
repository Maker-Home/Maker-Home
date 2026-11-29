{{--
    The review a certification's page's Save leads to where what it carries changed, before anything is saved
    (App\Http\Controllers\Admin\Certifications\ChangeCertification, PRM-7, CERT-2), a step of the save drawn as a
    page of its own, as a role's review is. $certification is the certification as it stands. What changes: its
    name now and after saving ($name, as typed), where its permissions reach now and after, and what its holders
    would gain and lose from the server's preview ($preview), by area, row and single permission in the
    catalogue's words from $grid (admin.roles.permissionsChange). Who this affects: how many hold it now, what was
    ticked and is not kept since the reach can't carry it ($carried->dropped), and what it would carry after
    saving. Its one form carries the whole of the page's form as it was typed ($typed, <x-kept-fields>), the key
    the permissions' save sends ($idempotencyKey) and the mark that it was reviewed, back to the page's own
    address ($action): Save sends what it carries and then its other fields, and may ask the person to confirm
    it is them; Go back without saving draws the page again with what was typed, and saves nothing.
--}}
@use('App\Http\Controllers\Admin\Certifications\ChangeCertification')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\Roles\PowerWords')
@php
    $holders = $preview->holdersNow === 1 ? '1 person holds this now' : $preview->holdersNow.' people hold this now';
    $after = $name === '' ? $certification->name : $name;
    $title = 'Save '.$certification->name.'?';
    $within = static fn (mixed $reach): string => ucfirst(PowerWords::within($reach));
@endphp
<x-layouts.admin :title="$title">
    <x-page-header :title="$title">Nothing is saved yet. Check the change, then save.</x-page-header>
    <div class="row row-cards">
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="certificationChangeTitle" data-testid="certificationChange">
                <div class="card-header"><h2 class="card-title" id="certificationChangeTitle">What changes</h2></div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="The change, which scrolls sideways on a narrow screen">
                    <table class="table card-table table-vcenter">
                        <thead>
                            <tr><th scope="col">What</th><th scope="col">Now</th><th scope="col">After saving</th></tr>
                        </thead>
                        <tbody>
                            <tr @if ($after !== $certification->name) data-testid="changedName" @endif>
                                <th scope="row">Name</th>
                                <td>{{ $certification->name }}</td>
                                <td>{{ $after }} @if ($after !== $certification->name) <x-status tone="warning">Changed</x-status>@endif</td>
                            </tr>
                            @php($reachChanged = ($certification->permissionsWithin?->value ?? null) !== $carried->within->value)
                            <tr @if ($reachChanged) data-testid="changedWithin" @endif>
                                <th scope="row">Within</th>
                                <td>{{ $within($certification->permissionsWithin) }}</td>
                                <td>{{ $within($carried->within) }} @if ($reachChanged) <x-status tone="warning">Changed</x-status>@endif</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="card-body" data-testid="certificationPermissionsPreview">
                    <h3 class="h4 visually-hidden">Permissions</h3>
                    @include('admin.roles.permissionsChange', ['grid' => $grid, 'gained' => $preview->gained, 'lost' => $preview->lost])
                    <p class="form-hint mb-0">Your other changes on the page are saved with it.</p>
                </div>
            </section>
        </div>
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="certificationChangeReachesTitle" data-testid="certificationChangeReaches">
                <div class="card-header"><h2 class="card-title" id="certificationChangeReachesTitle">Who this affects</h2></div>
                <div class="card-body">
                    <p data-testid="previewHolders">{{ $holders }}. The change applies to them right away.</p>
                    @if ($carried->dropped !== [])
                        <x-alert tone="warning" data-testid="certificationPermissionsDropped">
                            <p class="mb-1">Not kept, since they can't be limited to {{ $carried->within === \App\ApiClient\GivenWithin::Course ? 'a course' : 'an area' }}:</p>
                            <ul class="mb-0">
                                @foreach ($carried->dropped as $key)
                                    @if ($grid->permission($key) !== null)
                                        <li>{{ $grid->permission($key)->words }}</li>
                                    @endif
                                @endforeach
                            </ul>
                        </x-alert>
                    @endif
                    <h3 class="h4">After saving</h3>
                    <p class="mb-0" data-testid="certificationPermissionsAfter">{{ PowerWords::certification($grid, $carried->permissions, $carried->within) }}</p>
                </div>
            </section>
        </div>
    </div>
    <form method="post" action="{{ $action }}" class="mt-3" data-mh-page data-testid="certificationReviewSend">
        @csrf
        @method('PATCH')
        <x-kept-fields :values="$typed" />
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ ChangeCertification::REVIEWED }}" value="1">
        <p class="form-hint">You may be asked to confirm it is you.</p>
        <div class="btn-list">
            <x-button variant="primary" testid="reviewSave">Save</x-button>
            <x-button :name="ChangeCertification::BACK" value="1" testid="reviewBack">Go back without saving</x-button>
        </div>
    </form>
</x-layouts.admin>
