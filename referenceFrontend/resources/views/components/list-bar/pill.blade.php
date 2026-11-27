{{--
    One pill of the list's bar (<x-list-bar>, docs/design.md ADM-1): a <details> element whose summary
    says the filter's label, or its label and what it is set to, and whose menu holds its fields, which
    belong to the bar's form and are sent by Apply. A filter that was added and is set carries "Remove
    filter", a link to the list's address without it. `testid` names it for the tests, `pill-` and its
    field unless given. `tourTarget`, where given, names it as a control of the bar's guided tour
    (App\Support\Admin\Lists\ListBarTour). `secondary` draws its summary as a button of the secondary color in
    place of a pill: the bar's Sort, which stands after Apply. A pill whose field the person is not shown is
    a button drawn disabled in its place, saying its label and the kit's one sentence, with no field; one
    offered only beside another filter not set is drawn so, saying its own words (`reason`) in place of it.
--}}
@props(['pill', 'testid' => null, 'tourTarget' => null, 'secondary' => false])
@if ($pill->disabled)
    @php($why = $pill->reason ?? \App\Support\Kit\NoPermission::WORDS)
    <button type="button" class="mh-pill mh-pill--disabled" disabled title="{{ $why }}" data-testid="{{ $testid ?? 'pill-'.$pill->field }}"@if ($tourTarget !== null) data-mh-tour-target="{{ $tourTarget }}"@endif>{{ $pill->label }}<span class="visually-hidden">, {{ $why }}</span></button>
@else
<details class="mh-bar__menu" data-testid="{{ $testid ?? 'pill-'.$pill->field }}"@if ($tourTarget !== null) data-mh-tour-target="{{ $tourTarget }}"@endif data-mh-pill data-field="{{ $pill->field }}" data-label="{{ $pill->label }}">
    <summary @class(['mh-pill' => ! $secondary, 'mh-pill--set' => $pill->set && ! $secondary, 'btn btn-secondary' => $secondary]) @if ($pill->set) aria-current="true" @endif>{{ $pill->text }}<x-icon name="chevron-down" /></summary>
    <div class="mh-bar__list">
        <x-list-bar.choices :pill="$pill" />
        @if ($pill->remove !== null)
            <x-button variant="link" small :href="$pill->remove" class="text-danger mh-bar__remove" data-mh-bar-remove>Remove filter</x-button>
        @endif
    </div>
</details>
@endif
