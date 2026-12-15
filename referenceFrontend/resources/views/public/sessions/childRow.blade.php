{{--
    One child's row on the nonmember's side of a session's panel (public.events.nonmemberSide, drawn by
    <x-repeater>): the child's name and date of birth, each marked where the server's refusal names it.
    Where the session offers several pricing levels, the option the child registers as
    (public.events.levelChoice), sent with the row. $session is the session, where given; $place is the row's place, or App\Support\Kit\Repeater::PLACE in the template of an empty row; what was
    typed comes back from the session (public.events.purchaseField).
--}}
<div data-testid="eventChild">
    @include('public.sessions.purchaseField', ['field' => 'children.'.$place.'.name', 'name' => 'children['.$place.'][name]', 'label' => 'Child\'s name', 'width' => 'long'])
    @include('public.sessions.purchaseField', ['field' => 'children.'.$place.'.dateOfBirth', 'name' => 'children['.$place.'][dateOfBirth]', 'label' => 'Child\'s date of birth', 'type' => 'date', 'width' => 'short'])
    @if (isset($session))
        @include('public.sessions.levelChoice', ['session' => $session, 'people' => [['child'.$place, 'this child', 'children['.$place.'][pricingLevelId]']], 'idPrefix' => 'eventChildLevel'.$place])
    @endif
</div>
