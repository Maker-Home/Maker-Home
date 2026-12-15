{{--
    The forms the instructors' Remove sends on a session's page (admin/sessions/instructors.blade.php, EVT-11),
    one for each instructor named, in the order the card draws them ($instructors['removes'], by their place), each drawn here after the session's form,
    since the card stands inside that form and a form holds no other. Each is the part of the page
    #eventInstructorForms with the card, DELETE to admin.sessions.instructors.remove with the session's version
    tag, acting in place and redrawing what the card's Remove redraws (ShowSession::INSTRUCTORS, or
    ShowSession::INSTRUCTORS_AND_PAY where $instructorsRedrawForm says the form draws Instructor pay). Its
    button, in the card's box, and the box's choice of which sessions of a run, send it by their form
    attribute. No form is drawn where the card draws no Remove, or draws it disabled for a person who may not set the
    instructors.
--}}
@use('App\Http\Controllers\Admin\Sessions\SessionInstructorCard')
@use('App\Support\Admin\RecordTags')
<div id="eventInstructorForms" data-mh-part>
    @foreach ($instructors['removes'] as $row => $personId)
        @php($removeAction = route('admin.sessions.instructors.remove', ['sessionId' => $session->id, 'personId' => $personId, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())]))
        @if ($instructorsRedrawForm)
            <form id="{{ SessionInstructorCard::removeFormId($row) }}" method="post" action="{{ $removeAction }}" data-mh-target="eventInstructors eventInstructorForms eventHead eventDetails eventGlanceSummary">
                @csrf
                @method('DELETE')
                <x-record-tag :etag="RecordTags::forForm(request(), SessionInstructorCard::FORM, $session->etag)" />
            </form>
        @else
            <form id="{{ SessionInstructorCard::removeFormId($row) }}" method="post" action="{{ $removeAction }}" data-mh-target="eventInstructors eventInstructorForms eventHead eventGlanceSummary">
                @csrf
                @method('DELETE')
                <x-record-tag :etag="RecordTags::forForm(request(), SessionInstructorCard::FORM, $session->etag)" />
            </form>
        @endif
    @endforeach
</div>
