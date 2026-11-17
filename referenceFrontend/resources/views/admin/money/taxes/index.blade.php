{{--
    The Tax rates page (App\Http\Controllers\Admin\Money\Taxes\ShowTaxTable, PAY-65 to PAY-72): $table as
    read, $services the services with the class each is set apart in, their refusal, or null for a person
    who may not manage services, $today the organization's day, and $mayManage whether the person may
    change the table. It leads with what is taxed now: nothing, until a class is taxed and a rate of it is
    in force. Each class is a card: taxed or not, on whose advice, and its rates, each with the day it
    starts and whether it is in force. Then the class of each type of invoice line, and of each service.
    Each form opens in a modal.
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
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.taxes.classes.create') }}" data-mh-modal data-testid="addClass">Add a class</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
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
                @if ($mayManage)
                    <span class="btn-list ms-auto">
                        <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.taxes.classes.edit', ['taxClassKey' => $class->key]) }}" data-mh-modal data-testid="editClass">Edit</a>
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.taxes.rates.create', ['taxClassKey' => $class->key]) }}" data-mh-modal data-testid="addRate">Add a rate</a>
                    </span>
                @endif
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
                        @if ($mayManage && $row->lineType instanceof InvoiceLineType)
                            <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.taxes.lineTypes.edit', ['lineType' => $row->lineType->value]) }}" data-mh-modal data-testid="editLineType">Edit</a>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
    </x-card>
    <x-card title="Services" id="servicesTitle" flush testid="serviceClasses">
        @if ($services === null)
            <div class="card-body text-secondary" data-testid="servicesHidden">Which class each service is in is shown to a person who may manage services.</div>
        @elseif ($services instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$services" /></div>
        @elseif ($services->items === [])
            <x-empty testid="noServices">No service is offered.</x-empty>
        @else
            <x-table label="Services" :headings="['Service', 'Class', '']" actions>
                @foreach ($services->items as $service)
                    <tr data-testid="serviceRow">
                        <td>{{ $service->name }}</td>
                        <td>{{ $service->taxClassKey === null ? 'As extra services' : $className($service->taxClassKey) }}</td>
                        <td>
                            @if ($mayManage)
                                <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.taxes.services.edit', ['serviceId' => $service->id]) }}" data-mh-modal data-testid="editService">Edit</a>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>
</x-layouts.admin>
