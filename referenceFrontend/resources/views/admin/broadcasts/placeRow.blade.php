{{--
    One row of a broadcast's chat channels (admin.broadcasts.form, drawn by <x-repeater>): the chat service, a
    choice of $transports by name, or its plugin's id typed where they cannot be listed ($transports null),
    and the channel. $place is the row's place, or App\Support\Kit\Repeater::PLACE in the template of an
    empty row; $row its values (`pluginId`, `place`); a fault the refusal names on the row's fields is drawn
    on that field.
--}}
@php
    $pluginField = 'places.'.$place.'.pluginId';
    $placeField = 'places.'.$place.'.place';
    $pluginFault = $faults->fieldFor($form, $pluginField);
    $placeFault = $faults->fieldFor($form, $placeField);
    $chosen = $row['pluginId'];
@endphp
<div class="row g-2" data-testid="broadcastPlace">
    <div class="col-12 col-md-6">
        <label class="form-label" for="broadcastPlacePlugin{{ $place }}">Chat service</label>
        @if ($transports !== null)
            <select @class(['form-select', 'is-invalid' => $pluginFault !== null]) id="broadcastPlacePlugin{{ $place }}" name="places[{{ $place }}][pluginId]" @if ($pluginFault !== null) aria-invalid="true" aria-describedby="broadcastPlacePlugin{{ $place }}Error" @endif>
                <option value="">None</option>
                @foreach ($transports as $transport)
                    <option value="{{ $transport->id }}" @selected($chosen === $transport->id)>{{ $transport->name }}</option>
                @endforeach
                @if ($chosen !== '' && ! in_array($chosen, array_map(static fn (\App\ApiClient\Plugin $transport): string => $transport->id, $transports), true))
                    <option value="{{ $chosen }}" selected>A chat service this page cannot name</option>
                @endif
            </select>
        @else
            <input type="text" @class(['form-control', 'is-invalid' => $pluginFault !== null]) id="broadcastPlacePlugin{{ $place }}" name="places[{{ $place }}][pluginId]" value="{{ $chosen }}" autocomplete="off" aria-describedby="broadcastPlacePlugin{{ $place }}Hint{{ $pluginFault !== null ? ' broadcastPlacePlugin'.$place.'Error' : '' }}" @if ($pluginFault !== null) aria-invalid="true" @endif>
            <div class="form-hint" id="broadcastPlacePlugin{{ $place }}Hint">The chat plugin's id, from its page under Plugins.</div>
        @endif
        @if ($pluginFault !== null)
            <div class="invalid-feedback" id="broadcastPlacePlugin{{ $place }}Error">{{ $pluginFault }}</div>
        @endif
    </div>
    <div class="col-12 col-md-6">
        <label class="form-label" for="broadcastPlaceName{{ $place }}">Channel</label>
        <input type="text" @class(['form-control', 'is-invalid' => $placeFault !== null]) id="broadcastPlaceName{{ $place }}" name="places[{{ $place }}][place]" value="{{ $row['place'] }}" autocomplete="off" @if ($placeFault !== null) aria-invalid="true" aria-describedby="broadcastPlaceName{{ $place }}Error" @endif>
        @if ($placeFault !== null)
            <div class="invalid-feedback" id="broadcastPlaceName{{ $place }}Error">{{ $placeFault }}</div>
        @endif
    </div>
</div>
