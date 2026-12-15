{{--
    The line of the card Where it is shown that says what carries a document (CNT-7): "Carried by:" and
    each program and certification of the read's `programs` and `certifications`, in the order it gives them,
    each a link to its admin page; nothing where none carries it.
--}}
@php
    $carriers = [];
    foreach ($document->programs ?? [] as $program) {
        $carriers[] = ['name' => $program->name, 'href' => route('admin.programs.show', ['programId' => $program->id])];
    }
    foreach ($document->certifications ?? [] as $certification) {
        $carriers[] = ['name' => $certification->name, 'href' => route('admin.certifications.show', ['certificationId' => $certification->id])];
    }
@endphp
@if ($carriers !== [])
    <p data-testid="carriedBy">Carried by:
        @foreach ($carriers as $carrier)
            <a href="{{ $carrier['href'] }}">{{ $carrier['name'] }}</a>@if (! $loop->last), @endif
        @endforeach
    </p>
@endif
