{{--
    The card Recent activity of a piece of hardware's page (ADM-16, HW-7, ACC-13), drawn only for a piece
    whose type asks the access check, as $activity says (App\Http\Controllers\Admin\Hardware\HardwareActivity).
    Two short lists, newest first, five lines each. Hooks sent to it: the last deliveries to the piece's own
    subscription, each the hook, and Delivered, or its status with the reply it got, then when it was last sent.
    Access record: the last entries of the access record from the piece, each Allowed, or Refused with the reason,
    the person as the server gave them to this caller, then its moment. A line is one row where it fits. Each list ends with a button to the
    whole list filtered to the piece, drawn disabled for a person who may not read it, and an empty one says so. For a person who may not read a list, the kit's
    sentence stands in its place and nothing is read. Where the server asks the person to confirm it is them
    first, the list says so, and Confirm it's you opens the page again by its address to ask it. A refusal of
    a read is drawn in the server's words.
--}}
@use('App\Http\Controllers\Admin\Hardware\HardwareActivity')
@use('App\ApiClient\AccessAction')
@use('App\ApiClient\WebhookDeliveryState')
@use('App\Support\Admin\AccessRecordWords')
@use('App\Support\Admin\IntegrationWords')
@use('App\Support\Kit\NoPermission')
@php
    $parts = [
        'hooks' => ['title' => 'Hooks sent to it', 'empty' => 'No hooks sent yet.', 'linked' => $piece->webhookSubscription !== null],
        'records' => ['title' => 'Access record', 'empty' => 'No scans yet.', 'linked' => true],
    ];
    $confirmAt = route('admin.hardware.show', ['hardwareId' => $piece->id, ...$kept, HardwareActivity::CONFIRM => '1']).'#hardwareActivityTitle';
@endphp
<x-card title="Recent activity" id="hardwareActivityTitle" testid="hardwareActivity" :level="3" flush>
    @foreach ($parts as $name => $part)
        @php($read = $activity[$name])
        <section data-testid="{{ $name === 'hooks' ? 'hardwareHooksSent' : 'hardwareAccessRecord' }}">
            <div class="card-body pb-2"><h4 class="h5 mb-0">{{ $part['title'] }}</h4></div>
            @if (! $read['shown'])
                <x-empty :testid="$name.'NoPermission'">{{ NoPermission::WORDS }}</x-empty>
            @elseif ($read['confirmFirst'])
                <x-empty :testid="$name.'ConfirmFirst'">
                    These are shown once you confirm it is you.
                    <x-slot:action>
                        <x-button variant="primary" :href="$confirmAt" :testid="$name.'Confirm'" data-mh-page>Confirm it's you</x-button>
                    </x-slot:action>
                </x-empty>
            @elseif ($read['refused'] !== null)
                <div class="card-body"><x-refusal :refusal="$read['refused']" /></div>
            @elseif ($read['list'] === null || $read['list']->items === [])
                <x-empty :testid="$name.'None'">{{ $part['empty'] }}</x-empty>
            @else
                <ul class="list-group list-group-flush" data-testid="{{ $name }}Lines">
                    @foreach ($read['list']->items as $line)
                        <li class="list-group-item d-flex flex-wrap justify-content-between align-items-baseline column-gap-3" data-testid="{{ $name }}Line">
                            @if ($name === 'hooks')
                                <div>
                                    {{ IntegrationWords::hook($line->hookName) }}
                                    <x-status :tone="IntegrationWords::stateTone($line->state)">{{ IntegrationWords::deliveryState($line->state) }}</x-status>
                                    @if ($line->state !== WebhookDeliveryState::Delivered && $line->lastStatus !== null)
                                        <span class="text-secondary" data-testid="hooksLineStatus">{{ IntegrationWords::reply($line->lastStatus) }}</span>
                                    @endif
                                </div>
                                <div class="small text-secondary text-nowrap">@if ($line->lastAttemptAt !== null)<x-moment :at="$line->lastAttemptAt" />@else Not sent @endif</div>
                            @else
                                <div>
                                    @if ($line->action === AccessAction::Unlock)
                                        <x-status>{{ AccessRecordWords::action($line->action) }}</x-status>
                                    @elseif ($line->allowed)
                                        <x-status tone="success">Allowed</x-status>
                                    @else
                                        <x-status tone="danger">Refused</x-status> {{ AccessRecordWords::reason($line->reason) }}
                                    @endif
                                    <span data-testid="recordsLinePerson">{{ $line->person?->name ?? '—' }}</span>
                                </div>
                                <div class="small text-secondary text-nowrap"><x-moment :at="$line->checkedAt" /></div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($part['linked'])
                <div class="card-body pt-2 text-end">
                    @if ($name === 'hooks')
                        <x-button small :href="route('admin.webhookDeliveries', ['webhookSubscriptionId' => $piece->webhookSubscription->id])" operation="listWebhookDeliveries" testid="hooksAll">Delivery log</x-button>
                    @else
                        <x-button small :href="route('admin.accessRecords', ['hardwareId' => $piece->id])" operation="listAccessRecords" testid="recordsAll">Access record</x-button>
                    @endif
                </div>
            @endif
        </section>
    @endforeach
</x-card>
