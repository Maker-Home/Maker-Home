{{--
    The kit's search that offers rows to pick from as a person types (`docs/reference/frontend.md`, Fields;
    App\Support\Kit\Combobox). It is the combobox of the WAI-ARIA pattern: a field of the role combobox
    that controls a list of the role listbox, the focus staying in the field while the arrow keys move
    through the rows.

    With script off it is a plain search form, `role="search"`, that opens `source` by GET with the
    words in the field `search` (`name`), as Search says; the page there draws its rows under the box
    (<x-combobox.rows>) with its pager. With script, public/assets/combobox.js hides Search, asks `source`
    by POST as a person types, after a pause and from `fewest` letters, with the form's fields and the
    page's forgery secret, and moves the rows the answer draws (the element marked data-mh-combobox-rows)
    into the list under the box. The slot stands inside the form before the box: the page's kept fields,
    and a choice that goes with each search, as a session's range.

    `label` stands over the box, or is heard alone (`hideLabel`); `placeholder`, `hint` and `width` (a
    case of App\Enums\FieldWidth, the whole width by default) are those of <x-field>. `words` is what was typed,
    drawn back in the box. `fewest` is the fewest letters the API's operation takes (its minLength): 2 by
    default, as the roll and the search take. `before` is `none`, nothing asked before the fewest letters,
    or `rows`, the source asked with no words as the box takes the focus.

    `value` makes it a field of its form, holding no form of its own: a pick writes the row's id to the
    hidden field of that name and its name in the box, and Clear (×) empties both. `redraws` names parts of
    the page, by their ids, that follow its value: at each pick and each Clear they are drawn again in place
    from `redrawAt`, the page's own address, with the value under `redrawKey` (none once cleared), and
    nothing else of the form is drawn again, so what was typed stays. `chosen` is what the
    record holds, `['id', 'name']`. A form drawn again after a refusal of it (`form`, its name on its
    page) shows what was sent. Search then opens the source by GET with the whole form. Without `value`,
    each row acts for itself: it is a link, or holds a button of a form, and Enter presses it.

    `picks` is `one` or `many`, `many` a line of pills (<x-pills-field>): it holds no form, no Search and
    no value, and its script hands each pick to the line (the session mh:combobox-pick) and keeps the list
    open. `live` is the id of a part of the page the box stands on: it offers no list, and the script
    draws that part again in place from `source` as a person types, as the results page of the system's
    search does; Search stays. `method` is the plain form's, `get` by default, or `post` with the page's
    forgery secret where the words are to stand in no address even with script off, as on the check-in
    tablet; for a combobox that holds a value, `post` sends its larger form to `source` by POST with script
    off, so no field of that form, a key among them, stands in an address. `float` lays the list over the page under the box, as the header's box does, in place of in
    the flow. `opens` makes Enter with the list closed send the plain form, which opens `source` as a page,
    as the header's box opens the results page; every other combobox asks at once instead, so the words
    stand in no address while the script runs. `keys` is the line under the list that says which keys move and pick. `autofocus` puts the
    focus in the box as the page opens. `large` draws the box and the rows in the kit's
    large size, the name alone, as the check-in tablet does. `operation` is the call the source makes:
    where the person may not make it, the box is drawn disabled and Search by <x-permitted-action>. So
    does `disabled`, and `whyOff`, the sentence that says why, which stands as the hint; the kit's one
    sentence where none is given. `field` is what a refusal of `form` names, whose words stand under the
    box. `id` names its elements, and `testid` the box for the tests (its Search, `testid`Send). Any other
    attribute is written on the form, as a data-mh-target.

        <x-combobox :source="route('admin.people.guardians.find', ['personId' => $person->id])" label="Name or email" :words="$words" operation="listPeople" testid="findPerson">
            @foreach ($kept as $field => $kept)<input type="hidden" name="{{ $field }}" value="{{ $kept }}">@endforeach
        </x-combobox>
--}}
@use('App\Support\Kit\Combobox')
@use('App\Support\Kit\NoPermission')
@use('App\Support\Search\TypedWords')
@props(['source', 'label', 'name' => TypedWords::FIELD, 'placeholder' => null, 'hint' => null, 'hideLabel' => false, 'width' => \App\Enums\FieldWidth::Full, 'words' => '', 'fewest' => TypedWords::FEWEST, 'before' => 'none', 'value' => null, 'chosen' => null, 'picks' => 'one', 'live' => null, 'method' => 'get', 'float' => false, 'keys' => Combobox::KEYS, 'autofocus' => false, 'opens' => false, 'large' => false, 'disabled' => false, 'whyOff' => null, 'operation' => null, 'form' => null, 'field' => null, 'faults' => null, 'id' => null, 'testid' => null, 'redraws' => null, 'redrawAt' => null, 'redrawKey' => null])
@php
    $widthClass = ($width instanceof \App\Enums\FieldWidth ? $width : \App\Enums\FieldWidth::from($width))->className();
    $boxId = $id ?? ($form !== null ? $form.'-' : '').($value ?? $name).'Combobox';
    $faults ??= \App\Support\Admin\FormFaults::fromSession(app(\Illuminate\Contracts\Session\Session::class));
    $mayCall = static fn (string $one): bool => app(\App\Services\Admin\CurrentPerson::class)->mayCallAs($one, []);
    $off = $disabled || $whyOff !== null || ($operation !== null && ! array_any(explode('|', $operation), $mayCall));
    $hintText = $off ? ($whyOff ?? NoPermission::WORDS) : $hint;
    $fault = $form !== null && $field !== null ? $faults->fieldFor($form, $field) : null;
    $redrawn = $value !== null && $form !== null && $faults->form === $form;
    $pickedId = $value === null ? '' : (string) ($redrawn ? old($value, '') : ($chosen['id'] ?? ''));
    $typed = (string) ($redrawn ? old($name, '') : ($value !== null ? ($chosen['name'] ?? '') : $words));
    $describedBy = trim(($hintText !== null ? $boxId.'-hint ' : '').($fault !== null ? $boxId.'-error' : ''));
    $picks = in_array($picks, Combobox::PICKS, true) ? $picks : 'one';
    $before = in_array($before, Combobox::BEFORE, true) ? $before : 'none';
    $several = $picks === 'many';
    $ownForm = $value === null && ! $several;
    $post = $method === 'post';
