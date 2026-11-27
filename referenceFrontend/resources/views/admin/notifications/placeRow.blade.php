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
    $chosen = $row['pluginId'];
@endphp
<div class="row g-2" data-testid="sharedPlace">
    <div class="col-12 col-md-6">
        @if ($transports !== null)
            <x-field :field="$pluginField" :name="'places['.$place.'][pluginId]'" :id="'placePlugin'.$place" label="Chat service" type="select" :error="$refusal?->fields[$pluginField] ?? null">
                <option value="">None</option>
                @foreach ($transports as $transport)
                    <option value="{{ $transport->id }}" @selected($chosen === $transport->id)>{{ $transport->name }}</option>
                @endforeach
                @if ($chosen !== '' && ! in_array($chosen, array_map(static fn (\App\ApiClient\Plugin $transport): string => $transport->id, $transports), true))
                    <option value="{{ $chosen }}" selected>A chat service this page cannot name</option>
                @endif
            </x-field>
        @else
            <x-field :field="$pluginField" :name="'places['.$place.'][pluginId]'" :id="'placePlugin'.$place" label="Chat service" :value="$chosen" hint="The chat plugin's id, from its page under Plugins." autocomplete="off" :error="$refusal?->fields[$pluginField] ?? null" />
        @endif
    </div>
    <div class="col-12 col-md-6">
        <x-field :field="$placeField" :name="'places['.$place.'][place]'" :id="'placeName'.$place" label="Channel" :value="$row['place']" autocomplete="off" :error="$refusal?->fields[$placeField] ?? null" />
    </div>
</div>
