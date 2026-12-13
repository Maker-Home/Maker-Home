{{--
    One pill of a line of pills (<x-pills-field>): the fields that send its thing, by the line's shape for
    its type ($pillShapes), its words and its type carried beside them (App\Support\Kit\Pills::NAMES,
    ::TYPES), its type's words where it has one, its name, and its remove mark, a button of the form that
    sends App\Support\Kit\Pills::FIELD with script off, named for the thing ("Remove Laser engraver"). With
    $pillOff the pill sends nothing and has no remove mark; with $pillFixed it is sent and has no remove
    mark. Drawn with App\Support\Kit\Pills::ID for its id
    and no name, it is the line's template, which public/assets/pillsField.js fills in for a thing picked.
--}}
@use('App\Support\Kit\Pills')
<li class="mh-chosen__pill" data-mh-pill="{{ $pillId }}" data-testid="pill">
    @foreach (Pills::fieldsOf($pillShapes, $pillType ?? '', $pillId) as [$pillField, $pillValue])
        <input type="hidden" name="{{ $pillField }}" value="{{ $pillValue }}" @disabled($pillOff)>
    @endforeach
    <input type="hidden" name="{{ Pills::NAMES }}[{{ $pillLine }}][{{ $pillId }}]" value="{{ $pillName }}" data-mh-pill-words @disabled($pillOff)>
    @if ($pillType !== null)
        <input type="hidden" name="{{ Pills::TYPES }}[{{ $pillLine }}][{{ $pillId }}]" value="{{ $pillType }}" @disabled($pillOff)>
        <span class="mh-chosen__type">{{ $pillType }}</span>
    @endif
    <span class="mh-chosen__name" data-mh-pill-name>{{ $pillName }}</span>
    @unless ($pillOff || ($pillFixed ?? false))
        <x-button variant="link" small class="mh-chosen__remove" :name="Pills::FIELD" :value="'remove '.$pillLine.' '.$pillId" formnovalidate data-mh-pill-remove :aria-label="'Remove '.$pillName">&times;</x-button>
    @endunless
</li>
