{{--
    The Payment method requests page (App\Http\Controllers\Admin\Money\MethodRequests\ListMethodRequests,
    PAY-49, MIG-5, PAY-59): $requests a page of the API's list, $state and $reason the filters on, as
    chips and a choice, and $cursor the page's cursor. Each row names the person, leading to their page,
    why they were asked, when, whether they have saved a method since, when a link was last opened and
    when the newest runs out. Where $mayManage, a request still waiting offers Send a reminder, an "are you
    sure" box carrying its key from $reminderKeys, and the header offers Ask people. On a phone the table
    is a stack of blocks.
--}}
@use('App\ApiClient\RecoveryMethodRequestReason')
@use('App\ApiClient\RecoveryMethodRequestState')
@use('App\Http\Controllers\Admin\Money\MethodRequests\ListMethodRequests')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $kept = array_filter(['state' => $state?->value, 'reason' => $reason?->value]);
    $chips = [['label' => 'All', 'href' => route('admin.methodRequests.index', array_filter(['reason' => $reason?->value])), 'current' => $state === null]];
    foreach (RecoveryMethodRequestState::cases() as $one) {
        $chips[] = ['label' => BillingWords::requestState($one), 'href' => route('admin.methodRequests.index', [...$kept, 'state' => $one->value]), 'current' => $state === $one];
    }
    $reasons = ['' => 'Any'];
    foreach (RecoveryMethodRequestReason::cases() as $one) {
        $reasons[$one->value] = BillingWords::requestReason($one);
    }
@endphp
<x-layouts.admin title="Payment method requests">
    <x-page-header title="Payment method requests">
        Who was asked to save a payment method at the payment company now in use, and who has.
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.methodRequests.create') }}" data-testid="askPeople">Ask people</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    @foreach ($reminderKeys as $requestId => $key)
        @include('admin.shared.formRefusal', ['form' => ListMethodRequests::reminderForm($requestId)])
    @endforeach
    <x-chips label="Status" :chips="$chips" class="mb-3" data-testid="stateChips" />
    <x-filters :action="route('admin.methodRequests.index')" id="requestFilters" :active="$reason !== null ? 1 : 0" label="Filter the requests" data-testid="requestFilters">
        @if ($state !== null)
            <input type="hidden" name="state" value="{{ $state->value }}">
        @endif
        <x-choices name="reason" label="Reason" :choices="$reasons" :value="$reason?->value ?? ''" id="reason" stacked />
    </x-filters>
    <x-card title="Requests" id="requestsTitle" flush testid="methodRequests">
        @if ($requests->items === [])
            <x-empty testid="noRequests">{{ $kept === [] ? 'Nobody has been asked to save a payment method.' : 'No request is in this list.' }}</x-empty>
        @else
            <x-table label="Requests" :headings="['Person', 'Reason', 'Asked', 'Status', 'Link last opened', 'Link expires', '']" actions>
                @foreach ($requests->items as $item)
                    <tr data-testid="requestRow">
                        <td><a href="{{ route('admin.people.show', ['personId' => $item->person->id]) }}">{{ $item->person->name }}</a></td>
                        <td>{{ BillingWords::requestReason($item->reason) }}</td>
                        <td><x-moment :at="$item->requestedAt" /></td>
                        <td>
                            @if ($item->state === RecoveryMethodRequestState::Saved)
                                <span class="badge bg-success-lt">Saved</span>@if ($item->savedAt !== null) <x-moment :at="$item->savedAt" />@endif
                            @else
                                <span class="badge bg-warning-lt">{{ BillingWords::requestState($item->state) }}</span>
                            @endif
                        </td>
                        <td>@if ($item->linkOpenedAt !== null)<x-moment :at="$item->linkOpenedAt" />@else Never @endif</td>
                        <td>@if ($item->linkExpiresAt !== null)<x-moment :at="$item->linkExpiresAt" />@else No link sent @endif</td>
                        <td>
                            @if ($mayManage && $item->state !== RecoveryMethodRequestState::Saved)
                                <x-confirm-action :id="'remind'.$item->id" testid="sendReminder" label="Send a reminder" tone="primary" small
                                                  :title="'Send '.$item->person->name.' a reminder?'" confirm="Send the reminder"
                                                  :action="route('admin.methodRequests.remind', ['methodRequestId' => $item->id])">
                                    <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $reminderKeys[$item->id] ?? '' }}"></x-slot:fields>
                                    <p class="text-secondary">They get the message again, with a new link.</p>
                                </x-confirm-action>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager footer :first="$cursor !== null ? route('admin.methodRequests.index', $kept) : null"
                       :next="$requests->nextCursor !== null ? route('admin.methodRequests.index', [...$kept, 'cursor' => $requests->nextCursor]) : null" label="Pages of the requests" />
    </x-card>
</x-layouts.admin>
