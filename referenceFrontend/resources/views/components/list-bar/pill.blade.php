{{--
    One pill of the list's bar (<x-list-bar>, docs/design.md ADM-1): the kit's dropdown button
    (<x-dropdown>), whose button says the filter's label, or its label and what it is set to, and whose
    list holds its fields, which belong to the bar's form and are sent by Apply. A filter that was added and is set carries "Remove
    filter", a link to the list's address without it. `testid` names it for the tests, `pill-` and its
    field unless given. `tourTarget`, where given, names it as a control of the bar's guided tour
    (App\Support\Admin\Lists\ListBarTour). `secondary` draws its button as the bar's other buttons are, in
    place of a pill: the bar's Sort, which stands after Apply. A pill whose field the person is not shown is
    a button drawn disabled in its place, saying its label and the kit's one sentence, with no field; one
    offered only beside another filter not set is drawn so, saying its own words (`reason`) in place of it.
--}}
@props(['pill', 'testid' => null, 'tourTarget' => null, 'secondary' => false])
@if ($pill->disabled)
    @php($why = $pill->reason ?? \App\Support\Kit\NoPermission::WORDS)
    <button type="button" class="mh-pill mh-pill--disabled" disabled title="{{ $why }}" data-testid="{{ $testid ?? 'pill-'.$pill->field }}"@if ($tourTarget !== null) data-mh-tour-target="{{ $tourTarget }}"@endif>{{ $pill->label }}<span class="visually-hidden">, {{ $why }}</span></button>
@else
<x-dropdown :label="$pill->text" variant="soft" :class="$secondary ? '' : ($pill->set ? 'mh-pill mh-pill--set' : 'mh-pill')" :current="$pill->set" :testid="$testid ?? 'pill-'.$pill->field" :data-mh-tour-target="$tourTarget" data-mh-pill :data-field="$pill->field" :data-label="$pill->label">
    <x-list-bar.choices :pill="$pill" />
    @if ($pill->remove !== null)
        <x-button variant="link" small :href="$pill->remove" class="text-danger mh-bar__remove" data-mh-bar-remove>Remove filter</x-button>
    @endif
</x-dropdown>
@endif
