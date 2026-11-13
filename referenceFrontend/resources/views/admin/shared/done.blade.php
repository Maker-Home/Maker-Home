{{-- The sentence for an action just done, which the form's answer flashed (App\Support\Admin\FormFaults). --}}
@if ($faults->done !== null)
    <div class="alert alert-success" role="status" data-testid="done">{{ $faults->done }}</div>
@endif
