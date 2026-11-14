{{--
    The report of every holding of a role (App\Http\Controllers\Admin\Roles\ListGivenRoles), with when
    each ends and was last used, so powers nobody uses can be taken back; and, where $shell is given, who
    has a shell on the server: a ShellAccess, or the refusal of a read it is made from. $mayChangeShell
    offers the ticks and their Save. Where they are given, the keys that read personal data
    ($readingKeys), the keys that have outlived their maker ($outlivingKeys) and the subscriptions that
    carry personal data ($carryingSubscriptions), each a page of the API's list or the refusal of its read.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.admin title="Who holds which role">
    <div class="page-header d-print-none">
        <h1 class="page-title">Who holds which role</h1>
    </div>
    <x-admin.flash />
    <section class="card mb-3" aria-labelledby="holdingsTitle" data-testid="holdings">
        <div class="card-header"><h2 class="card-title" id="holdingsTitle">Every holding</h2></div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="The holdings, which scroll sideways on a narrow screen">
            <table class="table card-table table-vcenter">
                <thead>
                    <tr><th scope="col">Person</th><th scope="col">Role</th><th scope="col">Given</th><th scope="col">Ends</th><th scope="col">Last used</th></tr>
                </thead>
                <tbody>
                    @forelse ($holdings->items as $holding)
                        <tr>
                            <td><a href="{{ route('admin.roles.person', ['personId' => $holding->person->id]) }}">{{ $holding->person->name }}</a></td>
                            <td><a href="{{ route('admin.roles.show', ['roleId' => $holding->role->id]) }}">{{ $holding->role->name }}</a></td>
                            <td>{{ $moments->show($holding->givenAt) }}</td>
                            <td>{{ $moments->show($holding->endsAt, 'When ended') }}</td>
                            <td>{{ $moments->show($holding->lastUsedAt) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">Nobody holds a role.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer"><x-admin.pager :cursor="$holdings->nextCursor" label="Pages of the holdings" /></div>
    </section>
    @if ($readingKeys !== null)
        @include('admin.roles.keysCard', ['keys' => $readingKeys, 'cardId' => 'keysReadingPersonalData', 'title' => 'Keys that read personal data', 'empty' => 'No key that is not revoked reads personal data.', 'hint' => 'Each key not revoked one of whose permissions reads personal data.', 'cursorName' => \App\Http\Controllers\Admin\Roles\ListGivenRoles::READING_KEYS_CURSOR])
    @endif
    @if ($outlivingKeys !== null)
        @include('admin.roles.keysCard', ['keys' => $outlivingKeys, 'cardId' => 'keysOutlivingMaker', 'title' => 'Keys that have outlived their maker', 'empty' => 'No working key has outlived its maker.', 'hint' => 'Each working key whose maker is gone, suspended or no longer holds every permission it was given. A key revoked or past its end has outlived nobody.', 'cursorName' => \App\Http\Controllers\Admin\Roles\ListGivenRoles::OUTLIVING_KEYS_CURSOR])
    @endif
    @if ($carryingSubscriptions !== null)
        <section class="card mb-3" aria-labelledby="subscriptionsCarryingTitle" data-testid="subscriptionsCarryingPersonalData">
            <div class="card-header"><h2 class="card-title" id="subscriptionsCarryingTitle">Outgoing webhooks that carry personal data</h2></div>
            @if ($carryingSubscriptions instanceof \App\Support\Api\ShownRefusal)
                <div class="card-body"><x-refusal :refusal="$carryingSubscriptions" /></div>
            @else
                <div class="table-responsive" tabindex="0" role="region" aria-label="The subscriptions that carry personal data, which scroll sideways on a narrow screen">
                    <table class="table card-table table-vcenter">
                        <thead>
                            <tr><th scope="col">Address</th><th scope="col">Hooks</th><th scope="col">Last delivered</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($carryingSubscriptions->items as $subscription)
                                <tr>
                                    <td><a href="{{ route('admin.webhooks.show', ['webhookSubscriptionId' => $subscription->id]) }}">{{ $subscription->address }}</a></td>
                                    <td>{{ count($subscription->hooks) }}</td>
                                    <td><x-moment :at="$subscription->lastDeliveredAt" /></td>
                                </tr>
                            @empty
                                <tr><td colspan="3">No subscription carries personal data.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <x-admin.pager :cursor="$carryingSubscriptions->nextCursor" :name="\App\Http\Controllers\Admin\Roles\ListGivenRoles::CARRYING_SUBSCRIPTIONS_CURSOR" label="Pages of the subscriptions that carry personal data" :footer="true" />
            @endif
        </section>
    @endif
    @if ($shell !== null)
        <section class="card" aria-labelledby="shellAccessTitle" data-testid="shellAccess">
            <div class="card-header"><h2 class="card-title" id="shellAccessTitle">Who has a shell on the server</h2></div>
            @if ($shell instanceof \App\Support\Api\ShownRefusal)
                <div class="card-body"><x-refusal :refusal="$shell" /></div>
            @else
                <form method="post" action="{{ route('admin.roles.shellAccess') }}">
                    @csrf
                    @method('PUT')
                    @foreach ($shell->listed() as $personId)
                        <input type="hidden" name="{{ \App\Support\Admin\Roles\ShellAccess::LISTED_FIELD }}[]" value="{{ $personId }}">
                    @endforeach
                    <div class="card-body">
                        <p class="text-secondary">Every system admin now. Tick each one who can open a shell on the server. The list is a record kept by hand: ticking gives nobody a shell.</p>
                        @forelse ($shell->admins as $admin)
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="{{ \App\Support\Admin\Roles\ShellAccess::FIELD }}[]" value="{{ $admin['id'] }}" @checked($admin['listed']) @disabled(! $mayChangeShell)>
                                <span class="form-check-label">{{ $admin['name'] }}</span>
                            </label>
                        @empty
                            <p>Nobody holds the global admin permission.</p>
                        @endforelse
                        @if ($shell->noLonger !== [])
                            <h3 class="h4 mt-3">On the list, and no longer a system admin</h3>
                            <p class="text-secondary">Take each off once their shell is gone.</p>
                            @foreach ($shell->noLonger as $personId)
                                <label class="form-check" data-testid="shellAccessNoLonger">
                                    <input class="form-check-input" type="checkbox" name="{{ \App\Support\Admin\Roles\ShellAccess::FIELD }}[]" value="{{ $personId }}" checked @disabled(! $mayChangeShell)>
                                    <span class="form-check-label"><a href="{{ route('admin.people.show', ['personId' => $personId]) }}"><code>{{ $personId }}</code></a></span>
                                </label>
                            @endforeach
                        @endif
                        @if ($shell->unseen !== [])
                            <h3 class="h4 mt-3">On the list, and not among the system admins shown to you</h3>
                            <p class="text-secondary">The member system does not show you whether each of these still holds the role. Ask someone who may see them to check the role before you take anyone off.</p>
                            @foreach ($shell->unseen as $personId)
                                <label class="form-check" data-testid="shellAccessUnseen">
                                    <input class="form-check-input" type="checkbox" name="{{ \App\Support\Admin\Roles\ShellAccess::FIELD }}[]" value="{{ $personId }}" checked @disabled(! $mayChangeShell)>
                                    <span class="form-check-label"><code>{{ $personId }}</code></span>
                                </label>
                            @endforeach
                        @endif
                    </div>
                    @if ($mayChangeShell)
                        <div class="card-footer">
                            <p class="form-hint">Saving sends the ticks you changed and asks you to prove it is you again.</p>
                            <button type="submit" class="btn btn-primary">Save who has a shell</button>
                        </div>
                    @endif
                </form>
            @endif
        </section>
    @endif
</x-layouts.admin>
