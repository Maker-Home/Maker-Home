{{--
    The form that sends a child added to a plan with no email the link to set up their own sign-in
    (App\Http\Controllers\Portal\Membership\ShowSendSetUpLink, MEM-2): the child's email, given once,
    sending $key once to $action under the form's name ($form). It is drawn in the member's layout or the
    admin's ($layout), as the page it was opened from is, and Cancel leads back there ($back). A form's own
    page (<x-modal-page>), which Send again on the child's row of the card of the plan's people opens in a
    modal; its save redraws the card (PlanPeoplePages::PART), and a refusal draws the form again with the
    server's words.
--}}
@use('App\Http\Controllers\Portal\Membership\ShowSendSetUpLink')
@use('App\Support\Admin\IdempotencyKeys')
<x-dynamic-component :component="$layout" :title="ShowSendSetUpLink::TITLE" width="reading">
    <x-modal-page :title="ShowSendSetUpLink::TITLE" id="sendSetUpLink" testid="sendAgainForm" save="Send" :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <x-field :form="$form" :faults="$faults" :field="ShowSendSetUpLink::EMAIL" label="Email" type="email" width="long" hint="A child's email is given once. To change it later, remove them and add them again." autocomplete="off" />
    </x-modal-page>
</x-dynamic-component>
