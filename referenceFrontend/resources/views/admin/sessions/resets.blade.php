{{--
    Resetting another person's second factor (App\Http\Controllers\Admin\Sessions\FindPersonForReset):
    find the person, each shown with the email address the API answers, then reset from their row behind
    an "are you sure" that says what happens. A person the API says has no second factor is offered no
    reset; where it does not say, the reset is offered and the API answers it.
--}}
<x-layouts.admin title="Reset a second factor">
    <x-page-header title="Reset a second factor">For a person who has lost their second factor.</x-page-header>
    <x-admin.flash />
    <x-card title="Find the person" id="findResetTitle" class="mb-3">
        <form method="get" action="{{ route('admin.sessions.resets') }}" role="search">
            <label class="form-label" for="search">Name or email address</label>
            <div class="input-group">
                <input type="search" class="form-control" id="search" name="search" value="{{ $search ?? '' }}" minlength="2" maxlength="100" aria-describedby="searchHint">
                <button type="submit" class="btn btn-primary">Find</button>
            </div>
            <div class="form-hint" id="searchHint">At least 2 letters.</div>
        </form>
    </x-card>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @endif
    @if ($people !== null)
        <section class="card" aria-labelledby="foundResetTitle" data-testid="peopleFound">
            <div class="card-header"><h2 class="card-title" id="foundResetTitle">Found</h2></div>
            @if ($people->items === [])
                <div class="card-body"><x-empty testid="nobodyFound">Nobody matches.</x-empty></div>
            @else
                <x-table label="The people found" :headings="['Person', 'Email address', 'Reset']" actions>
                    @foreach ($people->items as $person)
                        <tr>
                            <td data-testid="personFound">{{ $person->name }}</td>
                            <td>{{ $person->email ?? 'None given' }}</td>
                            <td>
                                @if ($person->secondFactorSetUp === false)
                                    <span class="text-secondary">No second factor to reset</span>
                                @else
                                    <x-confirm-action :id="'reset-'.$person->id" small label="Reset the second factor" :title="'Reset '.$person->name.'\'s second factor?'" confirm="Reset it" :action="route('admin.sessions.reset', ['personId' => $person->id])" :level="3">
                                        <p class="mb-0">This happens at once. They are signed out on every browser, and they set up a new second factor the next time they sign in. They and every system admin are told. You may be asked to confirm it is you.</p>
                                    </x-confirm-action>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :cursor="$people->nextCursor" label="Pages of the people found" footer />
        </section>
    @endif
</x-layouts.admin>