@endphp
<div @class(['mh-combobox', $widthClass => $widthClass !== null, 'mh-combobox--large' => $large, 'mh-combobox--value' => $value !== null, 'mh-combobox--many' => $several, 'mh-combobox--live' => $live !== null, 'mh-combobox--float' => $float]) id="{{ $boxId }}" data-mh-combobox data-mh-combobox-source="{{ $source }}" data-mh-combobox-fewest="{{ (int) $fewest }}" data-mh-combobox-before="{{ $before }}" data-mh-combobox-picks="{{ $picks }}" @if ($live !== null) data-mh-combobox-live="{{ $live }}" @endif @if ($opens) data-mh-combobox-opens @endif @if ($off) data-mh-combobox-off @endif @if ($value !== null && $redraws !== null && $redrawAt !== null && $redrawKey !== null) data-mh-combobox-redraws="{{ $redraws }}" data-mh-combobox-redraw-at="{{ $redrawAt }}" data-mh-combobox-redraw-key="{{ $redrawKey }}" @endif>
    @if ($ownForm)
        <form method="{{ $post ? 'post' : 'get' }}" action="{{ $source }}" role="search" aria-label="{{ $label }}" {{ $attributes->except(['class']) }}>
        @if ($post)
            @csrf
        @endif
    @else
        <div class="mh-combobox__form">
    @endif
        {{ $slot }}
        <label @class(['form-label', 'visually-hidden' => $hideLabel]) for="{{ $boxId }}-field">{{ $label }}</label>
        <div class="mh-combobox__line">
            <div class="input-icon mh-combobox__box">
                <span class="input-icon-addon"><x-icon name="search" /></span>
                <input type="search" @class(['form-control', 'form-control-lg' => $large, 'is-invalid' => $fault !== null]) id="{{ $boxId }}-field" name="{{ $name }}" value="{{ $typed }}" @if ($live === null) role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="{{ $boxId }}-list" @endif autocomplete="off" maxlength="100" @if ($autofocus) autofocus @endif @if ($placeholder !== null) placeholder="{{ $placeholder }}" @endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif @if ($fault !== null) aria-invalid="true" @endif @disabled($off) data-mh-combobox-field @if ($testid !== null) data-testid="{{ $testid }}" @endif>
                @if ($value !== null)
                    <x-button variant="link" type="button" class="mh-combobox__clear" aria-label="Clear" data-mh-combobox-clear :hidden="$pickedId === '' || $off" :testid="$testid !== null ? $testid.'Clear' : null"><x-icon name="x" /></x-button>
                @endif
            </div>
            @if ($ownForm)
                <x-button :variant="$large ? 'secondary' : 'primary'" class="mh-combobox__send" data-mh-combobox-send :operation="$operation" :when="! $off" :testid="$testid !== null ? $testid.'Send' : null">Search</x-button>
            @elseif (! $several)
                <x-button class="mh-combobox__send" :formaction="$source" :formmethod="$post ? 'post' : 'get'" formnovalidate data-mh-combobox-send :operation="$operation" :when="! $off" :testid="$testid !== null ? $testid.'Send' : null">Search</x-button>
                <input type="hidden" name="{{ $value }}" value="{{ $pickedId }}" data-mh-combobox-value @disabled($off)>
            @endif
        </div>
        @if ($hintText !== null)
            <div class="form-hint" id="{{ $boxId }}-hint">{{ $hintText }}</div>
        @endif
        @if ($fault !== null)
            <div class="invalid-feedback d-block" id="{{ $boxId }}-error">{{ $fault }}</div>
        @endif
    @if ($ownForm)
        </form>
    @else
        </div>
    @endif
    @if ($live === null)
        <div class="visually-hidden" role="status" id="{{ $boxId }}-status" data-mh-combobox-status></div>
        <div class="mh-combobox__popup" data-mh-combobox-popup hidden>
            <div class="mh-combobox__notes" data-mh-combobox-notes></div>
            <div class="mh-combobox__list" id="{{ $boxId }}-list" role="listbox" aria-label="{{ $label }}" data-mh-combobox-list></div>
            <p class="mh-combobox__busy" data-mh-combobox-busy hidden><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Searching</p>
            <p class="form-hint mh-combobox__keys" aria-hidden="true">{{ $keys }}</p>
        </div>
    @endif
</div>
