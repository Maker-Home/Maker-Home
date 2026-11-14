{{--
    The component page (App\Http\Controllers\Kit\ShowComponents): each part of the kit a MakerHome page
    uses, in the layout of the face $face names, with no style attribute and no script of its own. A
    part added here is one the browser tests then hold to the project's needs (docs/design.md D168).
--}}
<x-dynamic-component :component="'layouts.'.$face" title="Components">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <h1 class="page-title">Components</h1>
                <p class="text-secondary mb-0">The parts of the kit the pages are built from, in the {{ $face }} layout.</p>
            </div>
            <div class="col-auto">
                <nav aria-label="Layouts">
                    <ul class="nav nav-pills">
                        <li class="nav-item"><a @class(['nav-link', 'active' => $face === 'public']) href="{{ route('kit.components') }}" @if ($face === 'public') aria-current="page" @endif>Public</a></li>
                        <li class="nav-item"><a @class(['nav-link', 'active' => $face === 'portal']) href="{{ route('kit.components', ['face' => 'portal']) }}" @if ($face === 'portal') aria-current="page" @endif>Portal</a></li>
                        <li class="nav-item"><a @class(['nav-link', 'active' => $face === 'admin']) href="{{ route('kit.components', ['face' => 'admin']) }}" @if ($face === 'admin') aria-current="page" @endif>Admin</a></li>
                    </ul>
                </nav>
            </div>
        </div>
    </div>

    <div class="row row-cards">
        <div class="col-12">
            <section class="card" aria-labelledby="buttonsTitle" data-testid="buttons">
                <div class="card-header"><h2 class="card-title" id="buttonsTitle">Buttons</h2></div>
                <div class="card-body">
                    <div class="btn-list">
                        <button type="button" class="btn btn-primary">Save</button>
                        <button type="button" class="btn btn-secondary">Cancel</button>
                        <button type="button" class="btn btn-success">Approve</button>
                        <button type="button" class="btn btn-warning">Hold</button>
                        <button type="button" class="btn btn-info">Details</button>
                        <button type="button" class="btn btn-danger">Remove</button>
                        <button type="button" class="btn btn-outline-primary">Outline</button>
                        <button type="button" class="btn btn-primary" disabled>Not now</button>
                    </div>
                </div>
            </section>
        </div>

        <div class="col-12 col-lg-6">
            <section class="card" aria-labelledby="formTitle" data-testid="form">
                <div class="card-header"><h2 class="card-title" id="formTitle">Form fields</h2></div>
                <div class="card-body">
                    <x-refusal :refusal="$refusal" />
                    <form method="post" action="{{ route('signOut') }}" novalidate data-mh-sign-out>
                        @csrf
                        <div class="mb-3">
                            <label class="form-label" for="sampleName">Name</label>
                            <input type="text" class="form-control" id="sampleName" name="name" autocomplete="name" aria-describedby="sampleNameHelp">
                            <div class="form-hint" id="sampleNameHelp">As it should appear on the badge.</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label required" for="sampleEmail">Email</label>
                            <input type="email" @class(['form-control', 'is-invalid' => $refusal->concerns('email')]) id="sampleEmail" name="email" value="someone@example" autocomplete="email" required aria-invalid="true" aria-describedby="sampleEmailError">
                            <div class="invalid-feedback" id="sampleEmailError">{{ $refusal->fields['email'] ?? '' }}</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="samplePlan">Plan</label>
                            <select class="form-select" id="samplePlan" name="plan">
                                <option value="">Choose a plan</option>
                                <option value="first">First plan</option>
                                <option value="second">Second plan</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="sampleNote">Note</label>
                            <textarea class="form-control" id="sampleNote" name="note" rows="3"></textarea>
                        </div>
                        <fieldset class="mb-3">
                            <legend class="form-label">How to be reached</legend>
                            <label class="form-check">
                                <input class="form-check-input" type="radio" name="reach" value="email" checked>
                                <span class="form-check-label">By email</span>
                            </label>
                            <label class="form-check">
                                <input class="form-check-input" type="radio" name="reach" value="text">
                                <span class="form-check-label">By text message</span>
                            </label>
                        </fieldset>
                        <label class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="agree" value="1">
                            <span class="form-check-label">Send me the newsletter</span>
                        </label>
                        <button type="button" class="btn btn-primary">Save</button>
                    </form>
                </div>
            </section>
        </div>

        <div class="col-12 col-lg-6">
            <section class="card" aria-labelledby="alertsTitle" data-testid="alerts">
                <div class="card-header"><h2 class="card-title" id="alertsTitle">Alerts and badges</h2></div>
                <div class="card-body">
                    <div class="alert alert-success" role="status">The membership was saved.</div>
                    <div class="alert alert-info" role="status">The badge is ready to be picked up.</div>
                    <div class="alert alert-warning" role="status">The payment is due in three days.</div>
                    <div class="alert alert-danger" role="alert">The card was declined.</div>
                    <div class="d-flex flex-wrap gap-2">
                        <span class="badge bg-success text-success-fg">Current</span>
                        <span class="badge bg-warning text-warning-fg">Due</span>
                        <span class="badge bg-info text-info-fg">New</span>
                        <span class="badge bg-danger text-danger-fg">Lapsed</span>
                        <span class="badge bg-success-lt">Current</span>
                        <span class="badge bg-warning-lt">Due</span>
                        <span class="badge bg-info-lt">New</span>
                        <span class="badge bg-danger-lt">Lapsed</span>
                    </div>
                </div>
            </section>
        </div>

        <div class="col-12">
            <section class="card" aria-labelledby="tableTitle" data-testid="table">
                <div class="card-header"><h2 class="card-title" id="tableTitle">Table</h2></div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="The rows, which scroll sideways on a narrow screen">
                    <table class="table card-table table-vcenter">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                <th scope="col">Plan</th>
                                <th scope="col">Standing</th>
                                <th scope="col">Paid through</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>Sample Person</td>
                                <td>First plan</td>
                                <td><span class="badge bg-success-lt">Current</span></td>
                                <td>The end of the month</td>
                            </tr>
                            <tr>
                                <td>Another Sample</td>
                                <td>Second plan</td>
                                <td><span class="badge bg-danger-lt">Lapsed</span></td>
                                <td>Last month</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="card-footer">
                    <nav aria-label="Pages of the list">
                        <ul class="pagination m-0 justify-content-end">
                            <li class="page-item disabled"><span class="page-link">Previous</span></li>
                            <li class="page-item"><a class="page-link" href="{{ route('kit.components', $face === 'public' ? [] : ['face' => $face]) }}">Next</a></li>
                        </ul>
                    </nav>
                </div>
            </section>
        </div>

        <div class="col-12">
            <section class="card" aria-labelledby="modalTitle" data-testid="modal">
                <div class="card-header"><h2 class="card-title" id="modalTitle">Modal</h2></div>
                <div class="card-body">
                    <button type="button" class="btn btn-danger" data-bs-toggle="modal" data-bs-target="#sampleModal">Remove the sample</button>
                </div>
            </section>
        </div>
    </div>

    <div class="modal modal-blur fade" id="sampleModal" tabindex="-1" aria-labelledby="sampleModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h3" id="sampleModalTitle">Remove the sample?</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">The sample is removed for good. This shows the exact change before it is made.</div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it</button>
                    <button type="button" class="btn btn-danger" data-bs-dismiss="modal">Remove</button>
                </div>
            </div>
        </div>
    </div>
</x-dynamic-component>
