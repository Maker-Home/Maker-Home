{{--
    The search a line of pills adds from (App\Http\Controllers\Admin\Picks\PickSearch): $title ("Add a
    certification"), the box Name with Search, sent to the page's own address, and the things found
    ($found, each its id, name and type's words or null), up to 20, the list marked
    data-mh-pick-results. Each is an option marked data-mh-pick with its id, name and type, which
    public/assets/pillsField.js reads into the panel under the line and adds as a pill, and a link that,
    with script off, leads back to the form with it added (admin.picks.add). With script off the page is
    reached from the line's add control with the form's typing kept ($line names the line, $back the form's
    page): Search keeps both, and Cancel leads back to the form as it was typed. $whyOff is the kit's
    sentence where the person may not see the set, in place of the box and the results; $refusal a refused
    list in the server's words.
--}}
@use('App\Http\Controllers\Admin\Picks\AddPick')
@use('App\Support\Kit\Pills')
<x-layouts.admin :title="$title" width="reading">
    <x-page-header :title="$title" :back="$back" back-label="Back to the form" />
    @if ($whyOff !== null)
        <p class="text-secondary" data-testid="pickNoPermission">{{ $whyOff }}</p>
    @else
        <x-card title="Find by name" id="pickFindTitle" class="mb-3">
            <form method="get" action="{{ request()->url() }}" role="search" aria-label="{{ $title }}" data-mh-target="findResults">
                @if ($line !== null)
                    <input type="hidden" name="{{ Pills::FOR }}" value="{{ $line }}">
                @endif
                <x-field field="pickFind" :name="Pills::FIND" id="pickFind" label="Name" type="search" width="long" :value="$words" autocomplete="off">
                    <x-slot:suffix><x-button variant="primary">Search</x-button></x-slot:suffix>
                </x-field>
            </form>
        </x-card>
        <div id="findResults" data-mh-part>
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @endif
            <x-card title="Results" id="pickFoundTitle" testid="pickFound" flush>
                <div data-mh-pick-results>
                    @if ($refusal !== null)
                        <p class="text-secondary mb-0 px-3 py-2" data-testid="pickRefused">{{ $refusal->message }}</p>
                    @elseif ($found === [])
                        <p class="text-secondary mb-0 px-3 py-2" data-testid="pickNone">No results.</p>
                    @else
                        <ul class="list-group list-group-flush">
                            @foreach ($found as $thing)
                                <li class="list-group-item d-flex flex-wrap align-items-center gap-2" role="option" aria-selected="false" data-mh-pick data-id="{{ $thing['id'] }}" data-name="{{ $thing['name'] }}" data-type="{{ $thing['type'] ?? '' }}" data-testid="pickResult">
                                    <a class="me-auto" href="{{ route('admin.picks.add', [AddPick::ID => $thing['id'], AddPick::NAME => $thing['name'], AddPick::TYPE => $thing['type']]) }}">{{ $thing['name'] }}</a>
                                    @if ($thing['type'] !== null)
                                        <span class="text-secondary">{{ $thing['type'] }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </x-card>
        </div>
    @endif
</x-layouts.admin>
