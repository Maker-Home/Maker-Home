{{--
    Finding the person to give a role to (App\Http\Controllers\Admin\Roles\FindPerson): each found by
    name, with the email address beside it where the API answers it, so two people of one name are told
    apart. A person found leads to their roles, where Give a role opens its form.
--}}
<x-layouts.admin title="Give a role" width="reading">
    <x-page-header title="Give a role" :back="route('admin.roles.index')" back-label="Roles">
        Find the person first.
    </x-page-header>
    <x-card title="Find the person" id="findTitle" class="mb-3">
        <form method="get" action="{{ route('admin.roles.people') }}" role="search" data-mh-target="findResults">
            <x-field field="search" id="search" label="Name or email address" type="search" width="long" :value="$search ?? ''" hint="At least 2 letters." minlength="2" maxlength="100">
                <x-slot:suffix><x-button variant="primary">Find</x-button></x-slot:suffix>
            </x-field>
        </form>
    </x-card>
    <div id="findResults" data-mh-part>
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
        @endif
        @if ($people !== null)
            <x-card title="Found" id="foundTitle" part="foundList" testid="peopleFound" flush>
                @if ($people->items === [])
                    <x-empty icon="user">No results.</x-empty>
                @else
                    <div class="list-group list-group-flush">
                        @foreach ($people->items as $person)
                            <a class="list-group-item list-group-item-action" href="{{ route('admin.roles.person', ['personId' => $person->id]) }}" data-testid="personFound">
                                <x-person-link :id="$person->id" :name="$person->displayName" :photo-url="$person->photoUrl" size="md" :href="false" />
                                @if ($person->email !== null)
                                    <span class="text-secondary d-block">{{ $person->email }}</span>
                                @endif
                            </a>
                        @endforeach
                    </div>
                @endif
                <x-admin.pager target="foundList" :list="$people" :cursor="$people->nextCursor" label="Pages of the people found" :footer="true" />
            </x-card>
        @endif
    </div>
</x-layouts.admin>
