{{--
    Send a new pass, on one registration of the person's page of registrations (portal.registrations.index,
    EVT-33): drawn only where the server says the registration has a working class pass and is not canceled
    ($passKeys holds the key of each such box, its own, by the registration's id), behind an "are you sure"
    box that says the pass they have now stops working. It acts in place, redrawing what is coming up and
    the past and canceled ones (ShowRegistrations::CANCELED). Once the server has taken it the row says the
    new pass is on its way ($passSent); a refusal is drawn under it in the server's words. Nothing of a
    pass is drawn. Given $registrationId, the registration's id.
--}}
@use('App\Http\Controllers\Portal\Registrations\ReissuePass')
@use('App\Support\Admin\IdempotencyKeys')
@if (isset($passKeys[$registrationId]))
    <div class="mt-2" data-testid="newPass">
        @if ($passSent === $registrationId)
            <p class="mb-0" data-testid="newPassSent">{{ ReissuePass::DONE }}</p>
        @else
            <x-confirm-action :id="'newPass'.$registrationId" testid="newPassBox" label="Send a new pass" title="Send a new pass?" confirm="Send" tone="primary" small
                              :action="route('portal.registrations.reissuePass', ['eventRegistrationId' => $registrationId])"
                              :target="\App\Http\Controllers\Portal\Registrations\ShowRegistrations::CANCELED">
                <x-slot:fields>
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $passKeys[$registrationId] }}">
                </x-slot:fields>
                <p class="mb-0">It goes to the address your confirmation went to, and the pass you have now stops working.</p>
            </x-confirm-action>
        @endif
        @if ($faults->refusalFor(ReissuePass::form($registrationId)) !== null)
            <div class="mt-2" data-testid="newPassRefused"><x-refusal :refusal="$faults->refusalFor(ReissuePass::form($registrationId))" /></div>
        @endif
    </div>
@endif
