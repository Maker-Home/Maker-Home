{{--
    The Claiming page (App\Http\Controllers\Admin\Claiming\ListClaimStates, MIG-4, W-72): $states is a
    page of the API's list of the people the move brought, oldest record first, and $cursor the page's
    cursor. Each row names the person, with a link to their page, where they stand (ClaimWords), when
    they were last invited and when their link stops working. A person held back says why, and claims at
    the door. $mayInvite draws Start a run and, on a row nobody has invited or whose link ran out, the
    button that sends that person the link, whose form carries its own key of $keys. On a phone the
    table is a stack of blocks.
--}}
@use('App\ApiClient\ClaimState')
@use('App\Support\Admin\ClaimWords')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="Claiming">
    <x-page-header title="Claiming">
        Each person brought over in the move claims their record with a link sent to the email address on file. Members in good standing are sent theirs first.
        @if ($mayInvite)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.claiming.run') }}" data-mh-modal data-testid="startClaimRun">Start a run</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="People brought over" id="claimStatesTitle" flush testid="claimStates">
        @if ($states->items === [])
            <x-empty testid="noClaimStates">Nobody was brought over in the move, so nobody has a record to claim.</x-empty>
        @else
            <x-table label="People brought over" :headings="['Person', 'Status', 'Invited', 'Link works until']" :actions="$mayInvite">
                @foreach ($states->items as $entry)
                    @php($send = ClaimWords::sendLabel($entry))
                    <tr data-testid="claimStateRow">
                        <td><a href="{{ route('admin.people.show', ['personId' => $entry->person->id]) }}">{{ $entry->person->name }}</a></td>
                        <td>
                            {{ ClaimWords::state($entry->state) }}
                            @if ($entry->heldBack !== null)
                                <div class="text-secondary small" data-testid="claimHeldBack">{{ ClaimWords::heldBack($entry->heldBack) }}. Give them a sign-in at the door after checking a photo ID.</div>
                            @endif
                        </td>
                        <td><x-moment :at="$entry->invitedAt" /></td>
                        <td>
                            @if ($entry->state === ClaimState::Invited)
                                <x-moment :at="$entry->linkExpiresAt" />
                            @else
                                <span class="text-secondary">—</span>
                            @endif
                        </td>
                        @if ($mayInvite)
                            <td>
                                @if ($send !== null)
                                    <form method="post" action="{{ route('admin.claiming.invite', ['personId' => $entry->person->id]) }}" data-testid="sendClaimLink">
                                        @csrf
                                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys[$entry->person->id] }}">
                                        <button type="submit" class="btn btn-outline-primary btn-sm">{{ $send }}<span class="visually-hidden"> to {{ $entry->person->name }}</span></button>
                                    </form>
                                @endif
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager footer :first="$cursor !== null ? route('admin.claiming.index') : null" :next="$states->nextCursor !== null ? route('admin.claiming.index', ['cursor' => $states->nextCursor]) : null" label="Pages of the people brought over" />
    </x-card>
</x-layouts.admin>
