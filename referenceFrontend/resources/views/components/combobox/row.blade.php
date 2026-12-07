{{--
    One row of a combobox's rows (<x-combobox.rows>, App\Support\Kit\Combobox): what can be picked, with
    its id, its name and its detail carried as data for the script (public/assets/combobox.js), which
    gives it the role option as it moves it into the list. The typed words (`words`, the rows' own unless
    given) are marked in its name and its detail.

    `person` draws the row as a person: their picture and their name (<x-person-link size="md">), which
    leads where `href` says or where the person may open them. Otherwise the row is the thing's name, a
    link where `href` is given, with its type's words (`type`) beside it. `detail` is the line that tells
    two alike apart: an email address, a plan and standing. `named` false draws the row as its control
    alone, which says the name itself, as the check-in tablet's large buttons do. The slot is the row's own control, a link or
    a button of a form, which Enter presses; one marked data-mh-combobox-act is pressed before any other.
    Any other attribute is written on the row.

        <x-combobox.row :id="$one->id" :name="$one->displayName" :detail="$one->email" person :photo-url="$one->photoUrl"><x-button small>Add</x-button></x-combobox.row>
--}}
@use('App\Support\Kit\Combobox')
@aware(['words' => ''])
@props(['id', 'name', 'detail' => null, 'person' => false, 'photoUrl' => null, 'href' => null, 'type' => null, 'named' => true, 'testid' => 'comboboxRow'])
<div {{ $attributes->class(['mh-combobox__row', 'mh-combobox__row--person' => $person, 'mh-combobox__row--bare' => ! $named]) }} data-mh-combobox-option data-id="{{ $id }}" data-name="{{ $name }}" @if ($detail !== null) data-detail="{{ $detail }}" @endif @if ($type !== null) data-type="{{ $type }}" @endif data-testid="{{ $testid }}">
    @if ($named && $person)
        <x-person-link :id="$id" :name="$name" :photo-url="$photoUrl" size="md" :href="$href" :words="(string) $words" />
    @elseif ($named && $href !== null)
        <a class="mh-combobox__name" href="{{ $href }}">{{ Combobox::marked($name, (string) $words) }}</a>
    @elseif ($named)
        <span class="mh-combobox__name">{{ Combobox::marked($name, (string) $words) }}</span>
    @endif
    @if ($type !== null)
        <span class="mh-combobox__type">{{ $type }}</span>
    @endif
    @if ($detail !== null && $detail !== '')
        <span class="mh-combobox__detail">{{ Combobox::marked($detail, (string) $words) }}</span>
    @endif
    @unless ($slot->isEmpty())
        <span class="mh-combobox__act">{{ $slot }}</span>
    @endunless
</div>
