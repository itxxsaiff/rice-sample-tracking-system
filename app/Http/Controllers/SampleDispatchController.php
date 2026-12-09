<?php

namespace App\Http\Controllers;

use App\Enums\DispatchStatus;
use App\Http\Requests\Dispatches\RespondDispatchRequest;
use App\Http\Requests\Dispatches\StoreDispatchesRequest;
use App\Models\Buyer;
use App\Models\Mill;
use App\Models\RiceVariety;
use App\Models\Sample;
use App\Models\SampleDispatch;
use App\Services\DispatchService;
use App\Support\PdfReport;
use App\Support\ReferenceNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class SampleDispatchController extends Controller
{
    public function __construct(private readonly DispatchService $dispatches) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', SampleDispatch::class);

        $filters = $request->only(['q', 'status', 'buyer_id', 'mill_id', 'variety_id', 'from_no', 'to_no']);

        // One entry per dispatch (buyer + the samples sent together), newest first.
        $dispatches = SampleDispatch::query()->filter($filters)
            ->select('group_uuid')->selectRaw('MAX(dispatch_date) as last_date, MAX(id) as last_id')
            ->groupBy('group_uuid')->orderByDesc('last_date')->orderByDesc('last_id')
            ->paginate(15)->withQueryString();
        $lines = SampleDispatch::query()->filter($filters)
            ->with(['buyer:id,name,city', 'sample:id,sample_number,mill_id,rice_variety_id', 'sample.mill:id,name,city', 'sample.variety:id,name'])
            ->whereIn('group_uuid', $dispatches->pluck('group_uuid'))
            ->orderBy('id')->get()->groupBy('group_uuid');
        $dispatches->setCollection($dispatches->getCollection()->map(fn ($row) => $lines->get($row->group_uuid))->filter()->values());

        $counts = SampleDispatch::query()->filter(collect($filters)->except('status')->all())
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('dispatches.index', [
            'dispatches' => $dispatches,
            'filters' => $filters,
            'counts' => $counts,
            'buyers' => Buyer::orderBy('name')->pluck('name', 'id'),
            'varieties' => RiceVariety::orderBy('name')->pluck('name', 'id'),
            'filterMill' => isset($filters['mill_id']) ? Mill::find($filters['mill_id']) : null,
        ]);
    }

    /** The dispatch list with its tab, filters and dates as a PDF (every matching dispatch). */
    public function pdf(Request $request): Response
    {
        $this->authorize('viewAny', SampleDispatch::class);

        $filters = array_filter($request->only(['q', 'status', 'buyer_id', 'mill_id', 'variety_id', 'from_no', 'to_no']), fn ($v) => is_string($v) && $v !== '');
        $query = SampleDispatch::query()->filter($filters);
        $total = $query->count();
        $dispatches = $query
            ->with(['buyer:id,name,city', 'sample:id,sample_number,mill_id,rice_variety_id', 'sample.mill:id,name,city', 'sample.variety:id,name'])
            ->latest('dispatch_date')->latest('id')
            ->limit(PdfReport::MAX_ROWS)->get();
        $list = isset($filters['status']) ? (DispatchStatus::tryFrom($filters['status'])?->label() ?? 'All dispatches') : 'All dispatches';
        // One entry per dispatch (buyer + samples sent together), newest first.
        $groups = $dispatches->groupBy('group_uuid')->map(fn ($lines) => $lines->sortBy('id')->values())->values()->all();

        return PdfReport::download('pdf.dispatches', [
            'listLabel' => $list,
            'groups' => $groups,
            'shown' => $dispatches->count(),
            'total' => $total,
            'truncated' => $total > $dispatches->count(),
            'criteria' => array_filter([
                'List' => $list,
                'Search' => $filters['q'] ?? null,
                'Mill' => isset($filters['mill_id']) ? Mill::find($filters['mill_id'])?->label() : null,
                'Buyer' => isset($filters['buyer_id']) ? Buyer::find($filters['buyer_id'])?->name : null,
                'Variety' => isset($filters['variety_id']) ? RiceVariety::find($filters['variety_id'])?->name : null,
                'Dispatch no.' => ReferenceNumber::rangeLabel('dispatch', ReferenceNumber::parse($filters['from_no'] ?? null), ReferenceNumber::parse($filters['to_no'] ?? null)),
            ]),
            'summary' => ['Dispatches' => number_format(count($groups)), 'Samples sent' => number_format($dispatches->count())]
                + collect(RecordsController::dispatchSummary($dispatches))->except('Records')
                    ->mapWithKeys(fn ($value, $label) => [$label === 'Awaiting response' ? 'Awaiting' : $label => $value])->all(),
        ], 'Dispatch Register', 'dispatches');
    }

    public function create(Request $request): View
    {
        $this->authorize('create', SampleDispatch::class);

        // After a failed save, every dispatch on the form comes back as it was entered.
        $groups = $request->old('dispatches') ?: [[
            'sample_ids' => $request->input('sample_ids', []),
            'buyer_ids' => $request->input('buyer_ids', []),
            'dispatch_date' => now()->toDateString(),
        ]];

        $ids = fn ($values) => collect((array) $values)->filter()->map(fn ($id) => (int) $id)->values();
        $samples = Sample::with(['mill:id,name,city', 'variety:id,name'])
            ->findMany(collect($groups)->flatMap(fn ($g) => $ids($g['sample_ids'] ?? [])))
            ->keyBy('id');

        return view('dispatches.create', [
            'groups' => collect($groups)->map(fn ($g) => [
                'samples' => $ids($g['sample_ids'] ?? [])->map(fn ($id) => $samples->get($id))->filter()->map(fn (Sample $s) => self::sampleOption($s))->values(),
                'buyer_ids' => $ids($g['buyer_id'] ?? $g['buyer_ids'] ?? [])->take(1)->all(),
                'dispatch_date' => $g['dispatch_date'] ?? now()->toDateString(),
                'notes' => $g['notes'] ?? null,
            ])->all(),
            'buyers' => Buyer::orderBy('name')->get(['id', 'name', 'city']),
        ]);
    }

    public function store(StoreDispatchesRequest $request): RedirectResponse
    {
        $created = DB::transaction(fn () => collect($request->groups())->flatMap(fn (array $group) => $this->dispatches->dispatch(
            $group['sample_ids'], $group['buyer_ids'], $group['dispatch_date'], $group['notes'], $request->user(),
        )));

        if ($created->count() === 1) {
            return redirect()->route('dispatches.index', ['status' => 'pending'])
                ->with('success', "Dispatch {$created->first()->dispatch_number} recorded.");
        }

        // e.g. "Dispatch DSP-0045 recorded: 3 samples to K.K Rice Trading."
        $groups = $created->groupBy('group_uuid');
        $message = $groups->count() === 1
            ? 'Dispatch '.$created->first()->groupLabel().' recorded: '.$created->count().' samples to '.$created->first()->buyer()->value('name').'.'
            : $groups->count().' dispatches recorded ('.$groups->map(fn ($lines) => $lines->first()->groupLabel())->join(', ').').';

        return redirect()->route('dispatches.index', ['status' => 'pending'])->with('success', $message);
    }

    public function show(SampleDispatch $dispatch): View
    {
        $this->authorize('view', $dispatch);

        $dispatch->load(['buyer', 'sample.mill', 'sample.variety', 'creator', 'responder', 'activities.user', 'loadings' => fn ($q) => $q->withCount('photos')]);

        // Same sample's other dispatches, to compare buyer responses side by side.
        $siblings = SampleDispatch::with('buyer:id,name,city')
            ->where('sample_id', $dispatch->sample_id)->whereKeyNot($dispatch->id)
            ->latest('dispatch_date')->get();

        // The other samples sent to this buyer in the same dispatch.
        $groupLines = $dispatch->groupLines()->with(['sample:id,sample_number,rice_variety_id', 'sample.variety:id,name'])->get();

        return view('dispatches.show', compact('dispatch', 'siblings', 'groupLines'));
    }

    /** Old "record response" links: open the dispatch with the response popup. */
    public function respondForm(SampleDispatch $dispatch): RedirectResponse
    {
        $this->authorize('respond', $dispatch);

        return redirect()->route('dispatches.show', [$dispatch, 'respond' => 1]);
    }

    public function respond(RespondDispatchRequest $request, SampleDispatch $dispatch): RedirectResponse
    {
        $dispatch = $this->dispatches->respond($dispatch, $request->validated(), $request->user());

        $message = $dispatch->isConfirmed()
            ? "Confirmed by {$dispatch->buyer->name}. The order is now in the Loading section."
            : "Marked as rejected by {$dispatch->buyer->name}.";

        // Back to the page the popup was opened on.
        return redirect()->back(fallback: route('dispatches.show', $dispatch))->with('success', $message);
    }

    public function reopen(Request $request, SampleDispatch $dispatch): RedirectResponse
    {
        $this->authorize('reopen', $dispatch);

        $this->dispatches->reopen($dispatch, $request->user());

        return redirect()->route('dispatches.show', $dispatch)->with('success', 'Response reopened. The dispatch is awaiting the buyer again.');
    }

    public function destroy(SampleDispatch $dispatch): RedirectResponse
    {
        $this->authorize('delete', $dispatch);

        $dispatch->delete();

        return redirect()->route('dispatches.index')->with('success', "Dispatch {$dispatch->dispatch_number} deleted.");
    }

    public static function sampleOption(Sample $sample): array
    {
        return [
            'id' => $sample->id,
            'label' => $sample->sample_number.' · '.$sample->variety->name,
            'sub' => $sample->mill->name.', '.$sample->mill->city.' · '.$sample->collection_date->format('d M Y'),
        ];
    }
}
