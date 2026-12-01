{{--
    The Badge card of the Access section of a person's page (ACC-6): each phone enrolled for the person's badge, revoked
    ones among them, with its name, when it was enrolled, when it was last used, and whether it works or
    when it was revoked. $phones is the page of listBadgeEnrollments, ten at a time with the pager in the
    foot, a ShownRefusal where it was refused, or null where the caller may not see the badge's phones,
    which draws no card. A working phone's row has Revoke, behind an "are you sure", drawn disabled for a
    caller who may not revoke a badge (revokeBadgeEnrollment), with its refusal beside it. The card is the part
    personBadge, drawn empty where there is no card, which Revoke redraws in place
    (PersonAccessReader::BADGE); the pager redraws both paged cards (ShowPerson::PAGED).
--}}
@use('App\Http\Controllers\Admin\People\PersonAccessReader')
@use('App\Support\Api\ShownRefusal')
@if ($phones !== null)
    <section id="personBadge" data-mh-part class="card" aria-labelledby="badgeTitle" data-testid="badge">
        <div class="card-header"><h2 class="card-title" id="badgeTitle">Badge</h2></div>
        @if ($phones instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$phones" /></div>
        @elseif ($phones->items === [])
            <x-empty testid="noPhones">No phones enrolled.</x-empty>
        @else
            <x-table label="Phones enrolled for the badge" :headings="['Phone', 'Enrolled', 'Last used', 'Status', '']" actions>
                @foreach ($phones->items as $phone)
                    <tr data-testid="phone">
                        <td>{{ $phone->name }}</td>
                        <td><x-moment :at="$phone->createdAt" /></td>
                        <td>@if ($phone->lastUsedAt !== null)<x-moment :at="$phone->lastUsedAt" />@else Never @endif</td>
                        <td>
                            @if ($phone->revokedAt === null)
                                <x-status tone="success">Working</x-status>
                            @else
                                Revoked <x-moment :at="$phone->revokedAt" />
                            @endif
                        </td>
                        <td>
                            @if ($phone->revokedAt === null)
                                <x-permitted-action operation="revokeBadgeEnrollment" :relationships="$relationships" label="Revoke" testid="revokeBadge" small>
                                    <x-confirm-action :id="'revokeBadge-'.$phone->id" testid="revokeBadge" label="Revoke" confirm="Revoke" small level="3"
                                                      :title="'Revoke the badge on '.$phone->name.'?'"
                                                      :action="route('admin.people.badgeEnrollments.revoke', ['personId' => $person->id, 'badgeEnrollmentId' => $phone->id, ...($fromList ?? [])])"
                                                      :target="\App\Http\Controllers\Admin\People\PersonAccessReader::BADGE">
                                        <x-slot:fields>@foreach (($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                        <p class="mb-0">The badge stops working on that phone now.</p>
                                    </x-confirm-action>
                                </x-permitted-action>
                            @endif
                            @include('admin.shared.formRefusal', ['form' => PersonAccessReader::formFor($phone->id)])
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if (! $phones instanceof ShownRefusal)
            <x-admin.pager :target="\App\Http\Controllers\Admin\People\ShowPerson::PAGED" footer :list="$phones" :cursor="$phones->nextCursor" :name="PersonAccessReader::PHONES_CURSOR"
                           :filters="\App\Http\Controllers\Admin\People\ShowPerson::KEPT" label="Pages of the phones" />
        @endif
    </section>
@else
    <div id="personBadge" data-mh-part></div>
@endif
