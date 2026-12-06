{{--
    The affiliation types for a lower price (App\Http\Controllers\Admin\Affiliations\ListAffiliationTypes, MEM-23): $types
    is a page of the API's list, by name, under its bar (<x-list-bar>, $bar), with Deleted alone, shown from
    the start, and its built-in view: the types offered, or the retired ones alone where it asks. $kept is
    the address's filter, and $cursor the page's cursor. A retired type
    is greyed, "Retired", with no Rename or Delete, since it is offered in no form. New, Rename and Delete
    are each drawn disabled where the person may not make its call (createAffiliationType, changeAffiliationType,
    retireAffiliationType). New and Rename open their form's own page in a modal; Delete, which retires it, is an "are you sure" box.
    On a phone the table is a stack of blocks. The list is the part #affiliationTypesList: each save redraws it in
    place, Delete's refusal drawn at its top.
--}}
@use('App\Http\Controllers\Admin\Affiliations\RetireAffiliationType')
<x-layouts.admin title="Affiliations">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Affiliations">
        An affiliation type is something a person is that gives a lower price, such as student or educator. A discount can be limited to the people who hold one.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.affiliationTypes.create')" modal target="affiliationTypesList" testid="newAffiliationType" operation="createAffiliationType">New affiliation type</x-button>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
    <x-list-bar :bar="$bar" label="Affiliation types" class="mb-3" />
    <x-list-bar.results>
        <section id="affiliationTypesList" data-mh-part class="card" aria-labelledby="affiliationTypesTitle" data-testid="affiliationTypes">
            <div class="card-header"><h2 class="card-title" id="affiliationTypesTitle">Affiliation types</h2></div>
            @if ($faults->refusalFor(RetireAffiliationType::FORM) !== null)
                <div class="card-body pb-0" data-testid="retireRefused"><x-refusal :refusal="$faults->refusalFor(RetireAffiliationType::FORM)" /></div>
            @endif
            @if ($types->items === [] && \App\Support\Admin\Lists\ListFilter::retiredAlone($kept))
                <div class="card-body"><x-empty testid="noRetired">No deleted affiliation types.</x-empty></div>
            @elseif ($types->items === [])
                <div class="card-body">
                    <x-empty testid="noAffiliationTypes">
                        No affiliation type yet. Add the first one, and affiliations of it can be recorded on a person.
                        <x-slot:action>
                            <x-button variant="primary" :href="route('admin.affiliationTypes.create')" modal target="affiliationTypesList" testid="newAffiliationTypeEmpty" operation="createAffiliationType">New affiliation type</x-button>
                        </x-slot:action>
                    </x-empty>
                </div>
            @else
                <x-table label="Affiliation types" :headings="['Name', 'Status', 'Actions']" :actions="true">
                    @foreach ($types->items as $type)
                        <tr data-testid="affiliationType" @class(['text-secondary' => $type->retiredAt !== null])>
                            <td>{{ $type->name }}</td>
                            <td>@if ($type->retiredAt !== null)<x-status data-testid="retired">Retired</x-status>@else<x-status tone="success">Offered</x-status>@endif</td>
                            <td>
                                @if ($type->retiredAt === null)
                                    <div class="btn-list">
                                        <x-button small :href="route('admin.affiliationTypes.rename', ['affiliationTypeId' => $type->id])" modal target="affiliationTypesList" testid="renameAffiliationType" operation="changeAffiliationType">Rename</x-button>
                                        <x-permitted-action operation="retireAffiliationType" label="Delete" testid="retireAffiliationType" small>
                                            <x-confirm-action :id="'retire-'.$type->id" testid="retireAffiliationType" label="Delete" :title="'Delete '.$type->name.'?'" confirm="Delete the affiliation type"
                                                              :action="route('admin.affiliationTypes.retire', ['affiliationTypeId' => $type->id])" method="delete" small target="affiliationTypesList"
                                                              :etag="\App\Support\Admin\RecordTags::forForm(request(), RetireAffiliationType::FORM, $type->etag)">
                                                <p>It is kept as retired and can no longer be recorded on a person or chosen for a discount. Affiliations and discounts of this type keep it.</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$types" target="affiliationTypesList" footer :first="$cursor !== null ? route('admin.affiliationTypes.index', $kept) : null" :previous="$types->previousCursor !== null ? route('admin.affiliationTypes.index', [...$kept, 'cursor' => $types->previousCursor]) : null" :next="$types->nextCursor !== null ? route('admin.affiliationTypes.index', [...$kept, 'cursor' => $types->nextCursor]) : null" label="Pages of the affiliation types" />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
