{{--
    The member directory (App\Http\Controllers\Portal\Directory\ShowDirectory): a search box, a plain form
    that sends the words in the query, and the people found, as a table that stacks on a phone, each name
    a link to the person's entry, with what they chose to show; a link to the next page where there is
    one. With nothing found it says so. Beside it a card with the person's own listing and Change, which
    opens its form's own page in a modal. A part the API refused says so in its place.
--}}
@use('App\ApiClient\DirectoryAgeReason')
@use('App\Http\Controllers\Portal\Directory\ShowDirectory')
@use('App\Support\Search\TypedWords')
<x-layouts.portal :title="ShowDirectory::TITLE">
    <x-page-header :title="ShowDirectory::TITLE">Members who chose to be listed, and what each of them shows. Find who can help with a tool or a skill.</x-page-header>
    @include('admin.shared.done')

    <x-card title="Your listing" id="listingTitle" testid="ownListing">
        @if ($listingRefused !== null)
            <x-refusal :refusal="$listingRefused" />
        @else
            @if ($listing->ageReason === DirectoryAgeReason::Under18)
                <p data-testid="listingAge">The directory shows members from 18, so you are not in it, whatever you choose.</p>
            @elseif ($listing->ageReason === DirectoryAgeReason::NoDateOfBirth)
                <p data-testid="listingAge">The directory shows members from 18, and we have no date of birth for you, so you are not in it. Once we have one, you are listed as you chose.</p>
            @elseif ($listing->shown)
                <p data-testid="listingShown">You are in the directory.</p>
            @elseif ($listing->listed)
                <p data-testid="listingNotShown">You chose to be listed, but the directory shows only members in good standing, so you are not in it now.</p>
            @else
                <p data-testid="listingNotListed">You are not in the directory.</p>
            @endif
            <a class="btn btn-outline-primary btn-sm" href="{{ route('portal.directory.listing.edit') }}" data-mh-modal data-testid="changeListing">Change your listing</a>
        @endif
    </x-card>

    <x-card title="Find a member" id="directoryTitle" testid="directory" flush>
        <div class="card-body">
            <form method="get" action="{{ route('portal.directory') }}" role="search" data-testid="directorySearch">
                <label class="form-label" for="directoryWords">Name, skill or certification</label>
                <div class="d-flex gap-2">
                    <input type="search" class="form-control" id="directoryWords" name="{{ TypedWords::FIELD }}" value="{{ $words }}" autocomplete="off">
                    <button type="submit" class="btn btn-primary">Search</button>
                </div>
            </form>
        </div>
        @if ($searchRefused !== null)
            <div class="card-body pt-0"><x-refusal :refusal="$searchRefused" /></div>
        @elseif ($people === [])
            <div class="card-body pt-0">
                <x-empty icon="search" testid="directoryNone">{{ $words === '' ? 'Nobody is listed yet.' : 'Nobody listed matches those words.' }}</x-empty>
            </div>
        @else
            <x-table :headings="['Name', 'Email', 'Also shows']" label="Members found">
                @foreach ($people as $person)
                    <tr data-testid="directoryPerson">
                        <td><a href="{{ route('portal.directory.entry', ['personId' => $person->personId]) }}">{{ $person->name }}</a></td>
                        <td>
                            @if ($person->email !== null)
                                <a href="mailto:{{ $person->email }}">{{ $person->email }}</a>
                            @else
                                —
                            @endif
                        </td>
                        <td>{{ $person->fields === [] ? '—' : implode('; ', array_map(static fn (\App\ApiClient\DirectoryEntryField $field): string => $field->name.': '.$field->value, $person->fields)) }}</td>
                    </tr>
                @endforeach
            </x-table>
            @if ($nextCursor !== null)
                <div class="card-footer">
                    <a href="{{ route('portal.directory', [TypedWords::FIELD => $words, ShowDirectory::CURSOR_FIELD => $nextCursor]) }}" data-testid="directoryMore">Show more members</a>
                </div>
            @endif
        @endif
    </x-card>
</x-layouts.portal>
