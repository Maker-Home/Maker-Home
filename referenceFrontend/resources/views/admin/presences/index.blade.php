{{--
    The admin's Who's here page (App\Http\Controllers\Admin\Presences\ListPresences, docs/design.md HW-10,
    SEC-67): everyone the server answers as in the building, in its order. $presences is the rows, or null
    where the API refused, with $listRefusal then, drawn in the list's place. Each row is the person's name,
    a link to their page only where the answer gives their id; the area they are in; and their last scan.
    $more says pages were left unread. $chips are the links that filter by an area at the top, All first,
    drawn only where there are two or more. The filters and the list are one part, marked to be read again
    every $readAgain seconds, and each filter redraws it in place.
--}}
@use('App\Http\Controllers\Admin\Presences\ListPresences')
@use('App\Support\Hardware\PresenceWords')
<x-layouts.admin :title="PresenceWords::TITLE">
    <x-page-header :title="PresenceWords::TITLE">{{ PresenceWords::ADMIN_LINE }}</x-page-header>
    <div id="{{ ListPresences::LIST }}" data-mh-part data-mh-read-again="{{ $readAgain }}">
        @if ($chips !== [])
            <x-chips class="mb-3" label="Areas" :chips="$chips" :target="ListPresences::LIST" data-testid="presenceAreas" />
        @endif
        <section class="card" aria-labelledby="presencesTitle" data-testid="presences">
            <div class="card-header"><h2 class="card-title" id="presencesTitle">{{ PresenceWords::TITLE }}</h2></div>
            @if ($presences === null)
                <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
            @elseif ($presences === [])
                <x-empty testid="noPresences">{{ PresenceWords::NOBODY }}</x-empty>
            @else
                <x-table :label="PresenceWords::TITLE" :headings="['Name', 'Area', 'Last scan']">
                    @foreach ($presences as $presence)
                        <tr data-testid="presence">
                            <td data-testid="presenceName">
                                @if ($presence->personId !== null)
                                    <a href="{{ route('admin.people.show', ['personId' => $presence->personId]) }}">{{ $presence->name }}</a>
                                @else
                                    {{ $presence->name }}
                                @endif
                            </td>
                            <td data-testid="presenceArea">{{ $presence->area->name }}</td>
                            <td><x-moment :at="$presence->lastCheckAt" /></td>
                        </tr>
                    @endforeach
                </x-table>
                @if ($more)
                    <div class="card-footer" data-testid="presenceMore">{{ PresenceWords::MORE }}</div>
                @endif
            @endif
        </section>
    </div>
</x-layouts.admin>
