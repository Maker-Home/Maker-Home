{{--
    The theme's group Components (App\Enums\ThemeGroup::Components), in the reference's own layout
    (<x-layouts.reference>): each of the theme's components in its variants, drawn with the theme's own
    markup (<x-kit.element>). What opens, slides or shows on a press (an accordion, a carousel, a dropdown,
    a modal, an offcanvas, a popover, a tooltip, a toast, tabs, a switch icon, confetti) is driven by the
    theme's own script through its data attributes, which the layout loads; the page has no script of its
    own. Every link leads back to this page, and nothing here sends anything.
--}}
@php
    $picture = static fn (string $color): string => 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="240" height="160"><rect width="240" height="160" fill="'.$color.'"/></svg>');
@endphp
<x-layouts.reference :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.element element="themeAccordion">
        <div class="accordion" id="themeAccordionSample">
            @foreach (['First panel' => 'The first panel is open.', 'Second panel' => 'The second panel opens and closes the first.'] as $title => $text)
                <div class="accordion-item">
                    <h3 class="accordion-header">
                        <button @class(['accordion-button', 'collapsed' => ! $loop->first]) type="button" data-bs-toggle="collapse" data-bs-target="#themeAccordion{{ $loop->iteration }}" aria-expanded="{{ $loop->first ? 'true' : 'false' }}" aria-controls="themeAccordion{{ $loop->iteration }}">{{ $title }}<span class="accordion-button-toggle"><x-icon name="chevron-down" /></span></button>
                    </h3>
                    <div id="themeAccordion{{ $loop->iteration }}" @class(['accordion-collapse', 'collapse', 'show' => $loop->first]) data-bs-parent="#themeAccordionSample">
                        <div class="accordion-body">{{ $text }}</div>
                    </div>
                </div>
            @endforeach
        </div>
    </x-kit.element>

    <x-kit.element element="themeAlert">
        <div class="alert alert-success" role="alert">A sample was saved.</div>
        <div class="alert alert-info" role="alert">A sample is ready.</div>
        <div class="alert alert-warning" role="alert">A sample is due soon.</div>
        <div class="alert alert-danger" role="alert">A sample was refused.</div>
        <div class="alert alert-important alert-info" role="alert">An important alert, filled.</div>
        <div class="alert alert-warning alert-dismissible" role="alert">
            An alert with Close.
            <a class="btn-close" data-bs-dismiss="alert" aria-label="Close" href="#themeAlert"></a>
        </div>
    </x-kit.element>

    <x-kit.element element="themeAvatar">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="avatar avatar-sm">SP</span>
            <span class="avatar">AS</span>
            <span class="avatar avatar-lg">OS</span>
            <span class="avatar avatar-rounded bg-green-lt">GR</span>
            <span class="avatar"><x-icon name="user" /></span>
            <span class="avatar">SP<span class="badge bg-success"></span></span>
        </div>
        <div class="avatar-list avatar-list-stacked">
            <span class="avatar">AB</span>
            <span class="avatar">CD</span>
            <span class="avatar">EF</span>
            <span class="avatar">+3</span>
        </div>
    </x-kit.element>

    <x-kit.element element="themeBadge">
        <div class="badge-list">
            <span class="badge bg-blue text-blue-fg">Blue</span>
            <span class="badge bg-green text-green-fg">Green</span>
            <span class="badge bg-red text-red-fg">Red</span>
            <span class="badge bg-blue-lt">Light</span>
            <span class="badge badge-outline text-blue">Outline</span>
            <span class="badge badge-pill bg-green-lt">Pill</span>
            <span class="badge bg-secondary-lt">12</span>
        </div>
        <div class="d-flex gap-3 align-items-center">
            <span class="badge badge-dot bg-red" aria-hidden="true"></span>
            <span class="position-relative"><x-icon name="inbox" /><span class="badge bg-red badge-notification badge-blink"></span></span>
        </div>
    </x-kit.element>

    <x-kit.element element="themeBreadcrumb">
        <ol class="breadcrumb" aria-label="Sample breadcrumb">
            <li class="breadcrumb-item"><a href="#themeBreadcrumb">Home</a></li>
            <li class="breadcrumb-item"><a href="#themeBreadcrumb">People</a></li>
            <li class="breadcrumb-item active" aria-current="page">Sample Person</li>
        </ol>
        <ol class="breadcrumb breadcrumb-arrows" aria-label="Sample breadcrumb with arrows">
            <li class="breadcrumb-item"><a href="#themeBreadcrumb">Home</a></li>
            <li class="breadcrumb-item active" aria-current="page">Arrows</li>
        </ol>
        <ol class="breadcrumb breadcrumb-dots breadcrumb-muted" aria-label="Sample breadcrumb with dots">
            <li class="breadcrumb-item"><a href="#themeBreadcrumb">Home</a></li>
            <li class="breadcrumb-item active" aria-current="page">Dots, muted</li>
        </ol>
    </x-kit.element>

    <x-kit.element element="themeButton">
        <div class="btn-list">
            <a href="#themeButton" class="btn btn-primary">Primary</a>
            <a href="#themeButton" class="btn">Default</a>
            <a href="#themeButton" class="btn btn-success">Success</a>
            <a href="#themeButton" class="btn btn-danger">Danger</a>
            <a href="#themeButton" class="btn btn-outline-primary">Outline</a>
            <a href="#themeButton" class="btn btn-ghost-primary">Ghost</a>
            <a href="#themeButton" class="btn btn-primary disabled" aria-disabled="true">Disabled</a>
        </div>
        <div class="btn-list">
            <a href="#themeButton" class="btn btn-sm">Small</a>
            <a href="#themeButton" class="btn btn-lg">Large</a>
            <a href="#themeButton" class="btn btn-pill">Pill</a>
            <a href="#themeButton" class="btn btn-icon" aria-label="Search"><x-icon name="search" /></a>
            <a href="#themeButton" class="btn btn-primary btn-loading">Loading</a>
        </div>
        <div class="btn-group" role="group" aria-label="Sample group">
            <button type="button" class="btn">Left</button>
            <button type="button" class="btn">Middle</button>
            <button type="button" class="btn">Right</button>
        </div>
    </x-kit.element>

    <x-kit.element element="themeCard">
        <div class="row row-cards">
            <div class="col-md-6">
                <div class="card">
                    <div class="card-status-top bg-primary"></div>
                    <div class="card-header"><h3 class="card-title">Card title</h3><div class="card-actions"><a href="#themeCard" class="btn btn-sm">Edit</a></div></div>
                    <div class="card-body">A card with a status on top, a header with its actions, and a footer.</div>
                    <div class="card-footer">Footer</div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card card-sm card-stacked">
                    <div class="card-body">A small stacked card.</div>
                </div>
                <a href="#themeCard" class="card card-link mt-3"><span class="card-body d-block">A card that is a link.</span></a>
            </div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeCardGradient">
        <div class="row row-cards">
            @foreach (['card-gradient-primary' => 'Primary', 'card-gradient-ocean' => 'Ocean', 'card-gradient-sun card-gradient-start' => 'Sun, from the start', 'card-gradient-rainbow card-gradient-animated' => 'Rainbow, animated'] as $classes => $title)
                <div class="col-sm-6">
                    <div class="card card-gradient {{ $classes }}"><div class="card-body"><h3 class="card-title">{{ $title }}</h3></div></div>
                </div>
            @endforeach
        </div>
    </x-kit.element>

    <x-kit.element element="themeCarousel">
        <div id="themeCarouselSample" class="carousel slide" data-bs-ride="false">
            <div class="carousel-indicators">
                @foreach (['One', 'Two', 'Three'] as $slide)
                    <button type="button" data-bs-target="#themeCarouselSample" data-bs-slide-to="{{ $loop->index }}" @class(['active' => $loop->first]) @if ($loop->first) aria-current="true" @endif aria-label="Slide {{ $slide }}"></button>
                @endforeach
            </div>
            <div class="carousel-inner">
                @foreach (['blue' => 'One', 'green' => 'Two', 'orange' => 'Three'] as $color => $slide)
                    <div @class(['carousel-item', 'active' => $loop->first])><img class="d-block w-100" src="{{ $picture('#'.['blue' => '5b7fa6', 'green' => '6aa84f', 'orange' => 'c27c0e'][$color]) }}" alt="Slide {{ $slide }}"></div>
                @endforeach
            </div>
            <button class="carousel-control-prev" type="button" data-bs-target="#themeCarouselSample" data-bs-slide="prev"><span class="carousel-control-prev-icon" aria-hidden="true"></span><span class="visually-hidden">Previous</span></button>
            <button class="carousel-control-next" type="button" data-bs-target="#themeCarouselSample" data-bs-slide="next"><span class="carousel-control-next-icon" aria-hidden="true"></span><span class="visually-hidden">Next</span></button>
        </div>
    </x-kit.element>

    <x-kit.element element="themeChat">
        <div class="chat">
            <div class="chat-bubbles">
                <div>
                    <div class="row align-items-end">
                        <div class="col-auto"><span class="avatar">AS</span></div>
                        <div class="col col-lg-6">
                            <div class="chat-bubble">
                                <div class="chat-bubble-title"><div class="row"><div class="col chat-bubble-author">Another Sample</div><div class="col-auto chat-bubble-date">10:24</div></div></div>
                                <div class="chat-bubble-body"><p>Is the laser free tonight?</p></div>
                            </div>
                        </div>
                    </div>
                </div>
                <div>
                    <div class="row align-items-end justify-content-end">
                        <div class="col col-lg-6">
                            <div class="chat-bubble chat-bubble-me">
                                <div class="chat-bubble-title"><div class="row"><div class="col chat-bubble-author">You</div><div class="col-auto chat-bubble-date">10:26</div></div></div>
                                <div class="chat-bubble-body"><p>Yes, from seven.</p></div>
                            </div>
                        </div>
                        <div class="col-auto"><span class="avatar">SP</span></div>
                    </div>
                </div>
            </div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeConfetti">
        <button type="button" class="btn" data-bs-toggle="confetti">Celebrate</button>
    </x-kit.element>

    <x-kit.element element="themeDatagrid">
        <div class="datagrid">
            <div class="datagrid-item"><div class="datagrid-title">Plan</div><div class="datagrid-content">First plan</div></div>
            <div class="datagrid-item"><div class="datagrid-title">Status</div><div class="datagrid-content"><span class="status status-green">Current</span></div></div>
            <div class="datagrid-item"><div class="datagrid-title">Seats</div><div class="datagrid-content">3 of 8 left</div></div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeDivider">
        <div class="hr-text">In the middle</div>
        <div class="hr-text hr-text-start">At the start</div>
        <div class="hr-text hr-text-end">At the end</div>
    </x-kit.element>

    <x-kit.element element="themeDropdown">
        <div class="dropdown">
            <button type="button" class="btn dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">Open the menu</button>
            <div class="dropdown-menu dropdown-menu-arrow">
                <span class="dropdown-header">This record</span>
                <a class="dropdown-item" href="#themeDropdown">Duplicate</a>
                <a class="dropdown-item active" href="#themeDropdown">Chosen</a>
                <a class="dropdown-item disabled" aria-disabled="true">Disabled</a>
                <div class="dropdown-divider"></div>
                <a class="dropdown-item text-danger" href="#themeDropdown">Delete</a>
            </div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeEmpty">
        <div class="empty">
            <div class="empty-icon"><x-icon name="search" /></div>
            <p class="empty-title">No results</p>
            <p class="empty-subtitle text-secondary">Nothing matches the search.</p>
            <div class="empty-action"><a href="#themeEmpty" class="btn btn-primary">Show everything</a></div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeHoverGallery">
        <div class="hover-gallery rounded w-33">
            @foreach (['#5b7fa6' => 'Front', '#6aa84f' => 'Side', '#c27c0e' => 'Back'] as $color => $view)
                <div class="hover-gallery-item"><img src="{{ $picture($color) }}" alt="A sample shelf, {{ strtolower($view) }} view"></div>
            @endforeach
        </div>
    </x-kit.element>

    <x-kit.element element="themeIcon">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <x-icon name="calendar-event" />
            <span class="text-green"><x-icon name="circle-check" /></span>
            <span class="text-red"><x-icon name="alert-triangle" /></span>
            <span>Inline with the text <x-icon name="download" /></span>
        </div>
    </x-kit.element>

    <x-kit.element element="themeIconList">
        <ul class="list-icon">
            <li><x-icon name="circle-check" /> Twenty-four hour access</li>
            <li><x-icon name="circle-check" /> A storage shelf</li>
        </ul>
        <ul class="list-icon list-icon-inline">
            <li><x-icon name="circle-check" /> Inline</li>
            <li><x-icon name="circle-check" /> List</li>
        </ul>
    </x-kit.element>

    <x-kit.element element="themeImageLabel">
        <div class="d-flex flex-wrap gap-3">
            <div class="img-labeled"><img src="{{ $picture('#5b7fa6') }}" class="rounded" width="160" alt="A sample picture"><span class="img-label">New</span></div>
            <div class="img-labeled"><img src="{{ $picture('#6aa84f') }}" class="rounded" width="160" alt="Another sample picture"><span class="img-label img-label-bottom-start">2:30</span></div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeLegend">
        <div class="legend-list">
            <span class="legend"><span class="legend-dot legend-blue"></span>Classes<span class="legend-value">12</span></span>
            <span class="legend"><span class="legend-dot legend-green"></span>Events<span class="legend-value">8</span></span>
            <span class="legend"><span class="legend-dot legend-orange"></span>Private<span class="legend-value">3</span></span>
        </div>
    </x-kit.element>

    <x-kit.element element="themeListGroup">
        <div class="list-group mb-3">
            <a href="#themeListGroup" class="list-group-item list-group-item-action active" aria-current="true">The chosen item</a>
            <a href="#themeListGroup" class="list-group-item list-group-item-action">A second item</a>
            <span class="list-group-item disabled" aria-disabled="true">A disabled item</span>
        </div>
        <div class="card">
            <div class="list-group list-group-flush list-group-hoverable">
                <div class="list-group-item">In a card, flush</div>
                <div class="list-group-item">Hoverable</div>
            </div>
        </div>
        <ul class="list-inline list-inline-dots mb-0">
            <li class="list-inline-item">Inline</li>
            <li class="list-inline-item">With dots</li>
        </ul>
    </x-kit.element>

    <x-kit.element element="themeMention">
        <p class="mb-0">Ask <a href="#themeMention" class="mention"><span class="mention-avatar avatar avatar-xs">SP</span><span class="visually-hidden">@</span>Sample Person</a> about the <span class="mention"><span class="mention-color bg-green"></span>green</span> tags.</p>
    </x-kit.element>

    <x-kit.element element="themeMockupBrowser">
        <div class="mockup-browser">
            <div class="mockup-browser-toolbar">
                <span class="mockup-browser-controls"></span>
                <div class="mockup-browser-url"><span>example.org</span></div>
            </div>
            <div class="mockup-browser-body"><p class="p-4 mb-0">A preview of a page.</p></div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeModal">
        <button type="button" class="btn" data-bs-toggle="modal" data-bs-target="#themeModalSample">Open the modal</button>
        <div class="modal" id="themeModalSample" tabindex="-1" aria-labelledby="themeModalSampleTitle" aria-hidden="true">
            <div class="modal-dialog modal-sm modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-status bg-danger"></div>
                    <div class="modal-header">
                        <h3 class="modal-title" id="themeModalSampleTitle">Delete the sample?</h3>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">The sample is removed for good.</div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">Keep it</button>
                        <button type="button" class="btn btn-danger" data-bs-dismiss="modal">Delete</button>
                    </div>
                </div>
            </div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeNavOverflow">
        <div class="nav-overflow" data-bs-toggle="nav-overflow">
            <ul class="nav nav-pills">
                @foreach (['Home', 'Classes', 'Events', 'Store', 'Membership', 'Documents', 'Payments', 'Security', 'Preferences'] as $link)
                    <li class="nav-item"><a @class(['nav-link', 'active' => $loop->first]) @if ($loop->first) aria-current="page" @endif href="#themeNavOverflow">{{ $link }}</a></li>
                @endforeach
            </ul>
        </div>
    </x-kit.element>

    <x-kit.element element="themeOffcanvas">
        <div class="btn-list">
            <button class="btn" type="button" data-bs-toggle="offcanvas" data-bs-target="#themeOffcanvasEnd" aria-controls="themeOffcanvasEnd">From the end</button>
            <button class="btn" type="button" data-bs-toggle="offcanvas" data-bs-target="#themeOffcanvasBottom" aria-controls="themeOffcanvasBottom">From the bottom</button>
        </div>
        <div class="offcanvas offcanvas-end" tabindex="-1" id="themeOffcanvasEnd" aria-labelledby="themeOffcanvasEndTitle">
            <div class="offcanvas-header">
                <h3 class="offcanvas-title" id="themeOffcanvasEndTitle">Filters</h3>
                <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
            </div>
            <div class="offcanvas-body">A panel from the end of the screen.</div>
        </div>
        <div class="offcanvas offcanvas-bottom" tabindex="-1" id="themeOffcanvasBottom" aria-labelledby="themeOffcanvasBottomTitle">
            <div class="offcanvas-header">
                <h3 class="offcanvas-title" id="themeOffcanvasBottomTitle">Settings</h3>
                <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
            </div>
            <div class="offcanvas-body">A panel from the bottom of the screen.</div>
        </div>
    </x-kit.element>

    <x-kit.element element="themePagination">
        <ul class="pagination">
            <li class="page-item disabled"><a class="page-link" aria-disabled="true">Previous</a></li>
            <li class="page-item active"><a class="page-link" href="#themePagination" aria-current="page">1</a></li>
            <li class="page-item"><a class="page-link" href="#themePagination">2</a></li>
            <li class="page-item"><a class="page-link" href="#themePagination">3</a></li>
            <li class="page-item"><a class="page-link" href="#themePagination">Next</a></li>
        </ul>
        <ul class="pagination pagination-sm pagination-outline">
            <li class="page-item active"><a class="page-link" href="#themePagination" aria-current="page">1</a></li>
            <li class="page-item"><a class="page-link" href="#themePagination">2</a></li>
        </ul>
    </x-kit.element>

    <x-kit.element element="themePlaceholder">
        <div class="placeholder-glow" aria-hidden="true">
            <div class="placeholder col-9"></div>
            <div class="placeholder placeholder-xs col-6"></div>
            <div class="placeholder placeholder-lg col-4"></div>
        </div>
        <div class="placeholder-wave" aria-hidden="true">
            <div class="placeholder col-10"></div>
            <div class="placeholder col-7"></div>
        </div>
    </x-kit.element>

    <x-kit.element element="themePopover">
        <div class="btn-list">
            <button type="button" class="btn" data-bs-toggle="popover" data-bs-placement="top" title="A title" data-bs-content="The popover's body.">Popover on top</button>
            <button type="button" class="btn" data-bs-toggle="popover" data-bs-placement="bottom" data-bs-content="A body alone.">Popover below</button>
        </div>
    </x-kit.element>

    <x-kit.element element="themePricing">
        <div class="pricing">
            <div class="pricing-card">
                <h3 class="pricing-title">First plan</h3>
                <div class="pricing-price"><span class="pricing-price-currency">$</span>30<div class="pricing-price-description"><div>a month</div></div></div>
                <ul class="pricing-features my-4"><li>Daytime access</li><li>Classes at the member price</li></ul>
                <a href="#themePricing" class="btn pricing-btn">Choose</a>
            </div>
            <div class="pricing-card featured">
                <div class="pricing-label"><span class="badge bg-green text-green-fg">Most chosen</span></div>
                <h3 class="pricing-title">Second plan</h3>
                <div class="pricing-price"><span class="pricing-price-currency">$</span>60<div class="pricing-price-description"><div>a month</div></div></div>
                <ul class="pricing-features my-4"><li>Access at any hour</li><li>A storage shelf</li></ul>
                <a href="#themePricing" class="btn btn-primary pricing-btn">Choose</a>
            </div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeProgress">
        <div class="progress mb-2" role="progressbar" aria-label="A quarter" aria-valuenow="25" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar w-25"></div></div>
        <div class="progress progress-sm mb-2" role="progressbar" aria-label="Half, small" aria-valuenow="50" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar bg-green w-50"></div></div>
        <div class="progress mb-2" role="progressbar" aria-label="Three quarters, striped" aria-valuenow="75" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar progress-bar-striped bg-yellow w-75"></div></div>
        <div class="progress mb-2" role="progressbar" aria-label="Loading"><div class="progress-bar progress-bar-indeterminate bg-blue"></div></div>
        <div class="progress progress-separated" aria-label="Stacked parts">
            <div class="progress-bar bg-primary w-25" role="progressbar" aria-label="First part"></div>
            <div class="progress-bar bg-info w-25" role="progressbar" aria-label="Second part"></div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeProgressStep">
        <ol class="progress-steps" aria-label="Sample progress">
            <li class="progress-steps-item"><span class="visually-hidden">Done</span></li>
            <li class="progress-steps-item"><span class="visually-hidden">Done</span></li>
            <li class="progress-steps-item"><span class="visually-hidden">To do</span></li>
        </ol>
    </x-kit.element>

    <x-kit.element element="themeRibbon">
        <div class="row row-cards">
            @foreach (['ribbon' => 'At the end', 'ribbon ribbon-top' => 'On top', 'ribbon ribbon-start bg-green' => 'At the start', 'ribbon ribbon-top ribbon-bookmark bg-orange' => 'A bookmark'] as $classes => $where)
                <div class="col-sm-6">
                    <div class="card"><div class="card-body">{{ $where }}</div><div class="{{ $classes }}">New</div></div>
                </div>
            @endforeach
        </div>
    </x-kit.element>

    <x-kit.element element="themeSegmentedControl">
        <nav class="nav nav-segmented" role="tablist" aria-label="Sample segments">
            <button class="nav-link active" role="tab" data-bs-toggle="tab" aria-selected="true">List</button>
            <button class="nav-link" role="tab" data-bs-toggle="tab" aria-selected="false" tabindex="-1">Month</button>
            <button class="nav-link" disabled role="tab" aria-selected="false" tabindex="-1">Disabled</button>
        </nav>
        <nav class="nav nav-segmented nav-sm" role="tablist" aria-label="Sample small segments">
            <button class="nav-link active" role="tab" data-bs-toggle="tab" aria-selected="true">Small</button>
            <button class="nav-link" role="tab" data-bs-toggle="tab" aria-selected="false" tabindex="-1">Segments</button>
        </nav>
    </x-kit.element>

    <x-kit.element element="themeShape">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="shape shape-sm"><x-icon name="calendar-event" /></span>
            <span class="shape shape-blue"><x-icon name="users" /></span>
            <span class="shape shape-lg shape-green"><x-icon name="circle-check" /></span>
        </div>
    </x-kit.element>

    <x-kit.element element="themeSignal">
        <div class="d-flex gap-3">
            <span class="signal" role="img" aria-label="Level 2 of 3"><span class="signal-bar active"></span><span class="signal-bar active"></span><span class="signal-bar"></span></span>
            <span class="signal signal-green" role="img" aria-label="Level 3 of 3"><span class="signal-bar active"></span><span class="signal-bar active"></span><span class="signal-bar active"></span></span>
            <span class="signal signal-red" role="img" aria-label="Level 1 of 3"><span class="signal-bar active"></span><span class="signal-bar"></span><span class="signal-bar"></span></span>
        </div>
    </x-kit.element>

    <x-kit.element element="themeSparkline">
        <p class="mb-0">Sign-ins this week <span class="sparkline text-primary" role="img" data-bs-toggle="sparkline" data-bs-values="3,4,2,6,5,8,7" aria-label="Sign-ins this week"></span></p>
        <p class="mb-0">Larger <span class="sparkline sparkline-lg text-green" role="img" data-bs-toggle="sparkline" data-bs-values="2,3,5,4,6,7,9" aria-label="A rising sample"></span></p>
    </x-kit.element>

    <x-kit.element element="themeSpinner">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <div class="spinner-border" role="status"><span class="visually-hidden">Loading</span></div>
            <div class="spinner-border spinner-border-sm text-primary" role="status"><span class="visually-hidden">Loading</span></div>
            <div class="spinner-grow text-green" role="status"><span class="visually-hidden">Loading</span></div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeStatus">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="status status-green">Current</span>
            <span class="status status-yellow">Due</span>
            <span class="status status-red">Lapsed</span>
            <span class="status status-green status-lite"><span class="status-dot status-dot-animated"></span>Live</span>
            <span class="status-dot status-blue" aria-hidden="true"></span>
            <span class="status-indicator status-green status-indicator-animated" aria-hidden="true"><span class="status-indicator-circle"></span><span class="status-indicator-circle"></span><span class="status-indicator-circle"></span></span>
        </div>
    </x-kit.element>

    <x-kit.element element="themeStep">
        <div class="steps">
            <a href="#themeStep" class="step-item">Details</a>
            <a href="#themeStep" class="step-item active" aria-current="step">Payment</a>
            <span class="step-item">Done</span>
        </div>
        <div class="steps steps-green steps-counter">
            <span class="step-item">One</span>
            <span class="step-item active" aria-current="step">Two</span>
            <span class="step-item">Three</span>
        </div>
    </x-kit.element>

    <x-kit.element element="themeSwitchIcon">
        <div class="d-flex gap-3">
            <button type="button" class="switch-icon" data-bs-toggle="switch-icon" aria-pressed="false" aria-label="Mark done">
                <span class="switch-icon-a text-secondary"><x-icon name="circle" /></span>
                <span class="switch-icon-b text-green"><x-icon name="circle-check" /></span>
            </button>
            <button type="button" class="switch-icon switch-icon-flip" data-bs-toggle="switch-icon" aria-pressed="false" aria-label="Flip">
                <span class="switch-icon-a text-secondary"><x-icon name="hourglass" /></span>
                <span class="switch-icon-b text-red"><x-icon name="hourglass-off" /></span>
            </button>
        </div>
    </x-kit.element>

    <x-kit.element element="themeTab">
        <div class="card">
            <div class="card-header">
                <ul class="nav nav-tabs card-header-tabs" data-bs-toggle="tabs" role="tablist">
                    <li class="nav-item" role="presentation"><a href="#themeTabFirst" class="nav-link active" data-bs-toggle="tab" aria-selected="true" role="tab">First</a></li>
                    <li class="nav-item" role="presentation"><a href="#themeTabSecond" class="nav-link" data-bs-toggle="tab" aria-selected="false" role="tab" tabindex="-1">Second</a></li>
                </ul>
            </div>
            <div class="card-body">
                <div class="tab-content">
                    <div class="tab-pane active show" id="themeTabFirst" role="tabpanel">The first tab's view.</div>
                    <div class="tab-pane" id="themeTabSecond" role="tabpanel">The second tab's view.</div>
                </div>
            </div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeTable">
        <div class="card">
            <div class="table-responsive">
                <table class="table table-vcenter table-striped table-hover card-table">
                    <thead><tr><th>Name</th><th>Plan</th><th>Status</th></tr></thead>
                    <tbody>
                        <tr><td>Sample Person</td><td>First plan</td><td><span class="badge bg-green-lt">Current</span></td></tr>
                        <tr><td>Another Sample</td><td>Second plan</td><td><span class="badge bg-red-lt">Lapsed</span></td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeTag">
        <div class="tag-list">
            <span class="tag">Woodworking <a href="#themeTag" class="btn-close" aria-label="Remove Woodworking"></a></span>
            <span class="tag"><span class="avatar avatar-xs tag-avatar">SP</span>Sample Person</span>
            <span class="tag">Units <span class="badge tag-badge">4</span></span>
            <label class="tag"><input class="form-check-input tag-check" type="checkbox" aria-label="Choose Sewing">Sewing</label>
        </div>
    </x-kit.element>

    <x-kit.element element="themeTextShimmer">
        <span class="text-shimmer">Working…</span>
    </x-kit.element>

    <x-kit.element element="themeTimeline">
        <ul class="timeline">
            <li class="timeline-event">
                <div class="timeline-event-icon bg-green-lt"><x-icon name="circle-check" /></div>
                <div class="card timeline-event-card"><div class="card-body"><div class="text-secondary float-end">2 hours ago</div><h3 class="h4">Paid</h3><p class="text-secondary mb-0">The invoice was paid in full.</p></div></div>
            </li>
            <li class="timeline-event">
                <div class="timeline-event-icon"><x-icon name="calendar-event" /></div>
                <div class="card timeline-event-card"><div class="card-body"><div class="text-secondary float-end">1 day ago</div><h3 class="h4">Registered</h3><p class="text-secondary mb-0">Registered for a sample class.</p></div></div>
            </li>
        </ul>
    </x-kit.element>

    <x-kit.element element="themeToast">
        <div class="toast show" role="alert" aria-live="assertive" aria-atomic="true">
            <div class="toast-header">
                <strong class="me-auto">Saved</strong>
                <button type="button" class="ms-2 btn-close" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
            <div class="toast-body">The sample was saved.</div>
        </div>
    </x-kit.element>

    <x-kit.element element="themeTooltip">
        <div class="btn-list">
            <button type="button" class="btn" data-bs-toggle="tooltip" data-bs-placement="top" title="A tooltip on top">On top</button>
            <button type="button" class="btn" data-bs-toggle="tooltip" data-bs-placement="bottom" title="A tooltip below">Below</button>
        </div>
    </x-kit.element>

    <x-kit.element element="themeTracking">
        <div class="tracking">
            @foreach (['bg-success', 'bg-success', 'bg-success', 'bg-danger', 'bg-success', 'bg-warning', 'bg-success', 'bg-success'] as $state)
                <div class="tracking-block {{ $state }}" role="img" data-bs-toggle="tooltip" data-bs-placement="top" title="{{ ['bg-success' => 'Up', 'bg-danger' => 'Down', 'bg-warning' => 'Slow'][$state] }}"></div>
            @endforeach
        </div>
        <div class="tracking tracking-squares mt-2">
            @foreach (['bg-success', 'bg-success', 'bg-warning', 'bg-success'] as $state)
                <div class="tracking-block {{ $state }}"></div>
            @endforeach
        </div>
    </x-kit.element>

    <x-kit.element element="themeTrending">
        <div class="d-flex gap-3">
            <span class="text-green d-inline-flex align-items-center lh-1">25% <x-icon name="arrow-up" /></span>
            <span class="text-red d-inline-flex align-items-center lh-1">8% <x-icon name="chevron-down" /></span>
        </div>
    </x-kit.element>
</x-layouts.reference>
