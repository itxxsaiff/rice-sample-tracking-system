@extends('pdf.layout')

@section('content')
    <div class="criteria">
        @foreach ($criteria as $label => $value){{ $label }}: <b>{{ $value }}</b>@unless ($loop->last)<span class="sep">|</span>@endunless @endforeach
    </div>

    @include('pdf._summary')

    <h2>{{ $listLabel }} <span class="count">({{ number_format(count($groups)) }} {{ Str::plural('dispatch', count($groups)) }})</span></h2>
    @if ($truncated)
        <p class="note">Showing the latest {{ number_format($shown) }} of {{ number_format($total) }} samples sent. Narrow the filters to print the rest.</p>
    @endif

    @if (empty($groups))
        <div class="empty">No dispatches match these filters.</div>
    @else
        @include('pdf._dispatch_groups')
    @endif
@endsection
