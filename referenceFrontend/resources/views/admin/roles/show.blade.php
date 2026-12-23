{{--
    A role's page, which is its form (PRM-3, PRM-7, PRM-8, ADM-1, `reference/architecture.md`): under its head,
    the section Details with the role's fields, open where $fieldsOpen and in a disabled fieldset with the kit's
    words otherwise, then the section Holders with the first of who holds the role. Hidden fields carry the
    name, the permissions and the needs as drawn, so a form sent unchanged sends nothing, and the place the page
    was opened from, so it survives the dialog that confirms it is you; a Save that holds a change is sent as a
    page and answered by the review before anything is saved.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Http\Controllers\Admin\Roles\ChangeRole')
@use('App\Http\Controllers\Admin\Roles\ShowRole')
@use('App\Support\Admin\Lists\ListUrl')
@use('App\Support\Admin\RecordTags')
@php
    $form = ChangeRole::FORM;
    $refused = $faults->refusalFor($form);
@endphp
<x-layouts.admin :title="$role->name">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$role->name" :steps="$steps" part="roleHead" :form="ShowRole::FORM_ID" :save-why-off="$saveWhyOff"
                   :sections="['roleDetailsSection' => 'Details', 'roleHoldersSection' => 'Holders']"
                   :discard="route('admin.roles.show', ['roleId' => $role->id, ...$kept])" :redraw="ShowRole::DETAILS" :changed="$faults->form === $form">
        <x-slot:actions>
            <x-permitted-action item operation="retireRole" label="Delete" testid="retireRole">
                <x-confirm-action item id="retireRole" testid="retireRole" label="Delete" :title="'Delete '.$role->name.'?'" confirm="Delete" method="delete" page
                                  :action="route('admin.roles.retire', ['roleId' => $role->id, ...$kept])"
                                  :etag="RecordTags::forForm(request(), null, $role->etag)">
                    <x-slot:fields>@isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset</x-slot:fields>
                    <p class="mb-0">It is kept in the history and can no longer be given to anyone. A role that someone still has cannot be deleted: end it for each person first. You may be asked to confirm it is you.</p>
                </x-confirm-action>
            </x-permitted-action>
        </x-slot:actions>
    </x-record-head>
    <div class="mh-record">
        <div id="roleFields" data-mh-part>
            <form id="{{ ShowRole::FORM_ID }}" class="mh-record__form" method="post" novalidate action="{{ route('admin.roles.change', ['roleId' => $role->id, ...$kept]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Roles\ShowRole::DETAILS }}" data-testid="roleForm">
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @if (isset($kept[ListUrl::FIELD]))
                    <input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">
                @endif
                @if ($refused !== null)
                    <div class="mh-record__refusal" data-testid="roleRefused">
                        <x-refusal :refusal="$refused" />
                        <x-changed-since :refusal="$refused" :current="route('admin.roles.show', ['roleId' => $role->id])" />
                    </div>
                @endif
                <x-record-section id="roleDetailsSection" title="Details" card reviewed testid="sectionDetails">
                    <fieldset @disabled(! $fieldsOpen) class="mh-record__fields" data-testid="roleFields">
                        <input type="hidden" name="{{ ChangeRole::DRAWN_NAME }}" value="{{ $role->name }}">
                        @foreach ($role->permissions as $permission)
                            <input type="hidden" name="{{ ChangeRole::DRAWN_PERMISSIONS }}[]" value="{{ $permission }}">
                        @endforeach
                        @foreach ($needsWere as $certificationId)
                            <input type="hidden" name="{{ ChangeRole::DRAWN_NEEDS }}[]" value="{{ $certificationId }}">
                        @endforeach
                        @if ($saveWhyOff !== null)
                            <div class="form-hint mb-3" data-testid="roleNoPermission">{{ $saveWhyOff }}</div>
                        @else
                            <div class="form-hint mb-3" data-testid="roleSaveLine">Save shows what will change and who it affects. Nothing is saved until you save it there. You may be asked to confirm it is you.</div>
                        @endif
                        @include('admin.roles.fields', ['role' => $role, 'grid' => $grid, 'chips' => $chips, 'needChoices' => $needChoices])
                    </fieldset>
                    <p class="text-secondary small mb-0" data-testid="roleDates">Created {{ $moments->show($role->createdAt) }}. Last updated {{ $moments->show($role->updatedAt) }}.</p>
                </x-record-section>
            </form>
        </div>
        <x-record-section id="roleHoldersSection" title="Holders" testid="sectionHolders">
            <x-card title="Who has this role" id="holdersTitle" testid="roleHolders" flush :level="3" :href="route('admin.roles.holdings', [\App\Http\Controllers\Admin\Roles\RoleGrantsList::ROLE => $role->id])">
                @if ($holders->items === [])
                    <x-empty icon="user">Nobody has this role.</x-empty>
                @else
                    <x-table label="Who has the role" :headings="['Person', 'Ends', 'Last used']">
                        @foreach ($holders->items as $holding)
                            <tr>
                                <td><x-person-link :person="$holding->person" :href="route('admin.roles.person', ['personId' => $holding->person->id])" /></td>
                                <td>{{ $moments->show($holding->endsAt, 'No end date') }}</td>
                                <td>{{ $moments->show($holding->lastUsedAt, 'Not used yet') }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                @php($total = \App\Support\Admin\Lists\ListTotal::words(count($holders->items), $holders->totalSize, $holders->totalSizeIsMore))
                @if ($total !== null)
                    <div class="card-footer text-end"><span class="text-secondary small" data-testid="listTotal">{{ $total }}</span></div>
                @endif
            </x-card>
        </x-record-section>
    </div>
</x-layouts.admin>
