{{--
    The rows a source of the kit's combobox answers (<x-combobox>, App\Support\Kit\Combobox), in the
    element marked data-mh-combobox-rows, which public/assets/combobox.js reads from the source's page and
    moves into the list under the box. With script off the same element stands on the source's page under
    the box, a plain list with its pager.

    The slot is the rows, each an <x-combobox.row>, which marks in its words the letters typed (`words`).
    A slot with no row draws one line, "No results." or the page's own words (`none`), that cannot be picked. `refusal` is the server's
    refusal of the search, drawn in its words in place of the rows (role="alert"), which the script shows
    above the list. `more` says the source has more than it drew: a last line that cannot be picked says
    to type more, counting `shown` rows (10 by default). `pager`, a slot, is the list's pages for a page
    read with script off; the script leaves it out (data-mh-combobox-plain). `for` is the id of the one
    combobox whose rows these are, where the page draws rows for another or for none, as the kit's page
    of samples does: the script reads the first rows of its source that name no combobox or name its own.
    `testid` names the element.

        <x-combobox.rows :words="$words" :refusal="$refusal" :more="$found->totalSizeIsMore">
            @foreach ($found->items as $one)
                <x-combobox.row :id="$one->id" :name="$one->displayName" :detail="$one->email" person :photo-url="$one->photoUrl">...</x-combobox.row>
            @endforeach
        </x-combobox.rows>
--}}
@use('App\Support\Kit\Combobox')
@props(['words' => '', 'refusal' => null, 'none' => Combobox::NO_RESULTS, 'more' => false, 'shown' => Combobox::ROWS, 'for' => '', 'testid' => 'comboboxRows'])
<div class="mh-combobox__rows" data-mh-combobox-rows="{{ $for }}" data-testid="{{ $testid }}">
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @elseif ($slot->isEmpty())
        <div class="mh-combobox__row mh-combobox__row--line" data-mh-combobox-line data-testid="comboboxNone">{{ $none }}</div>
    @else
        {{ $slot }}
        @if ($more)
            <div class="mh-combobox__row mh-combobox__row--line" data-mh-combobox-line data-testid="comboboxMore">{{ Combobox::more((int) $shown) }}</div>
        @endif
    @endif
    @isset($pager)
        <div class="mh-combobox__pager" data-mh-combobox-plain>{{ $pager }}</div>
    @endisset
</div>
