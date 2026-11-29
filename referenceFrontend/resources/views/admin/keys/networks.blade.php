{{--
    The field "Allowed networks" of a key's form, for making a key and changing one (docs/design.md
    API-22, SEC-60): a box, Building network, and a box of text with one IP address or range on each
    line. Both left blank, the key is used from any network, and the form says so. `networks` is what the
    form draws (App\Support\Admin\KeyNetworks), `refused` the refusal the last sending brought back, if any,
    and `field` the name the operation gives the ranges, whose faults, each by its place, are drawn under
    the box of text in the server's words. `disabled` draws the field disabled, and `why`, where given, is the
    kit's sentence for a person who may not manage keys, drawn under it; a field disabled with no `why` (a key
    that no longer works, which its page says once) draws no hint.
--}}
@use('App\Support\Admin\KeyNetworks')
@php
    $rangeFaults = KeyNetworks::rangeFaults($refused, $field);
@endphp
<fieldset class="mb-3" aria-describedby="keyNetworksHint{{ $rangeFaults !== [] ? ' keyNetworksError' : '' }}" @disabled($disabled) data-testid="keyNetworks">
    <legend class="form-label">Allowed networks</legend>
    <label class="form-check">
        <input class="form-check-input" type="checkbox" name="{{ KeyNetworks::BUILDING_FIELD }}" value="1" @checked($networks->buildingNetwork) data-testid="keyBuildingNetwork">
        <span class="form-check-label">{{ KeyNetworks::BUILDING }}</span>
    </label>
    <label class="form-label mt-2" for="keyRanges">IP addresses or ranges, one per line</label>
    <textarea @class(['form-control', 'font-monospace', 'is-invalid' => $rangeFaults !== []]) id="keyRanges" name="{{ KeyNetworks::RANGES_FIELD }}" rows="3" spellcheck="false" data-testid="keyRanges">{{ $networks->lines() }}</textarea>
    <div class="form-hint" id="keyNetworksHint">
        @if ($why !== null)
            {{ $why }}
        @elseif (! $disabled)
            Leave both blank for {{ KeyNetworks::ANY }}: the key can then be used from anywhere. Such as 203.0.113.7 or 2001:db8::/32.
        @endif
    </div>
    @if ($rangeFaults !== [])
        <div class="invalid-feedback d-block" id="keyNetworksError" data-testid="keyRangesError">
            @foreach ($rangeFaults as $fault)
                <div>{{ $fault }}</div>
            @endforeach
        </div>
    @endif
</fieldset>
