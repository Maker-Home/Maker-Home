{{--
    The kit's combobox in each of its states (App\Http\Controllers\Kit\ShowComboboxParts), in the admin's
    layout. The live sample searches the sample roll at $source, which is this page: as a person types,
    public/assets/combobox.js asks it by POST and moves in the rows it draws under the box ($found, the
    rows of $words, null before a search, $more where the roll holds more), and with script off Search
    opens it with the rows under the box. Then a line of pills whose combobox picks several
    (<x-pills-field>, `picks="many"`) from the sample set, which it asks at $source as it takes the focus
    and as a person types ($things, drawn for a POST alone, for its box, kitCategories-find), and which
    loads public/assets/pillsField.js; and the live search (`live`), which draws the part under it again
    in place from $source as a person types, the roll's people for $words, or a line before two letters
    or for no match. Then a value of a form, picked, with Clear; one drawn disabled
    with the kit's sentence; the tablet's large one; and the rows as the source draws them: the typed
    letters marked ($sam, typed "sam"), no match, more than are drawn and a source that cannot be read
    ($cannotRead). $components is the component page in the admin's layout.
--}}
<x-layouts.admin title="Combobox parts" width="full">
    <x-slot:scripts>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Combobox parts" :back="$components" back-label="Frontend components">
        A search that offers rows to pick from as a person types, in each of its states.
    </x-page-header>

    <section class="mh-kit-part" aria-labelledby="comboboxLiveTitle" data-testid="comboboxLivePart">
        <h2 class="mh-kit-part__title" id="comboboxLiveTitle">Find a person</h2>
        <p class="mh-kit-part__line">Type two letters or more of a name or an email address from the sample roll. Each row opens a search for that person.</p>
        <x-card title="Find a person" id="comboboxLiveCard" level="3">
            <x-combobox :source="route('kit.combobox')" label="Name or email" hint="Type 2 or more letters." :words="$words" id="kitFind" testid="kitFind" />
            @if ($found !== null)
                <x-combobox.rows :words="$words" :more="$more" for="kitFind">
                    @foreach ($found as [$id, $name, $detail])
                        <x-combobox.row :id="$id" :name="$name" :detail="$detail" person><x-button small :href="$source.'?search='.rawurlencode($name)">Open</x-button></x-combobox.row>
                    @endforeach
                </x-combobox.rows>
            @endif
        </x-card>
    </section>

    <section class="mh-kit-part" aria-labelledby="comboboxSeveralTitle" data-testid="comboboxSeveralPart">
        <h2 class="mh-kit-part__title" id="comboboxSeveralTitle">Several, and in place</h2>
        <x-grid>
            <x-card title="Pick several" id="comboboxManyCard" level="3">
                <form method="get" action="{{ $source }}" aria-label="Sample class">
                    <x-pills-field field="kitCategories" name="kitCategories" label="Categories" hint="Add opens a search of the sample set. Each pick adds a pill and the list stays open." :chosen="[['id' => 'sampleWoodworking', 'name' => 'Woodworking']]" :search="route('kit.combobox')" add-label="+ Add a category" testid="kitMany" />
                </form>
                @if ($things !== null)
                    <x-combobox.rows :words="$words" for="kitCategories-find" testid="kitManyRows">
                        @foreach ($things as [$id, $name])
                            <x-combobox.row :id="$id" :name="$name" />
                        @endforeach
                    </x-combobox.rows>
                @endif
            </x-card>
            <x-card title="Results in place" id="comboboxLiveResultsCard" level="3">
                <x-combobox :source="route('kit.combobox')" label="Name or email" hint="The results under the box are drawn again as you type." :words="$words" live="kitLiveResults" id="kitLive" testid="kitLive" data-mh-target="kitLiveResults" />
                <div id="kitLiveResults" class="mt-3" data-mh-part data-testid="kitLiveResults">
                    @if ($found === null)
                        <p class="text-secondary mb-0">Type two letters or more to see the sample people.</p>
                    @elseif ($found === [])
                        <x-empty icon="search" testid="kitLiveNone">No sample person matches these words.</x-empty>
                    @else
                        <x-table :headings="['Name', 'Detail']" label="Sample people found" :card="false">
                            @foreach ($found as [$id, $name, $detail])
                                <tr data-testid="kitLiveRow"><td>{{ $name }}</td><td>{{ $detail }}</td></tr>
                            @endforeach
                        </x-table>
                    @endif
                </div>
            </x-card>
        </x-grid>
    </section>

    <section class="mh-kit-part" aria-labelledby="comboboxStatesTitle" data-testid="comboboxStatesPart">
        <h2 class="mh-kit-part__title" id="comboboxStatesTitle">The box</h2>
        <x-grid>
            <x-card title="Picked, a value of the form" id="comboboxPickedCard" level="3">
                <form method="get" action="{{ $source }}" aria-label="Sample invoice">
                    <x-combobox :source="route('kit.combobox')" value="payerPersonId" :chosen="['id' => 'samplePersonMembership', 'name' => 'Sample Membership']" label="Payer" hint="The invoice is raised to this person." id="kitPayer" testid="kitPayer" />
                </form>
            </x-card>
            <x-card title="Disabled with words" id="comboboxOffCard" level="3">
                <x-combobox :source="route('kit.combobox')" label="Name or email" disabled why-off="You do not have permission for this. Open the person's page and grant it from their Certifications card." id="kitOff" testid="kitOff" />
            </x-card>
            <x-card title="Large, from three letters" id="comboboxLargeCard" level="3">
                <x-combobox :source="route('kit.combobox')" label="Your name" hide-label placeholder="Type your name" :fewest="3" large id="kitLarge" testid="kitLarge" />
            </x-card>
        </x-grid>
    </section>

    <section class="mh-kit-part" aria-labelledby="comboboxRowsTitle" data-testid="comboboxRowsPart">
        <h2 class="mh-kit-part__title" id="comboboxRowsTitle">The rows</h2>
        <p class="mh-kit-part__line">The rows a source draws, as a page read with script off shows them under the box.</p>
        <x-grid>
            <x-card title="Rows for sam" id="comboboxRowsCard" level="3">
                <x-combobox.rows words="sam" more :shown="3" for="kitSamples" testid="kitRows">
                    @foreach ($sam as [$id, $name, $detail])
                        <x-combobox.row :id="$id" :name="$name" :detail="$detail" person><x-button small :href="$source.'?search='.rawurlencode($name)">Open</x-button></x-combobox.row>
                    @endforeach
                </x-combobox.rows>
            </x-card>
            <x-card title="No match" id="comboboxNoneCard" level="3">
                <x-combobox.rows words="zqx" for="kitSamples" testid="kitNone" />
            </x-card>
            <x-card title="Cannot read" id="comboboxRefusedCard" level="3">
                <x-combobox.rows words="sam" :refusal="$cannotRead" for="kitSamples" testid="kitRefused" />
            </x-card>
        </x-grid>
    </section>
</x-layouts.admin>
