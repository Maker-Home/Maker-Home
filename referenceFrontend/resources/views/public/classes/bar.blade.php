{{--
    The bar of a catalog of classes (App\Support\Portal\ClassCatalog, POR-8), on the visitor's Classes page
    and the member's: Views, All classes or Coming up (<x-dropdown>, $views), and, where $search is true, as
    it is unless given, the search by name, a GET form to the page ($page) that keeps the view and the group
    ($chosen). The member's page gives it false, since the header's search box finds a class (ADM-13), and its
    bar holds Views alone. Each redraws the part $part in place.
    It is drawn with the list bar's classes and not by <x-list-bar>, which reads a person's saved views, since
    a catalog keeps none.
--}}
@use('App\Enums\ButtonVariant')
@use('App\Support\Portal\ClassCatalog')
<div class="mh-bar" data-testid="classesBar">
    <div class="mh-bar__row">
        <x-dropdown :label="$chosen->coming ? 'Coming up' : 'All classes'" variant="soft" testid="classesViews">
            @foreach ($views as $view)
                <x-dropdown.item :href="$view['href']" :target="$part" :current="$view['current']">{{ $view['label'] }}</x-dropdown.item>
            @endforeach
        </x-dropdown>
        @if ($search ?? true)
            <form method="get" action="{{ $page }}" class="mh-bar__main" role="search" aria-label="Search classes" data-testid="classesSearch" data-mh-target="{{ $part }}">
                @if ($chosen->coming)
                    <input type="hidden" name="{{ ClassCatalog::VIEW }}" value="{{ ClassCatalog::COMING }}">
                @endif
                @if ($chosen->group !== null)
                    <input type="hidden" name="{{ ClassCatalog::GROUP }}" value="{{ $chosen->group }}">
                @endif
                <div class="mh-bar__search">
                    <x-field :field="ClassCatalog::SEARCH" id="classesSearchWords" type="search" label="Search classes" hide-label :value="$chosen->search"
                             placeholder="Search classes" autocomplete="off" maxlength="100">
                        <x-slot:suffix><x-button :variant="ButtonVariant::Secondary" testid="classesSearchSend">Search</x-button></x-slot:suffix>
                    </x-field>
                </div>
            </form>
        @endif
    </div>
</div>
