{{-- Laravel ships its own page for a 429, which it finds before the frontend's 4xx page; this one draws the frontend's. The exception's own text is never shown. --}}
@include('errors.4xx')
