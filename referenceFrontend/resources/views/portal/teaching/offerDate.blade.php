{{--
    One date of Offer to teach (portal.teaching.offerToTeach, drawn by <x-repeater>): a date and a time
    the person can teach, the first row required. $place is the row's place, or
    App\Support\Kit\Repeater::PLACE in the template of an empty row; $first the place of the first row
    drawn; what was typed comes back after a refusal or a press of Add or Remove with script off.
--}}
@include('admin.shared.field', ['form' => $form, 'field' => 'starts.'.$place, 'name' => 'starts['.$place.']', 'label' => 'Date', 'type' => 'datetime-local', 'required' => (string) $place === (string) $first])
