{{--
    The Billing switch page, its Memberships tab (App\Http\Controllers\Admin\BillingSwitch\ListBillerSwitches,
    MIG-14, MIG-16, MIG-17, ADM-1): $switches a page of the API's list, or null where the API refused, with
    $refusal then, shown above the rows; $cursor the page's cursor, $kept the address's filters and order,
    for the pager, and $address the address as it stands, its page included, for Reload. Over it stands the
    list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\BillingSwitch\BillerSwitchList): one form with Biller, Ready and Renews at
    the source, sent by its one Apply, then Sort by Paid through and Clear all. $filtered says whether a
    filter is set. $links holds the address of each membership, invoice and payment the person may open,
    by its id; anything else is plain words. Under the head a line says whether the automatic switch is on
    ($automaticSwitch, null where the person may not read settings), and the head links to its setting,
    drawn disabled for a person who may not change settings.

    Each row is one membership: its member, its plan, how the source renews it, the day it is paid
    through, whether a card is saved, when it was last refreshed, its status in the server's own words
    (Ready, Switched on a day with the reason it was switched, or Not ready: and each of the server's
    sentences), with a warning and the
    payments where the source charged after the switch, and its first charge here. Its actions:
    - Refresh starts a refresh of the member from the source; the row then says so and offers Reload
      ($refreshing names the membership whose row it is), which reads the list again. Drawn disabled
      where the person may not refresh a person from the source.
    - Switch, on a row the source bills, and Hand back, on a row billed here, each behind the kit's "are
      you sure" (<x-confirm-action>), which says in the row's own figures what follows and takes a reason.
      Each is drawn disabled where the person may not switch the biller, with its own words, and carries the row's version tag
      (App\Support\Admin\RecordTags). After a refusal of that row's form the box is drawn open, with the
      server's words and the reason typed.
    Every form carries its own idempotency key where its operation takes one, and acts in place: each
    redraws the list's results (ListBillerSwitches::ROWS). The list shows fifty memberships a page, under the
    kit's pager. Where it is a table its columns are not squeezed: it scrolls sideways inside its box (`wide`),
    its actions set apart; on a phone it is a stack of blocks.
--}}
@use('App\ApiClient\MembershipBiller')
@use('App\Enums\Tone')
@use('App\Http\Controllers\Admin\BillingSwitch\BillerSwitchWords')
@use('App\Http\Controllers\Admin\BillingSwitch\ListBillerSwitches')
@use('App\Http\Controllers\Admin\BillingSwitch\RefreshSwitchMember')
@use('App\Http\Controllers\Admin\BillingSwitch\SwitchMembershipBiller')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="ListBillerSwitches::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListBillerSwitches::TITLE">
        Each membership the source bills or once billed, whether it can be switched to billing here, and what happened after it was.
        <x-slot:actions>
            <x-button :href="route('admin.settings.show', ['settingKey' => ListBillerSwitches::AUTOMATIC_SWITCH_SETTING])" operation="setSetting" testid="automaticSwitchSetting">Automatic switch setting</x-button>
        </x-slot:actions>
    </x-page-header>
    <p data-testid="automaticSwitch">{{ BillerSwitchWords::automaticSwitch($automaticSwitch) }}</p>
    @include('admin.billingSwitch.tabs')

    <x-tab-panel>

        <x-list-bar :bar="$bar" label="Billing switch" class="mb-3" />

        <x-list-bar.results>
            <section class="card" aria-labelledby="switchesTitle" data-testid="billerSwitches">
                <div class="card-header"><h2 class="card-title" id="switchesTitle">Memberships</h2></div>
                <x-kept-line :of="\App\Http\Controllers\Admin\BillingSwitch\SwitchMembershipBiller::HANDED_BACK" card testid="switchedNext" />
                @if ($refusal !== null)
                    <div class="card-body"><x-refusal :refusal="$refusal" /></div>
                @elseif ($switches->items === [])
                    <x-empty testid="noBillerSwitches">{{ $filtered ? 'No row fits these filters.' : 'No membership is billed at the source.' }}</x-empty>
                @else
                    <x-table label="Billing switch" :headings="['Member', 'Plan', 'Renews at the source', 'Paid through', 'Saved card', 'Last refreshed', 'Status', 'First charge', 'Actions']" actions wide>
                        @foreach ($switches->items as $row)
                            @php
                                $membershipId = $row->membership->id;
                                $name = $row->membership->person->name;
                                $billerForm = SwitchMembershipBiller::form($membershipId, $row->billedBy === MembershipBiller::Here ? MembershipBiller::ImportSource : MembershipBiller::Here);
                                $refreshForm = RefreshSwitchMember::form($membershipId);
                                $here = $row->billedBy === MembershipBiller::Here;
                            @endphp
                            <tr id="switch-{{ $membershipId }}" data-testid="switchRow">
                                <td data-testid="switchMember">
                                    @if (isset($links['membership'][$membershipId]))
                                        <a href="{{ $links['membership'][$membershipId] }}">{{ $name }}</a>
                                    @else
                                        {{ $name }}
                                    @endif
                                </td>
                                <td>{{ $row->membership->plan->name }}</td>
                                <td data-testid="switchRenewal">{{ BillerSwitchWords::renewal($row->sourceRenewal) }}</td>
                                <td data-testid="switchPaidThrough">{{ MembershipWords::day($row->paidThrough, 'None') }}</td>
                                <td data-testid="switchSavedCard">{{ BillerSwitchWords::savedCard($row->savedMethod) }}</td>
                                <td data-testid="switchRefreshed">@if ($row->lastBroughtAt !== null)<x-moment :at="$row->lastBroughtAt" />@else Never @endif</td>
                                <td data-testid="switchStatus">
                                    <x-status :tone="$row->ready || $here ? Tone::Success : Tone::Neutral">{{ BillerSwitchWords::status($row) }}</x-status>
                                    @if ($here && $row->billerReason !== null)
                                        <p class="small mb-0" data-testid="switchReason">{{ $row->billerReason }}</p>
                                    @endif
                                    @if (! $here && ! $row->ready && $row->notReadyReasons !== [])
                                        <ul class="small mb-0 ps-3" data-testid="switchReasons">
                                            @foreach ($row->notReadyReasons as $reason)
                                                <li>{{ $reason->message }}</li>
                                            @endforeach
                                        </ul>
                                    @endif
                                    @if ($row->sourcePaymentsSinceSwitch !== [])
                                        <div class="mt-1" data-testid="chargedAtSource">
                                            <x-status tone="danger">Charged at the source after the switch</x-status>
                                            <ul class="small mb-0 ps-3">
                                                @foreach ($row->sourcePaymentsSinceSwitch as $payment)
                                                    <li>
                                                        @if (isset($links['payment'][$payment->paymentId]))
                                                            <a href="{{ $links['payment'][$payment->paymentId] }}" data-testid="sourcePayment">{{ MembershipWords::day($payment->receivedOn) }}, {{ MoneyWords::money($payment->amount) }}</a>
                                                        @else
                                                            {{ MembershipWords::day($payment->receivedOn) }}, {{ MoneyWords::money($payment->amount) }}
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endif
                                </td>
                                <td data-testid="switchFirstCharge">
                                    @if ($row->firstCharge === null)
                                        <span class="text-secondary">None yet</span>
                                    @elseif (isset($links['invoice'][$row->firstCharge->invoiceId]))
                                        <a href="{{ $links['invoice'][$row->firstCharge->invoiceId] }}" data-testid="firstChargeInvoice">{{ MembershipWords::day($row->firstCharge->dueOn) }}, {{ MoneyWords::invoiceState($row->firstCharge->state) }}</a>
                                    @else
                                        {{ MembershipWords::day($row->firstCharge->dueOn) }}, {{ MoneyWords::invoiceState($row->firstCharge->state) }}
                                    @endif
                                </td>
                                <td>
                                    @include('admin.shared.formRefusal', ['form' => $refreshForm])
                                    @if ($refreshing === $membershipId)
                                        <p class="small mb-1" data-testid="switchRefreshing">Refreshing from the source. Reload the row in a moment.</p>
                                    @endif
                                    <div class="btn-list flex-nowrap">
                                        @if ($refreshing === $membershipId)
                                            <x-button small :href="route('admin.billingSwitch.index', $address)" :target="\App\Http\Controllers\Admin\BillingSwitch\ListBillerSwitches::ROWS" testid="switchReload">Reload</x-button>
                                        @endif
                                        <x-permitted-action operation="refreshPersonFromImport" label="Refresh" testid="switchRefresh" small>
                                            <form method="post" action="{{ route('admin.billingSwitch.refresh', ['personId' => $row->membership->person->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\BillingSwitch\ListBillerSwitches::ROWS }}" data-testid="switchRefresh">
                                                @csrf
                                                <input type="hidden" name="membershipId" value="{{ $membershipId }}">
                                                <x-button small>Refresh</x-button>
                                            </form>
                                        </x-permitted-action>
                                        @if ($here)
                                            <x-permitted-action operation="switchMembershipBiller" label="Hand back" testid="handBack" small :words="ListBillerSwitches::NO_PERMISSION">
                                                <x-confirm-action :id="'handBack-'.$membershipId" testid="handBack" small tone="primary" label="Hand back" :title="'Hand '.$name.'\'s membership back to the source'" confirm="Hand back"
                                                                  :action="route('admin.billingSwitch.membershipBiller', ['membershipId' => $membershipId])" method="put" :level="3" :opens="$faults->form === $billerForm" :target="\App\Http\Controllers\Admin\BillingSwitch\ListBillerSwitches::ROWS" :etag="\App\Support\Admin\RecordTags::forForm(request(), $billerForm, $row->etag)">
                                                    <x-slot:fields>
                                                        <input type="hidden" name="billedBy" value="{{ MembershipBiller::ImportSource->value }}">
                                                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), $billerForm) }}">
                                                    </x-slot:fields>
                                                    @include('admin.shared.formRefusal', ['form' => $billerForm])
                                                    <p>This system stops billing it. It is paid through {{ MembershipWords::day($row->paidThrough, 'no day') }}.</p>
                                                    <p>Turn its automatic renewal back on at the source afterwards.</p>
                                                    <x-field :form="$billerForm" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="Kept with the membership." />
                                                    <p class="mb-0">You may be asked to confirm it is you.</p>
                                                </x-confirm-action>
                                            </x-permitted-action>
                                        @else
                                            <x-permitted-action operation="switchMembershipBiller" label="Switch" testid="switchHere" small :words="ListBillerSwitches::NO_PERMISSION">
                                                <x-confirm-action :id="'switchHere-'.$membershipId" testid="switchHere" small tone="primary" label="Switch" :title="'Switch '.$name.'\'s membership to billing here'" confirm="Switch"
                                                                  :action="route('admin.billingSwitch.membershipBiller', ['membershipId' => $membershipId])" method="put" :level="3" :opens="$faults->form === $billerForm" :target="\App\Http\Controllers\Admin\BillingSwitch\ListBillerSwitches::ROWS" :etag="\App\Support\Admin\RecordTags::forForm(request(), $billerForm, $row->etag)">
                                                    <x-slot:fields>
                                                        <input type="hidden" name="billedBy" value="{{ MembershipBiller::Here->value }}">
                                                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), $billerForm) }}">
                                                    </x-slot:fields>
                                                    @include('admin.shared.formRefusal', ['form' => $billerForm])
                                                    <dl class="row mb-2" data-testid="switchFacts">
                                                        <dt class="col-6">Paid through at the source</dt>
                                                        <dd class="col-6">{{ MembershipWords::day($row->paidThrough, 'No day given') }}</dd>
                                                        <dt class="col-6">Renews at the source</dt>
                                                        <dd class="col-6">{{ BillerSwitchWords::renewal($row->sourceRenewal) }}</dd>
                                                        <dt class="col-6">Saved card</dt>
                                                        <dd class="col-6">{{ BillerSwitchWords::savedCard($row->savedMethod) }}</dd>
                                                    </dl>
                                                    <div data-testid="switchNext">
                                                        @foreach (BillerSwitchWords::whatFollows($row) as $line)
                                                            <p>{{ $line }}</p>
                                                        @endforeach
                                                    </div>
                                                    <x-field :form="$billerForm" :faults="$faults" field="reason" label="Reason" type="textarea" value="" hint="Needed when no card is saved. Kept with the membership." />
                                                    <p class="mb-0">You may be asked to confirm it is you.</p>
                                                </x-confirm-action>
                                            </x-permitted-action>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-pager :list="$switches" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.billingSwitch.index', $kept) : null"
                               :previous="$switches !== null && $switches->previousCursor !== null ? route('admin.billingSwitch.index', [...$kept, 'cursor' => $switches->previousCursor]) : null"
                               :next="$switches !== null && $switches->nextCursor !== null ? route('admin.billingSwitch.index', [...$kept, 'cursor' => $switches->nextCursor]) : null" label="Pages of the billing switch" />
            </section>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
