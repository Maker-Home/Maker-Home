{{--
    The At a glance column of a piece of hardware's page (D317, <x-record-aside>), read from the piece the page
    reads and from the access record its Recent activity card reads, and nothing else. Both cards stand in
    its `lead`, so on a phone they stand above the section. The status card: In service, or Out of service in
    the danger tone with the reason under it (<x-status>), Deleted for a retired piece; when it was last seen
    in the kit's big line (.mh-record-aside__figure), "Never seen" where it never was, in the warning tone
    while the server counts it offline, the mark the list of hardware gives a piece not seen lately; and
    under it its location and area. The Summary: Type; Reads, the types of credential it reads; Release, the
    version it runs, with an update pending, or one not taken in the warning tone; Faults, how many it
    reports and when, or "None"; Unlocked, until when, or "No", left out for a type with no lock; Last scan,
    when and whether it was allowed, from the access record the page read, left out where that read was not
    made or gave nothing to show; Key, its name, a link to the key's page, where it holds a key the caller may
    see; and Added, when, and by whom or by which key. Every other line links to the Details tab. Each card
    is a part of the page (hardwareGlance, hardwareGlanceSummary), which every press of the page redraws
    (ShowHardware::DETAILS).
--}}
@use('App\ApiClient\AccessAction')
@use('App\ApiClient\CannotUnlockReason')
@use('App\ApiClient\HardwareState')
@use('App\Support\Admin\AccessRecordWords')
@use('App\Support\Admin\HardwareWords')
@php
    $tab = '#hardwareDetailsSection';
    $records = $activity['records'] ?? null;
    $lastScan = is_array($records) && $records['shown'] && ! $records['confirmFirst'] && $records['refused'] === null && $records['list'] !== null ? ($records['list']->items[0] ?? null) : null;
    $faultCount = count($piece->faults);
@endphp
<x-record-aside>
    <x-slot:lead>
        <x-card title="Status" id="hardwareGlanceTitle" part="hardwareGlance" testid="glanceLead" :level="2">
            @if ($piece->state === HardwareState::Retired)
                <x-status data-testid="glanceStatus">Deleted</x-status>
            @elseif ($piece->inService)
                <x-status tone="success" data-testid="glanceStatus">In service</x-status>
            @else
                <x-status tone="danger" data-testid="glanceStatus">Out of service</x-status>
                @if ($piece->outOfServiceReason !== null)
                    <p class="text-danger mt-1 mb-0" data-testid="glanceOutOfService">{{ $piece->outOfServiceReason }}</p>
                @endif
            @endif
            <p @class(['mh-record-aside__figure', 'text-warning' => $piece->state === HardwareState::Offline]) data-testid="glanceFigure">{{ HardwareWords::seen($piece, $now) }}</p>
            <p class="text-secondary mb-0" data-testid="glanceUnder">{{ HardwareWords::location($piece) }}@if ($piece->area !== null && $piece->area->name !== $piece->location?->name) · {{ $piece->area->name }}@endif</p>
        </x-card>
        <x-card title="Summary" id="hardwareGlanceSummaryTitle" part="hardwareGlanceSummary" testid="glanceSummary" :level="2">
            <dl class="mb-0">
                <dt>Type</dt><dd data-testid="glanceType"><a href="{{ $tab }}">{{ HardwareWords::type($piece->type) }}</a></dd>
                <dt>Reads</dt><dd data-testid="glanceReads"><a href="{{ $tab }}">{{ $piece->credentialTypes === [] ? 'Nothing' : HardwareWords::reads($piece) }}</a></dd>
                <dt>Release</dt>
                <dd data-testid="glanceRelease"><a href="{{ $tab }}">{{ HardwareWords::version($piece) }}</a>
                    @if ($piece->release !== null)
                        <x-status tone="info">Update to {{ $piece->release->version }} pending</x-status>
                    @elseif ($piece->releaseNotTaken !== null)
                        <x-status tone="warning" data-testid="glanceReleaseNotTaken">{{ $piece->releaseNotTaken->version }} not taken</x-status>
                    @endif
                </dd>
                <dt>Faults</dt><dd data-testid="glanceFaults"><a href="{{ $tab }}">{{ $faultCount === 0 ? 'None' : $faultCount.' '.($faultCount === 1 ? 'fault' : 'faults') }}</a>@if ($faultCount > 0 && $piece->faultsReportedAt !== null) · reported <x-moment :at="$piece->faultsReportedAt" />@endif</dd>
                @if ($piece->cannotUnlockReason !== CannotUnlockReason::NoLatch)
                    <dt>Unlocked</dt><dd data-testid="glanceUnlocked"><a href="{{ $tab }}">{{ HardwareWords::unlockedUntil($piece, $moments->zone()) ?? 'No' }}</a></dd>
                @endif
                @if ($lastScan !== null)
                    <dt>Last scan</dt>
                    <dd data-testid="glanceLastScan"><a href="{{ $tab }}"><x-moment :at="$lastScan->checkedAt" /></a> ·
                        @if ($lastScan->action === AccessAction::Unlock)
                            {{ mb_strtolower(AccessRecordWords::action($lastScan->action)) }}
                        @elseif ($lastScan->allowed)
                            <x-status tone="success">Allowed</x-status>
                        @else
                            <x-status tone="danger">Refused</x-status>
                        @endif
                    </dd>
                @endif
                @if ($piece->key !== null)
                    <dt>Key</dt><dd data-testid="glanceKey"><a href="{{ route('admin.keys.show', ['integrationKeyId' => $piece->key->id]) }}" data-testid="hardwareKeyName">{{ $piece->key->name }}</a></dd>
                @endif
                <dt>Added</dt>
                <dd class="mb-0" data-testid="glanceAdded"><x-moment :at="$piece->createdAt" />@if ($piece->addedByIntegrationKey !== null) · by {{ $piece->addedByIntegrationKey->name }}@elseif ($piece->addedBy !== null) · by <x-person-link :person="$piece->addedBy" plain class="text-decoration-underline" />@endif</dd>
            </dl>
        </x-card>
    </x-slot:lead>
</x-record-aside>
