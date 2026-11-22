{{--
    One child's row on the nonmember's side of an event's panel (public.events.nonmemberSide, drawn by
    <x-repeater>): the child's name and date of birth, each marked where the server's refusal names it.
    $place is the row's place, or App\Support\Kit\Repeater::PLACE in the template of an empty row; what was
    typed comes back from the session (public.events.purchaseField).
--}}
<div data-testid="eventChild">
    @include('public.events.purchaseField', ['field' => 'children.'.$place.'.name', 'name' => 'children['.$place.'][name]', 'label' => 'Child\'s name'])
    @include('public.events.purchaseField', ['field' => 'children.'.$place.'.dateOfBirth', 'name' => 'children['.$place.'][dateOfBirth]', 'label' => 'Child\'s date of birth', 'type' => 'date'])
</div>
