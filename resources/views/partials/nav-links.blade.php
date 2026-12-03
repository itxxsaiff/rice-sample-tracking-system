{{--
    Main menu (sidebar and the phone menu drawer). Sections open and close with
    the arrow; the section of the current page is always open, the others
    remember how they were left (resources/js/modules/ui.js → initNavSections).
--}}
@php
    $user = auth()->user();
    $navId ??= 'nav';
    $status = request()->routeIs('dispatches.index') ? request('status') : null;
    $isDispatchList = fn (?string $s) => fn () => request()->routeIs('dispatches.index') && $status === $s;
    $sections = [
        'samples' => ['Sample Management', [
            ['samples.index', [], 'Sample Register', 'basket', fn () => request()->routeIs('samples.*')],
            ['dispatches.index', [], 'Sample Dispatches', 'send', fn () => request()->routeIs('dispatches.*') && ! in_array($status, ['pending', 'confirmed', 'rejected'], true)],
            ['dispatches.index', ['status' => 'pending'], 'Pending Samples', 'hourglass-split', $isDispatchList('pending')],
            ['dispatches.index', ['status' => 'confirmed'], 'Confirmed Samples', 'check-circle', $isDispatchList('confirmed')],
            ['dispatches.index', ['status' => 'rejected'], 'Rejected Samples', 'x-circle', $isDispatchList('rejected')],
            ['loading.index', [], 'Loading Schedule', 'truck', fn () => request()->routeIs('loading.*', 'loadings.*')],
            ['records.index', [], 'Sample History', 'clock-history', fn () => request()->routeIs('records.*')],
        ]],
        'directory' => ['Directory', [
            ['mills.index', [], 'Rice Mills', 'buildings', fn () => request()->routeIs('mills.*')],
            ['buyers.index', [], 'Buyers', 'people', fn () => request()->routeIs('buyers.*')],
            ['varieties.index', [], 'Rice Varieties', 'tags', fn () => request()->routeIs('varieties.*')],
        ]],
        'settings' => ['Settings', [
            ['users.index', [], 'Manage Users', 'person-gear', fn () => request()->routeIs('users.*'), 'admin'],
            ['profile.edit', [], 'My Account', 'person-circle', fn () => request()->routeIs('profile.*')],
        ]],
    ];
@endphp
<a href="{{ route('dashboard') }}" @class(['sidebar-link', 'active' => request()->routeIs('dashboard')])><i class="bi bi-grid-1x2"></i><span>Dashboard</span></a>
@if (Route::has('assistant.index') && $user?->can('use-ai-assistant'))
    <a href="{{ route('assistant.index') }}" @class(['sidebar-link', 'active' => request()->routeIs('assistant.*')])><i class="bi bi-stars"></i><span>AI Assistant</span></a>
@endif
@foreach ($sections as $key => [$heading, $links])
    @php
        $links = array_filter($links, fn ($l) => Route::has($l[0]) && (($l[5] ?? null) !== 'admin' || $user?->isAdmin()));
        $open = collect($links)->contains(fn ($l) => $l[4]());
        $id = "{$navId}-{$key}";
    @endphp
    @if ($links)
        <button type="button" @class(['sidebar-heading sidebar-toggle', 'collapsed' => ! $open]) data-bs-toggle="collapse" data-bs-target="#{{ $id }}"
                aria-expanded="{{ $open ? 'true' : 'false' }}" aria-controls="{{ $id }}" data-nav-section="{{ $key }}" @if ($open) data-nav-current @endif>
            <span>{{ $heading }}</span><i class="bi bi-chevron-down"></i>
        </button>
        <div @class(['collapse', 'show' => $open]) id="{{ $id }}" data-nav-section="{{ $key }}">
            @foreach ($links as [$route, $params, $label, $icon, $active])
                <a href="{{ route($route, $params) }}" @class(['sidebar-link', 'active' => $active()])>
                    <i class="bi bi-{{ $icon }}"></i><span>{{ $label }}</span>
                </a>
            @endforeach
        </div>
    @endif
@endforeach
