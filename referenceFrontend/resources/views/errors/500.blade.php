{{-- Laravel ships its own page for a 500, which it finds before the frontend's 5xx page; this one draws the frontend's. The exception's own text is never shown. --}}
@include('errors.5xx')
