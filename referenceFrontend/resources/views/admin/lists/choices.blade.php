{{--
    The choices of a list's filter of a record (App\Http\Controllers\Admin\Lists\ShowListChoices, ADM-1),
    which the filter's pill on the list's bar fetches when it is opened: each record ($links) named as a link
    to the list with the field ($field) set to it, under the filter's label ($title), or the sentence that
    there is nothing to choose from. With script, assets/listBar.js asks for the same choices as JSON and
    draws each in the pill as a radio, sending nothing until Apply. With script off it is this page, a link
    opens the list with that choice set, and Back leads to the list ($back).
--}}
@use('App\Http\Controllers\Admin\Lists\ShowListChoices')
<x-layouts.admin :title="$title" width="reading">
    <x-page-header :title="$title" :back="$back" />
    <x-card :title="$title" id="choicesTitle" testid="listChoices" flush>
        @if ($links === [])
            <x-empty>{{ ShowListChoices::NONE }}</x-empty>
        @else
            <ul class="list-group list-group-flush">
                @foreach ($links as $link)
                    <li class="list-group-item"><a href="{{ $link['href'] }}" data-mh-choice data-field="{{ $field }}" data-value="{{ $link['value'] }}" data-testid="listChoice">{{ $link['name'] }}</a></li>
                @endforeach
            </ul>
        @endif
    </x-card>
</x-layouts.admin>
