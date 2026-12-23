{{--
    The Sign-ins and tokens card of a person's page (SEC-21, API-18), drawn after the Sign-in card and
    wherever it is drawn ($signInShown). $signIns is what App\Http\Controllers\Admin\People\PersonSignIns
    read: a page of where the person is signed in and a page of their personal tokens, each its refusal
    where that read was refused, with $signIns['choices'] the words of what each token can do; or null where
    nothing was read. Each table is a page at a time by its own cursor, and its pager redraws every paged
    part of the page (ShowPerson::PAGED).

    Its head holds Sign out everywhere. End on a session's row and Revoke on a token's row, each behind an
    "are you sure" box, and Sign out everywhere act in place and redraw the card (ShowPerson::SIGN_INS),
    with a refusal of any of them drawn at the top of the card in the API's words. None signs this browser
    out. Signing out everywhere leaves the person's personal tokens working, which a line of its own says
    above them. For a caller who may not end a person's sign-ins (endAllSignInSessions), or where the API
    answers that the caller is not shown them, nothing was read ($signIns null) and the card is its title and Sign out
    everywhere drawn disabled, and nothing of the person's sign-ins. On the caller's own record
    ($ownRecord) the card says so and leads to their own sign-ins, so an admin never signs this browser out
    from here. The card is the part personSignIns, drawn empty and hidden where there is no card, which the
    Sign-in card's form and Reset second factor redraw too (ShowPerson::SIGN_IN, ShowPerson::SECOND_FACTOR).
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Http\Controllers\Admin\People\PersonSignIns')
@use('App\Support\Api\ShownRefusal')
@if (! $signInShown)
    <div id="personSignIns" data-mh-part hidden></div>
@else
    <section id="personSignIns" data-mh-part class="card" aria-labelledby="signInsTitle" data-testid="signIns">
        <div class="card-header">
            <h2 class="card-title" id="signInsTitle">Sign-ins and tokens</h2>
            @if (! $ownRecord)
                <div class="card-actions">
                    <x-permitted-action operation="endAllSignInSessions" :when="$signIns !== null" label="Sign out everywhere" testid="endAllSignIns" small>
                        <x-confirm-action id="endAllSignIns" testid="endAllSignIns" small label="Sign out everywhere" confirm="Sign out everywhere" :level="3"
                                          :title="'Sign '.$person->displayName.' out everywhere?'"
                                          :action="route('admin.signInSessions.personEndAll', ['personId' => $person->id, ...($fromList ?? [])])" method="delete"
                                          :target="\App\Http\Controllers\Admin\People\ShowPerson::SIGN_INS">
                            <x-slot:fields>@foreach (($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                            <p class="mb-0">They are signed out on every browser and device, and phones set up for their badge stop working. Their personal access tokens keep working: revoke each one below.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                </div>
            @endif
        </div>
        @if ($ownRecord)
            <div class="card-body">
                <p class="mb-0" data-testid="ownSignIns">These are your own sign-ins and tokens. <a href="{{ route('portal.security') }}" data-testid="yourSignIns">Where you are signed in</a></p>
            </div>
        @elseif ($signIns !== null)
            @if ($faults->refusalFor(PersonSignIns::FORM) !== null)
                <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor(PersonSignIns::FORM)" /></div>
            @endif
            <div class="card-body pb-0"><h3 class="h4 mb-0" id="signInSessionsTitle">Where they are signed in</h3></div>
            @if ($signIns['sessions'] instanceof ShownRefusal)
                <div class="card-body"><x-refusal :refusal="$signIns['sessions']" /></div>
            @elseif ($signIns['sessions']->items === [])
                <div class="card-body"><x-empty testid="noSignInSessions">Not signed in anywhere.</x-empty></div>
            @else
                <x-table label="Where they are signed in" :headings="['Device', 'Signed in', 'Last used', 'End']" actions>
                    @foreach ($signIns['sessions']->items as $signInSession)
                        <tr>
                            <td>{{ $signInSession->device }}</td>
                            <td>{{ $moments->show($signInSession->firstSeenAt) }}</td>
                            <td>{{ $moments->show($signInSession->lastUsedAt) }}</td>
                            <td>
                                <x-confirm-action :id="'endSignIn-'.$signInSession->id" small label="End" title="End this sign-in?" confirm="End" :level="3"
                                                  :action="route('admin.signInSessions.personEnd', ['personId' => $person->id, 'signInSessionId' => $signInSession->id, ...($fromList ?? [])])" method="delete"
                                                  :target="\App\Http\Controllers\Admin\People\ShowPerson::SIGN_INS">
                                    <x-slot:fields>@foreach (($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                    <p class="mb-0">{{ $signInSession->device }} is signed out at once.</p>
                                </x-confirm-action>
                            </td>
                        </tr>
                    @endforeach
                </x-table>
                <x-pager :target="\App\Http\Controllers\Admin\People\ShowPerson::PAGED" footer :list="$signIns['sessions']" :cursor="$signIns['sessions']->nextCursor" :name="PersonSignIns::SESSIONS_CURSOR" :filters="\App\Http\Controllers\Admin\People\ShowPerson::KEPT" label="Pages of where they are signed in" />
            @endif
            <div class="card-body pb-0">
                <h3 class="h4" id="personalTokensTitle">Personal access tokens</h3>
                <p class="mb-0" data-testid="tokensKeepWorkingLine">Their personal access tokens keep working when they are signed out everywhere. Revoke each one by itself.</p>
            </div>
            @if ($signIns['tokens'] instanceof ShownRefusal)
                <div class="card-body"><x-refusal :refusal="$signIns['tokens']" /></div>
            @elseif ($signIns['tokens']->items === [])
                <div class="card-body"><x-empty testid="noPersonalTokens">No personal access tokens.</x-empty></div>
            @else
                <x-table label="Their personal access tokens" :headings="['Name', 'What it may do', 'Created', 'Last used', 'Expires', 'Revoke']" actions>
                    @foreach ($signIns['tokens']->items as $personalToken)
                        <tr>
                            <x-feature::keys.personal-token-cells :token="$personalToken" :words="$signIns['choices']" />
                            <td>
                                <x-confirm-action :id="'revokeToken-'.$personalToken->id" small label="Revoke" :title="'Revoke '.$personalToken->name.'?'" confirm="Revoke" :level="3"
                                                  :action="route('admin.signInSessions.personRevokeToken', ['personId' => $person->id, 'personalTokenId' => $personalToken->id, ...($fromList ?? [])])" method="delete"
                                                  :target="\App\Http\Controllers\Admin\People\ShowPerson::SIGN_INS">
                                    <x-slot:fields>@foreach (($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                    <p class="mb-0">Scripts that use it stop working at once. {{ $person->displayName }} is told.</p>
                                </x-confirm-action>
                            </td>
                        </tr>
                    @endforeach
                </x-table>
                <x-pager :target="\App\Http\Controllers\Admin\People\ShowPerson::PAGED" footer :list="$signIns['tokens']" :cursor="$signIns['tokens']->nextCursor" :name="PersonSignIns::TOKENS_CURSOR" :filters="\App\Http\Controllers\Admin\People\ShowPerson::KEPT" label="Pages of their personal access tokens" />
            @endif
        @endif
    </section>
@endif
