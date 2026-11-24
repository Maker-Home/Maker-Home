{{--
    The Payment settings page (App\Http\Controllers\Admin\Money\PaymentSettings\ShowPaymentSettings, ADM-18):
    $settings as readPaymentSettings answered it, $uses the matrix read from it
    (App\Http\Controllers\Admin\Money\PaymentSettings\PluginUses), $maySetUses whether the person may change
    the matrix and its priorities (setSetting), and $mayChangeRefunds the refunds of imported payments
    (changeSetting). Each control, and the links to the People list and the Plugins page, is drawn disabled
    for a person who may not make the call it makes.

    The first card is the matrix: a row for each payment plugin that is on, in the server's order, with its
    status and a Yes or No switch in each column. A yes the server says cannot be given is drawn disabled with
    its reason. Each switch sends the matrix as drawn with its one change (SetPluginUse) and redraws this card
    (#paymentUses). In a customer column that holds more than one Yes, each Yes shows its Priority, a select
    of 1 to the count of Yes in the column, 1 being drawn first and chosen first at checkout. Every Priority
    belongs to the one form under the table (SetPluginPriorities): with script a change of a number sends it
    at once and redraws this card (data-mh-send-on-change, public/assets/parts.js), and without script its
    one Save, drawn only then, sends every number. A column whose numbers give no one order is drawn with the
    words that say so beside each of its numbers. The second card has a row for each import source, with the plugin its payments are
    refunded through and Save (SetImportedPaymentsPlugin), which redraws that card (#importedRefunds). Each
    form carries the tag of its setting as this read gave it, so a save refused because the setting changed
    since is drawn with the server's words above the card as it now stands. Without the permission to change
    settings every control is drawn disabled, with the words that say so.
--}}
@use('App\ApiClient\PaymentPluginUse')
@use('App\ApiClient\SavedMethodFilter')
@use('App\Http\Controllers\Admin\Money\PaymentSettings\SetImportedPaymentsPlugin')
@use('App\Http\Controllers\Admin\Money\PaymentSettings\SetPluginPriorities')
@use('App\Http\Controllers\Admin\Money\PaymentSettings\SetPluginUse')
@use('App\Http\Controllers\Admin\Money\PaymentSettings\ShowPaymentSettings')
@php
    $columns = [
        PaymentPluginUse::RecurringCharges->value => 'Membership dues and recurring charges',
        PaymentPluginUse::SinglePayments->value => 'Single payments',
        PaymentPluginUse::AdminCharges->value => 'An admin may charge to it',
    ];
    $customer = [PaymentPluginUse::RecurringCharges, PaymentPluginUse::SinglePayments];
    $columnOf = static fn (\App\ApiClient\PaymentsSettingsPlugin $plugin, PaymentPluginUse $use): \App\ApiClient\PaymentsSettingsColumn => match ($use) {
        PaymentPluginUse::RecurringCharges => $plugin->recurringCharges,
        PaymentPluginUse::SinglePayments => $plugin->singlePayments,
        PaymentPluginUse::AdminCharges => $plugin->adminCharges,
    };
    $noYes = [];
    foreach ($customer as $use) {
        $held = false;
        foreach ($settings->plugins as $plugin) {
            $held = $held || $columnOf($plugin, $use)->allowed;
        }
        if (! $held) {
            $noYes[] = $use;
        }
    }
    $matrix = $uses->text();
    $tag = $settings->uses->etag;
    $denied = ShowPaymentSettings::NO_PERMISSION;
    $prioritized = array_filter($customer, static fn (PaymentPluginUse $use): bool => count($uses->in($use)) > 1);
@endphp
<x-layouts.admin :title="ShowPaymentSettings::TITLE">
    <x-page-header :title="ShowPaymentSettings::TITLE">
        Which payment company is used for what. A renewal is charged where the member's payment method is saved, and a refund goes back through the company that took the payment.
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Payment companies" id="paymentUsesTitle" flush part="paymentUses" testid="paymentUses">
        @if ($faults->refusalFor(SetPluginUse::FORM) !== null)
            <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor(SetPluginUse::FORM)" /></div>
        @endif
        @if ($settings->plugins === [])
            <x-empty testid="noPaymentPlugin">
                No payment plugin is on. Enable one on the Plugins page first.
                <x-slot:action>
                    <x-permitted-action operation="listPlugins" label="Plugins" testid="pluginsLink" small>
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.plugins') }}" data-testid="pluginsLink">Plugins</a>
                    </x-permitted-action>
                </x-slot:action>
            </x-empty>
        @else
            <x-table label="What each payment company is used for" :headings="['Name', 'Status', ...array_values($columns)]">
                @foreach ($settings->plugins as $plugin)
                    <tr data-testid="paymentPlugin">
                        <td>{{ $plugin->name }}</td>
                        <td data-testid="pluginStatus">{{ $plugin->fits ? 'On' : ($plugin->unfitReason ?? 'Does not fit this version.') }}</td>
                        @foreach ($columns as $value => $heading)
                            @php
                                $use = PaymentPluginUse::from($value);
                                $column = $columnOf($plugin, $use);
                                $about = $heading.', for '.$plugin->name;
                                $place = $uses->placeOf($use, $plugin->id);
                                $count = count($uses->in($use));
                            @endphp
                            <td data-testid="useCell">
                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                    @if (! $column->allowed && $column->reason !== null)
                                        <button type="button" class="btn btn-sm btn-outline-secondary" disabled title="{{ $column->reason }}" data-testid="useSwitch">No<span class="visually-hidden">, {{ $about }}. {{ $column->reason }}</span></button>
                                    @else
                                        <x-permitted-action operation="setSetting" :label="$column->allowed ? 'Yes' : 'No'" testid="useSwitch" small :words="$denied">
                                            <form method="post" action="{{ route('admin.paymentSettings.uses') }}" data-mh-target="{{ \App\Http\Controllers\Admin\Money\PaymentSettings\ShowPaymentSettings::USES }}">
                                                @csrf
                                                <x-record-tag :etag="$tag" />
                                                <input type="hidden" name="matrix" value="{{ $matrix }}">
                                                <input type="hidden" name="use" value="{{ $value }}">
                                                <input type="hidden" name="pluginId" value="{{ $plugin->id }}">
                                                <input type="hidden" name="change" value="{{ $column->allowed ? 'no' : 'yes' }}">
                                                <button type="submit" @class(['btn', 'btn-sm', 'btn-success' => $column->allowed, 'btn-outline-secondary' => ! $column->allowed]) role="switch" aria-checked="{{ $column->allowed ? 'true' : 'false' }}" data-testid="useSwitch">{{ $column->allowed ? 'Yes' : 'No' }}<span class="visually-hidden">, {{ $about }}</span></button>
                                            </form>
                                        </x-permitted-action>
                                    @endif
                                    @if ($column->allowed && $place !== null && in_array($use, $prioritized, true))
                                        @php
                                            $priorityId = 'priority-'.$value.'-'.$plugin->id;
                                            $priorityFault = $faults->fieldFor(SetPluginUse::FORM, $value);
                                            $priorityFor = $maySetUses ? $priorityId : null;
                                        @endphp
                                        <div class="d-flex gap-1 align-items-center" data-testid="usePriority">
                                            {{-- As for a source's select below: where no select is drawn, the disabled button keeps its own words as its name, and the label describes it. --}}
                                            <label class="small text-secondary" id="{{ $priorityId }}-label"@if ($priorityFor !== null) for="{{ $priorityFor }}"@endif>Priority<span class="visually-hidden">, {{ $about }}</span></label>
                                            <x-permitted-action operation="setSetting" :label="(string) $place" testid="priority" small :words="$denied" :aria-describedby="$priorityId.'-label'">
                                                <select autocomplete="off" @class(['form-select', 'form-select-sm', 'w-auto', 'is-invalid' => $priorityFault !== null]) id="{{ $priorityId }}" name="{{ SetPluginPriorities::FIELD }}[{{ $value }}][{{ $plugin->id }}]" form="{{ SetPluginPriorities::FORM_ID }}"@if ($priorityFault !== null) aria-invalid="true" aria-describedby="{{ $priorityId }}-fault"@endif data-mh-send-on-change data-testid="priority">
                                                    @for ($number = 1; $number <= $count; $number++)
                                                        <option value="{{ $number }}" @selected($number === $place)>{{ $number }}</option>
                                                    @endfor
                                                </select>
                                            </x-permitted-action>
                                        </div>
                                        @if ($priorityFault !== null)
                                            <div class="small text-danger w-100" id="{{ $priorityId }}-fault" data-testid="priorityFault">{{ $priorityFault }}</div>
                                        @endif
                                    @endif
                                </div>
                                @if ($column->reason !== null)
                                    <div class="small text-secondary" data-testid="useReason">{{ $column->reason }}</div>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </x-table>
            @if ($prioritized !== [])
                <div class="card-body border-top">
                    <p class="text-secondary mb-0" data-testid="priorityLine">Priority 1 is shown first and already chosen at checkout.</p>
                    <form method="post" action="{{ route('admin.paymentSettings.priorities') }}" id="{{ SetPluginPriorities::FORM_ID }}" data-mh-target="{{ \App\Http\Controllers\Admin\Money\PaymentSettings\ShowPaymentSettings::USES }}">
                        @csrf
                        <x-record-tag :etag="$tag" />
                        <input type="hidden" name="matrix" value="{{ $matrix }}">
                        <noscript>
                            <div class="mt-3">
                                <x-permitted-action operation="setSetting" label="Save" testid="savePriorities" :words="$denied">
                                    <button type="submit" class="btn btn-primary" data-testid="savePriorities">Save<span class="visually-hidden">, priorities</span></button>
                                </x-permitted-action>
                            </div>
                        </noscript>
                    </form>
                </div>
            @endif
        @endif
        @foreach ($noYes as $use)
            <div class="card-body border-top text-secondary" data-testid="noneOffered">
                @if ($use === PaymentPluginUse::RecurringCharges)
                    No company is offered for membership dues and other recurring charges. Nobody can pay those at checkout until one is.
                @else
                    No company is offered for single payments. Nobody can pay those at checkout until one is.
                @endif
            </div>
        @endforeach
        <div class="card-footer">
            <x-permitted-action operation="listPeople" label="People with a saved payment method at a company not offered here" testid="notOfferedPeople" small>
                <a href="{{ route('admin.people.index', ['savedMethod' => SavedMethodFilter::NotOfferedAtCheckout->value]) }}" data-testid="notOfferedPeople">People with a saved payment method at a company not offered here</a>
            </x-permitted-action>
        </div>
    </x-card>
    <x-card title="Refunds of imported payments" id="importedRefundsTitle" part="importedRefunds" testid="importedRefunds">
        @if ($settings->sources === [])
            <x-empty testid="noImportSource">No import source is installed.</x-empty>
        @endif
        @foreach ($settings->sources as $row => $source)
            @php
                $form = SetImportedPaymentsPlugin::FORM.$source->name;
            @endphp
            <div @class(['border-top pt-3 mt-3' => $row > 0]) data-testid="importSource">
                @if ($faults->refusalFor($form) !== null)
                    <x-refusal :refusal="$faults->refusalFor($form)" />
                @endif
                <form method="post" action="{{ route('admin.paymentSettings.importedPayments') }}" data-mh-target="{{ \App\Http\Controllers\Admin\Money\PaymentSettings\ShowPaymentSettings::REFUNDS }}" class="d-flex flex-wrap gap-2 align-items-end">
                    @csrf
                    <x-record-tag :etag="$settings->importedPayments->etag" />
                    <input type="hidden" name="source" value="{{ $source->name }}">
                    <div class="flex-grow-1">
                        @php
                            $current = 'Not refunded here';
                            foreach ($source->choices as $choice) {
                                $current = $source->pluginId === $choice->id ? $choice->name : $current;
                            }
                            // The label names the select where it is drawn. Where it is not, the disabled
                            // button in its place keeps its own words (the current choice and why it cannot be
                            // changed) as its name, and the label, which names the source, describes it.
                            $labelFor = $mayChangeRefunds ? 'refunds'.$row : null;
                        @endphp
                        <label class="form-label" id="refundsLabel{{ $row }}"@if ($labelFor !== null) for="{{ $labelFor }}"@endif>{{ $source->name }}'s payments are refunded through</label>
                        <x-permitted-action operation="changeSetting" :label="$current" testid="refundsPlugin" :words="$denied" :aria-describedby="'refundsLabel'.$row">
                            <select class="form-select" id="refunds{{ $row }}" name="pluginId" data-testid="refundsPlugin">
                                <option value="" @selected($source->pluginId === null)>Not refunded here</option>
                                @foreach ($source->choices as $choice)
                                    <option value="{{ $choice->id }}" @selected($source->pluginId === $choice->id) @disabled(! $choice->available && $source->pluginId !== $choice->id)>{{ $choice->name }}@if ($choice->reason !== null) ({{ $choice->reason }})@endif</option>
                                @endforeach
                            </select>
                        </x-permitted-action>
                    </div>
                    <x-permitted-action operation="changeSetting" label="Save" testid="saveRefunds" :words="$denied">
                        <button type="submit" class="btn btn-primary" data-testid="saveRefunds">Save<span class="visually-hidden">, {{ $source->name }}</span></button>
                    </x-permitted-action>
                </form>
            </div>
        @endforeach
    </x-card>
</x-layouts.admin>
