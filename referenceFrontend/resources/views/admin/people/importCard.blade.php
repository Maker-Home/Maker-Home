{{--
    The Import card of a person's page (MIG-25, MIG-29), for a person the import source keeps, their details
    or a membership not ended: when the details were last imported, when
    each such membership was, and the state of the run a refresh just started ($refreshRun, read only where
    the page names it, a ShownRefusal where it was refused). Import now, in its head, starts a refresh; it
    is drawn disabled for a caller who may not refresh people (refreshPersonFromImport). The card is the part
    personImport, drawn empty and hidden where there is no card; Import now redraws it in place with the
    run it started (ShowPerson::IMPORT), its refusal in the card.
--}}
@use('App\ApiClient\ImportRunState')
@use('App\Enums\Tone')
@use('App\Support\Admin\Words')
@use('App\Support\Api\ShownRefusal')
@php
    $imported = $person->inChargeElsewhere === true;
    $importedMemberships = array_values(array_filter($person->memberships ?? [], static fn ($membership): bool => $membership->inChargeElsewhere === true));
@endphp
@if ($imported || $importedMemberships !== [])
    <section id="personImport" data-mh-part class="card" aria-labelledby="importTitle" data-testid="importRefresh">
        <div class="card-header">
            <h2 class="card-title" id="importTitle">Import</h2>
            <div class="card-actions">
                <x-permitted-action operation="refreshPersonFromImport" label="Import now" testid="importNow" small>
                    <form method="post" action="{{ route('admin.people.importRefresh', ['personId' => $person->id, ...($fromList ?? [])]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::IMPORT }}" data-testid="importNow">
                        @csrf
                        @foreach (($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                        <x-button small>Import now</x-button>
                    </form>
                </x-permitted-action>
            </div>
        </div>
        <div class="card-body">
            @include('admin.shared.formRefusal', ['form' => 'refresh'])
            @if ($refreshRun instanceof ShownRefusal)
                <x-refusal :refusal="$refreshRun" />
            @elseif ($refreshRun !== null)
                <x-alert :tone="$refreshRun->state === ImportRunState::Failed ? Tone::Danger : Tone::Info" role="status" data-testid="refreshRun">
                    @switch ($refreshRun->state)
                        @case (ImportRunState::Waiting)
                            Waiting to start.
                            @break
                        @case (ImportRunState::Running)
                            Running.
                            @break
                        @case (ImportRunState::Finished)
                            Finished <x-moment :at="$refreshRun->finishedAt" />: {{ $refreshRun->changedCount }} changed, {{ $refreshRun->madeCount }} added, {{ $refreshRun->unchangedCount }} unchanged.
                            @break
                        @case (ImportRunState::Failed)
                            Failed: {{ $refreshRun->failure ?? 'no reason was given.' }}
                            @break
                        @default
                            {{ Words::of($refreshRun->state) }}.
                    @endswitch
                </x-alert>
            @endif
            <dl class="mb-0">
                @if ($imported)
                    <dt>Details imported</dt>
                    <dd data-testid="importedAt">@if ($person->importedAt !== null)<x-moment :at="$person->importedAt" />@else Not yet @endif</dd>
                @endif
                @foreach ($importedMemberships as $membership)
                    <dt>{{ $membership->plan->name }} imported</dt>
                    <dd data-testid="membershipBroughtAt">@if ($membership->lastBroughtAt !== null)<x-moment :at="$membership->lastBroughtAt" />@else Not yet @endif</dd>
                @endforeach
            </dl>
        </div>
    </section>
@else
    <div id="personImport" data-mh-part hidden></div>
@endif
