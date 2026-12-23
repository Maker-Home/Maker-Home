{{--
    The forms the instructors' Remove sends on a session's page, one for each instructor named, drawn after the
    session's form, since the card stands inside that form and a form holds no other (EVT-11).
    $instructors['removes'] are the forms by the instructors' place, in the order the card draws them;
    $instructorsRedrawForm whether the form draws Instructor pay, when Remove redraws the page's form too. Each
    form is in the part #eventInstructorForms with the card, carries the session's version tag and acts in
    place, redrawing what the card's Remove redraws; its button, in the card's box, and the box's choice of
    which sessions of a run send it by their form attribute. No form is drawn where the card draws no Remove, or
    draws it disabled.
--}}
@use('App\Http\Controllers\Admin\Sessions\SessionInstructorCard')
@use('App\Support\Admin\RecordTags')
<div id="eventInstructorForms" data-mh-part>
    @foreach ($instructors['removes'] as $row => $personId)
        @php($removeAction = route('admin.sessions.instructors.remove', ['sessionId' => $session->id, 'personId' => $personId, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())]))
        @if ($instructorsRedrawForm)
            <form id="{{ SessionInstructorCard::removeFormId($row) }}" method="post" action="{{ $removeAction }}" data-mh-target="eventInstructors eventInstructorForms eventHead eventDetails">
                @csrf
                @method('DELETE')
                <x-record-tag :etag="RecordTags::forForm(request(), SessionInstructorCard::FORM, $session->etag)" />
            </form>
        @else
            <form id="{{ SessionInstructorCard::removeFormId($row) }}" method="post" action="{{ $removeAction }}" data-mh-target="eventInstructors eventInstructorForms eventHead">
                @csrf
                @method('DELETE')
                <x-record-tag :etag="RecordTags::forForm(request(), SessionInstructorCard::FORM, $session->etag)" />
            </form>
        @endif
    @endforeach
</div>
