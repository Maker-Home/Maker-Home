{{--
    The types of proof for a lower price (App\Http\Controllers\Admin\Proofs\ListProofTypes, MEM-23): $types
    is a page of the API's list, by name, retired ones included, $cursor the page's cursor. A retired type
    is greyed, "Retired", with no Rename or Delete, since it is offered in no form. New, Rename and Delete
    are each drawn disabled where the person may not make its call (createProofType, changeProofType,
    retireProofType). New and Rename open their form's own page in a modal; Delete, which retires it, is an "are you sure" box.
    On a phone the table is a stack of blocks. The list is the part #proofTypesList: each save redraws it in
    place, Delete's refusal drawn at its top.
--}}
@use('App\Http\Controllers\Admin\Proofs\RetireProofType')
<x-layouts.admin title="Proof types">
    <x-page-header title="Proof types">
        A proof type is a document a person shows for a lower price, such as a student ID. A discount can be limited to the people who hold one.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.proofTypes.create')" modal target="proofTypesList" testid="newProofType" operation="createProofType">New proof type</x-button>
        </x-slot:actions>
    </x-page-header>
    <section id="proofTypesList" data-mh-part class="card" aria-labelledby="proofTypesTitle" data-testid="proofTypes">
        <div class="card-header"><h2 class="card-title" id="proofTypesTitle">Proof types</h2></div>
        @if ($faults->refusalFor(RetireProofType::FORM) !== null)
            <div class="card-body pb-0" data-testid="retireRefused"><x-refusal :refusal="$faults->refusalFor(RetireProofType::FORM)" /></div>
        @endif
        @if ($types->items === [])
            <div class="card-body">
                <x-empty testid="noProofTypes">
                    No proof type yet. Add the first one, and proofs of it can be recorded on a person.
                    <x-slot:action>
                        <x-button variant="primary" :href="route('admin.proofTypes.create')" modal target="proofTypesList" testid="newProofTypeEmpty" operation="createProofType">New proof type</x-button>
                    </x-slot:action>
                </x-empty>
            </div>
        @else
            <x-table label="Proof types" :headings="['Name', 'Status', 'Actions']" :actions="true">
                @foreach ($types->items as $type)
                    <tr data-testid="proofType" @class(['text-secondary' => $type->retiredAt !== null])>
                        <td>{{ $type->name }}</td>
                        <td>@if ($type->retiredAt !== null)<x-status data-testid="retired">Retired</x-status>@else<x-status tone="success">Offered</x-status>@endif</td>
                        <td>
                            @if ($type->retiredAt === null)
                                <div class="btn-list">
                                    <x-button small :href="route('admin.proofTypes.rename', ['proofTypeId' => $type->id])" modal target="proofTypesList" testid="renameProofType" operation="changeProofType">Rename</x-button>
                                    <x-permitted-action operation="retireProofType" label="Delete" testid="retireProofType" small>
                                        <x-confirm-action :id="'retire-'.$type->id" testid="retireProofType" label="Delete" :title="'Delete '.$type->name.'?'" confirm="Delete the proof type"
                                                          :action="route('admin.proofTypes.retire', ['proofTypeId' => $type->id])" method="delete" small target="proofTypesList"
                                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), RetireProofType::FORM, $type->etag)">
                                            <p>It is kept as retired and can no longer be recorded on a person or chosen for a discount. Proofs and discounts of this type keep it.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$types" target="proofTypesList" footer :first="$cursor !== null ? route('admin.proofTypes.index') : null" :previous="$types->previousCursor !== null ? route('admin.proofTypes.index', ['cursor' => $types->previousCursor]) : null" :next="$types->nextCursor !== null ? route('admin.proofTypes.index', ['cursor' => $types->nextCursor]) : null" label="Pages of the proof types" />
    </section>
</x-layouts.admin>
