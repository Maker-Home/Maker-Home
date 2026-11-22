{{--
    One row of a notification's chat channels (admin.notifications.show, drawn by <x-repeater>): the chat
    service, a choice of $transports by name, or its plugin's id typed where they cannot be listed
    ($transports null), and the channel. $place is the row's place, or App\Support\Kit\Repeater::PLACE in
    the template of an empty row; $row its values (`pluginId`, `place`); a fault the refusal names on the
    row's fields ($refusal) is drawn on that field.
--}}
@php
    $pluginField = 'places.'.$place.'.pluginId';
    $placeField = 'places.'.$place.'.place';
    $pluginAtFault = $refusal !== null && $refusal->concerns($pluginField);
    $placeAtFault = $refusal !== null && $refusal->concerns($placeField);
    $chosen = $row['pluginId'];
@endphp
<div class="row g-2" data-testid="sharedPlace">
    <div class="col-12 col-md-6">
        <label class="form-label" for="placePlugin{{ $place }}">Chat service</label>
        @if ($transports !== null)
            <select @class(['form-select', 'is-invalid' => $pluginAtFault]) id="placePlugin{{ $place }}" name="places[{{ $place }}][pluginId]" @if ($pluginAtFault) aria-invalid="true" aria-describedby="placePlugin{{ $place }}Error" @endif>
                <option value="">None</option>
                @foreach ($transports as $transport)
                    <option value="{{ $transport->id }}" @selected($chosen === $transport->id)>{{ $transport->name }}</option>
                @endforeach
                @if ($chosen !== '' && ! in_array($chosen, array_map(static fn (\App\ApiClient\Plugin $transport): string => $transport->id, $transports), true))
                    <option value="{{ $chosen }}" selected>A chat service this page cannot name</option>
                @endif
            </select>
        @else
            <input type="text" @class(['form-control', 'is-invalid' => $pluginAtFault]) id="placePlugin{{ $place }}" name="places[{{ $place }}][pluginId]" value="{{ $chosen }}" autocomplete="off" aria-describedby="placePlugin{{ $place }}Hint{{ $pluginAtFault ? ' placePlugin'.$place.'Error' : '' }}" @if ($pluginAtFault) aria-invalid="true" @endif>
            <div class="form-hint" id="placePlugin{{ $place }}Hint">The chat plugin's id, from its page under Plugins.</div>
        @endif
        @if ($pluginAtFault)
            <div class="invalid-feedback" id="placePlugin{{ $place }}Error">{{ $refusal->fields[$pluginField] }}</div>
        @endif
    </div>
    <div class="col-12 col-md-6">
        <label class="form-label" for="placeName{{ $place }}">Channel</label>
        <input type="text" @class(['form-control', 'is-invalid' => $placeAtFault]) id="placeName{{ $place }}" name="places[{{ $place }}][place]" value="{{ $row['place'] }}" autocomplete="off" @if ($placeAtFault) aria-invalid="true" aria-describedby="placeName{{ $place }}Error" @endif>
        @if ($placeAtFault)
            <div class="invalid-feedback" id="placeName{{ $place }}Error">{{ $refusal->fields[$placeField] }}</div>
        @endif
    </div>
</div>
