{{--
    The Tax rates page (App\Http\Controllers\Admin\Money\Taxes\ShowTaxTable, PAY-65 to PAY-72): $table as
    read, $items the services with the class each is set apart in, their refusal, or null for a person
    who may not manage services, $today the organization's day. Each action is drawn disabled where the
    person may not make the call its form makes. It leads with what is taxed now: nothing, until a class is taxed and a rate of it is
    in force. Each class is a card: taxed or not, on whose advice, and its rates, each with the day it
    starts and whether it is in force. Then the class of each type of invoice line, and of each service.
    Each form opens in a modal, and its save redraws the table in place (public/assets/parts.js): what is
    taxed now, the classes, the types and the services (#taxTable, ShowTaxTable::TABLE).
--}}
@use('App\ApiClient\InvoiceLineType')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Api\ShownRefusal')
@php
    $names = [];
    $taxedNow = [];
    foreach ($table->classes as $class) {
        $names[$class->key] = $class->name;
        if ($class->taxed && in_array('In force', BillingWords::rateStatuses($class->taxes, $today), true)) {
            $taxedNow[$class->key] = true;
        }
    }
    $className = static fn (?string $key): string => $key === null ? 'Not taxed' : ($names[$key] ?? 'A class not in the table');
@endphp
<x-layouts.admin title="Tax rates">
    <x-page-header title="Tax rates">
        Each type of invoice line is in a tax class. A class charges tax only once it is switched on and one of its rates has started.
        <x-slot:actions>
            <x-permitted-action operation="changeTaxClass" label="Add a class" testid="addClass">
                <a class="btn btn-primary" href="{{ route('admin.taxes.classes.create') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Taxes\ShowTaxTable::TABLE }}" data-testid="addClass">Add a class</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <div id="taxTable" data-mh-part>
        <div @class(['alert', 'alert-info' => $taxedNow === [], 'alert-warning' => $taxedNow !== []]) role="status" data-testid="taxedNow">
            @if ($taxedNow === [])
                Nothing is taxed now. No class is switched on with a rate in force.
            @else
                Tax is charged now on the lines of: {{ implode(', ', array_map(static fn (string $key): string => $names[$key], array_keys($taxedNow))) }}.
            @endif
        </div>
        @if ($table->classes === [])
            <x-card title="Classes" id="classesTitle" testid="taxClasses">
                <x-empty testid="noClasses">No tax class yet.</x-empty>
            </x-card>
        @endif
        @foreach ($table->classes as $class)
            @php($statuses = BillingWords::rateStatuses($class->taxes, $today))
            <x-card :title="$class->name" :id="'class'.$class->key" flush testid="taxClass">
                <div class="card-body d-flex flex-wrap gap-2 align-items-center" data-testid="classHead">
                    <span @class(['badge', 'bg-success-lt' => $class->taxed, 'bg-secondary-lt' => ! $class->taxed]) data-testid="classTaxed">{{ $class->taxed ? 'Taxed' : 'Not taxed' }}</span>
                    @if ($class->advisedBy !== null)
                        <span class="text-secondary" data-testid="advisedBy">Set on the advice of {{ $class->advisedBy }}.</span>
                    @endif
                    <span class="btn-list ms-auto">
                        <x-permitted-action operation="changeTaxClass" label="Edit" testid="editClass" small>
                            <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.taxes.classes.edit', ['taxClassKey' => $class->key]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Taxes\ShowTaxTable::TABLE }}" data-testid="editClass">Edit</a>
                        </x-permitted-action>
                        <x-permitted-action operation="addTaxRate" label="Add a rate" testid="addRate" small>
                            <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.taxes.rates.create', ['taxClassKey' => $class->key]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Taxes\ShowTaxTable::TABLE }}" data-testid="addRate">Add a rate</a>
                        </x-permitted-action>
                    </span>
                </div>
                @if ($class->taxes === [])
                    <x-empty testid="noRates">No rate yet. Add one before switching the class on.</x-empty>
                @else
                    <x-table :label="'Rates of '.$class->name" :headings="['Tax', 'Rate', 'Starts', 'Status']">
                        @foreach ($class->taxes as $place => $rate)
                            <tr data-testid="taxRate">
                                <td>{{ $rate->name }}</td>
                                <td>{{ BillingWords::percent($rate->rateMillionths) }}</td>
                                <td>{{ MembershipWords::day($rate->startsOn) }}</td>
                                <td>{{ $statuses[$place] }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
            </x-card>
        @endforeach
        <x-card title="Types of invoice line" id="lineTypesTitle" flush testid="lineTypes">
            <x-table label="Types of invoice line" :headings="['Type', 'Class', '']" actions>
                @foreach ($table->lineTypes as $row)
                    <tr data-testid="lineTypeRow">
                        <td>{{ MoneyWords::lineType($row->lineType) }}</td>
                        <td>{{ $className($row->taxClassKey) }}</td>
                        <td>
                            @if ($row->lineType instanceof InvoiceLineType)
                                <x-permitted-action operation="setLineTypeTaxClass" label="Edit" testid="editLineType" small>
                                    <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.taxes.lineTypes.edit', ['lineType' => $row->lineType->value]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Taxes\ShowTaxTable::TABLE }}" data-testid="editLineType">Edit</a>
                                </x-permitted-action>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        </x-card>
        <x-card title="Items" id="itemsTitle" flush testid="itemClasses">
            @if ($items === null)
                <div class="card-body text-secondary" data-testid="itemsHidden">Which class each item is in is shown to a person who may manage items.</div>
            @elseif ($items instanceof ShownRefusal)
                <div class="card-body"><x-refusal :refusal="$items" /></div>
            @elseif ($items->items === [])
                <x-empty testid="noItems">No item is offered.</x-empty>
            @else
                <x-table label="Items" :headings="['Item', 'Class', '']" actions>
                    @foreach ($items->items as $item)
                        <tr data-testid="itemRow">
                            <td>{{ $item->name }}</td>
                            <td>{{ $item->taxClassKey === null ? 'As recurring items' : $className($item->taxClassKey) }}</td>
                            <td>
                                <x-permitted-action operation="setItemTaxClass" label="Edit" testid="editItem" small>
                                    <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.taxes.items.edit', ['itemId' => $item->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Taxes\ShowTaxTable::TABLE }}" data-testid="editItem">Edit</a>
                                </x-permitted-action>
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
        </x-card>
    </div>
</x-layouts.admin>
