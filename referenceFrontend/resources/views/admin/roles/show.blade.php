{{--
    A role's page, which is its form (App\Http\Controllers\Admin\Roles\ShowRole, PRM-3, PRM-7, PRM-8, ADM-1, D317).

    Under its head (<x-record-head>, the part #roleHead), which stays in view: the way back and stepping ($steps),
    the role's name; Save, which sends the form, with Discard and "Unsaved changes", drawn disabled with
    $saveWhyOff where the person may not change roles; and More, which holds Delete, behind its box, which says
    what deleting does, carries the role's version tag as the page read it (App\Support\Admin\RecordTags), says it
    may ask to confirm it is you, and is sent as a page of its own, since it goes on to where the page was opened
    from, or to the roles; it is drawn disabled with the kit's words for a person who may not delete roles. The
    head links to the two sections, Details and Holders. Every address of the page that comes back to it keeps
    where it was opened from ($kept).

    The part #roleFields holds the form (#roleForm, PATCH to the page's own address), with $etag, its refusal,
    the place it was opened from as a hidden field, so it survives the dialog that confirms it is you, and in
    hidden fields the name, the permissions and what the role needs as drawn, so a form sent unchanged sends
    nothing. Its one section, Details, holds the role's fields (admin.roles.fields): its name, its permissions in
    the permissions component ($grid, with Advanced and the other roles that hold each, $chips), and what it
    needs ($needChoices), then when it was made and last changed, as text. They are open where $fieldsOpen, and
    drawn in a disabled fieldset with the kit's words otherwise. The section is marked so that a Save where it holds a change sends the form as a page, and its
    answer is the review (admin.roles.review), before anything is saved. After a refusal what was typed is put
    back and each field the API names is marked.

    After the form, the section Holders: the first of who holds the role ($holders), each a link to their roles,
    with when it ends and when it was last used, and their total, with See all in the card's head, which leads
    to Who has which role kept to the role. The page loads public/assets/recordHead.js and permissions.js.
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
