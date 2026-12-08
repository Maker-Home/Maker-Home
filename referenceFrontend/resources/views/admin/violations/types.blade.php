{{--
    The Violation types page (App\Http\Controllers\Admin\Violations\ListViolationTypes, VIO-1, VIO-10): the page
    head with one line under it and New violation type at the right, which leads to the new type's page, drawn
    disabled where the person may not make types (createViolationType).

    The card Thresholds (the part #violationThresholds): the points at which the board is asked to suspend a
    person and to end their membership, $suspendAt and $endAt, each the setting as read, a refusal fit to show,
    or null where the person may not read the settings, which the card then says with the kit's sentence. Edit
    in its head opens its form's own page in a modal (admin.violationTypes.thresholds), drawn disabled where the
    person may not set settings (setSetting).

    The card Violation types (the part #violationTypesList), under the list's bar (<x-list-bar>, $bar), with
    Deleted alone, shown from the start: $types a page of the API's list, by name, $kept the address's filter
    and $cursor the page's cursor. Each row: the name, a link to the type's page, which is its form; its
    points; how long a violation of it counts; whether the person is told; what usually follows; its status;
    and Delete, which retires it, behind its "are you sure", drawn disabled where the person may not delete
    types (retireViolationType). A retired type is greyed, "Retired", with no Delete, since it is offered on no
    form. On a phone the table is a stack of blocks. Delete redraws the list in place, its refusal at its top.
--}}
@use('App\Http\Controllers\Admin\Violations\ListViolationTypes')
@use('App\Http\Controllers\Admin\Violations\RetireViolationType')
@use('App\Http\Controllers\Admin\Violations\ViolationThresholds')
@use('App\Support\Admin\ViolationWords')
@use('App\Support\Api\ShownRefusal')
<x-layouts.admin :title="ListViolationTypes::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListViolationTypes::TITLE">
        A violation type is a rule a person can break, with the points a violation of it adds and how long one counts. When a person's points reach a threshold the board is asked to act, and nothing is applied by itself.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.violationTypes.create')" testid="newViolationType" operation="createViolationType">New violation type</x-button>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])

    <x-card title="Thresholds" id="violationThresholdsTitle" part="violationThresholds" testid="thresholds" class="mb-3">
        <x-slot:actions>
            <x-button small :href="route('admin.violationTypes.thresholds')" modal :target="\App\Http\Controllers\Admin\Violations\ListViolationTypes::THRESHOLDS" testid="editThresholds" operation="setSetting" :when="$suspendAt !== null">Edit</x-button>
        </x-slot:actions>
        @if ($suspendAt === null)
            <x-empty testid="thresholdsNotShown">{{ \App\Support\Kit\NoPermission::WORDS }}</x-empty>
        @elseif ($suspendAt instanceof ShownRefusal)
            <x-refusal :refusal="$suspendAt" />
        @elseif ($endAt instanceof ShownRefusal)
            <x-refusal :refusal="$endAt" />
        @else
            <x-facts testid="thresholdFacts">
                <x-facts.fact label="Suspension at" :value="ViolationThresholds::points($suspendAt) === null ? '—' : ViolationWords::points(ViolationThresholds::points($suspendAt))" />
                <x-facts.fact label="Ending the membership at" :value="ViolationThresholds::points($endAt) === null ? '—' : ViolationWords::points(ViolationThresholds::points($endAt))" />
            </x-facts>
            <p class="text-secondary small mb-0 mt-2">A person whose points reach one of these is put on the board's task list, Violations to review. The board decides: nobody is suspended and no membership ends by itself.</p>
        @endif
    </x-card>

    <x-list-bar :bar="$bar" label="Violation types" class="mb-3" />
    <x-list-bar.results>
        <section id="violationTypesList" data-mh-part class="card" aria-labelledby="violationTypesTitle" data-testid="violationTypes">
            <div class="card-header"><h2 class="card-title" id="violationTypesTitle">Violation types</h2></div>
            @if ($faults->refusalFor(RetireViolationType::FORM) !== null)
                <div class="card-body pb-0" data-testid="retireRefused"><x-refusal :refusal="$faults->refusalFor(RetireViolationType::FORM)" /></div>
            @endif
            @if ($types->items === [] && \App\Support\Admin\Lists\ListFilter::retiredAlone($kept))
                <div class="card-body"><x-empty testid="noRetired">No deleted violation types.</x-empty></div>
            @elseif ($types->items === [])
                <div class="card-body">
                    <x-empty testid="noViolationTypes">
                        No violation type yet. Add the first one, and violations of it can be recorded on a person.
                        <x-slot:action>
                            <x-button variant="primary" :href="route('admin.violationTypes.create')" testid="newViolationTypeEmpty" operation="createViolationType">New violation type</x-button>
                        </x-slot:action>
                    </x-empty>
                </div>
            @else
                <x-table label="Violation types" :headings="['Name', 'Points', 'Counts for', 'Person told', 'Usually follows', 'Status', 'Actions']" :actions="true">
                    @foreach ($types->items as $type)
                        <tr data-testid="violationType" @class(['text-secondary' => $type->retiredAt !== null])>
                            <td><a href="{{ route('admin.violationTypes.show', ['violationTypeId' => $type->id]) }}" data-testid="violationTypeLink">{{ $type->name }}</a></td>
                            <td>{{ $type->points }}</td>
                            <td>{{ ViolationWords::countsFor($type->countsForDays) }}</td>
                            <td>{{ $type->personIsTold ? 'Yes' : 'No' }}</td>
                            <td>{{ $type->usualConsequence ?? '—' }}</td>
                            <td>@if ($type->retiredAt !== null)<x-status data-testid="retired">Retired</x-status>@else<x-status tone="success">Offered</x-status>@endif</td>
                            <td>
                                @if ($type->retiredAt === null)
                                    <x-permitted-action operation="retireViolationType" label="Delete" testid="retireViolationType" small>
                                        <x-confirm-action :id="'retire-'.$type->id" testid="retireViolationType" label="Delete" :title="'Delete '.$type->name.'?'" confirm="Delete"
                                                          :action="route('admin.violationTypes.retire', ['violationTypeId' => $type->id])" method="delete" small :target="\App\Http\Controllers\Admin\Violations\ListViolationTypes::ROWS"
                                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), RetireViolationType::FORM, $type->etag)">
                                            <p>It is kept as retired and can no longer be chosen for a violation. Violations of this type keep it.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$types" :target="\App\Http\Controllers\Admin\Violations\ListViolationTypes::ROWS" footer :first="$cursor !== null ? route('admin.violationTypes.index', $kept) : null" :previous="$types->previousCursor !== null ? route('admin.violationTypes.index', [...$kept, 'cursor' => $types->previousCursor]) : null" :next="$types->nextCursor !== null ? route('admin.violationTypes.index', [...$kept, 'cursor' => $types->nextCursor]) : null" label="Pages of the violation types" />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
