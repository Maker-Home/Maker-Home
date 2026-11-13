{{--
    An API refusal as a page shows it: the person's sentence, and under it what is wrong with each field
    the refusal names (App\Support\Api\ShownRefusal). The developer's message is never here. Every value
    came from the API, so each is escaped.
--}}
@props(['refusal'])
<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="{{ $refusal->code }}">
    <div class="d-flex">
        <div class="me-2">
            <x-icon name="alert-circle" />
        </div>
        <div>
            <h2 class="alert-title h4">{{ $refusal->message }}</h2>
            @if ($refusal->fields !== [])
                <ul class="mb-0">
                    @foreach ($refusal->fields as $fieldName => $fieldMessage)
                        <li>{{ $fieldMessage }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</div>
