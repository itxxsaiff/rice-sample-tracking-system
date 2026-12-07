<?php

namespace App\Ai\Tools;

use App\Ai\ActionDraft;
use App\Ai\FormRequestRunner;
use App\Http\Requests\Loadings\LoadingRequest;
use App\Models\Loading;
use App\Models\SampleDispatch;
use App\Models\User;
use App\Services\LoadingService;
use Illuminate\Support\Carbon;

/** Record a truck loaded for a confirmed order, like the "Record loading" form (photos are added on the truck page). */
class RecordLoadingTool extends WriteTool
{
    use ResolvesDispatchLine;

    public function __construct(private readonly LoadingService $loadings) {}

    public function name(): string
    {
        return 'propose_record_truck_loading';
    }

    public function description(): string
    {
        return 'Propose recording a truck loaded for a confirmed order (dispatch line). Needs truck_number, quantity (maund) and '
            .'loading_date (default today); optional packing_type (default the order\'s), bag_count (worked out automatically), '
            .'driver_name, driver_phone, notes. Photos are added afterwards on the truck page. Shows a confirmation card.';
    }

    public function parameters(): array
    {
        return self::schema([
            'dispatch_id' => self::int('Order = dispatch line id'),
            'dispatch_number' => self::str('Or the line number, e.g. DSP-0045/2'),
            'truck_number' => self::str('e.g. TLE-1234'),
            'quantity' => self::num('Maund loaded on this truck'),
            'loading_date' => self::date('Date loaded (default today)'),
            'packing_type' => self::str('Bag size', array_keys(config('rice.packing_types'))),
            'bag_count' => self::int('Number of bags (leave out to calculate)'),
            'driver_name' => self::str('Driver name'),
            'driver_phone' => self::str('Driver phone'),
            'notes' => self::str('Notes'),
            'allow_repeat' => ['type' => 'boolean', 'description' => 'Only true if the user explicitly wants a second identical truck entry'],
        ], ['truck_number', 'quantity']);
    }

    public function allowsRepeat(): bool
    {
        return true;
    }

    public function prepare(array $args, User $user): ActionDraft
    {
        $dispatch = $this->line($args);
        $data = array_filter([
            'truck_number' => $args['truck_number'] ?? null,
            'quantity' => $args['quantity'] ?? null,
            'loading_date' => self::dateArg($args, 'loading_date') ?? max(now()->toDateString(), (string) $dispatch->confirmation_date?->toDateString()),
            'packing_type' => self::packing($args['packing_type'] ?? null) ?? $dispatch->packing_type,
            'bag_count' => $args['bag_count'] ?? null,
            'driver_name' => $args['driver_name'] ?? null,
            'driver_phone' => $args['driver_phone'] ?? null,
            'notes' => $args['notes'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $validated = FormRequestRunner::run(LoadingRequest::class, $data, $user, ['dispatch' => $dispatch])->fields();
        $dispatch->load(['buyer:id,name', 'sample:id,sample_number,rice_variety_id', 'sample.variety:id,name', 'loadings']);

        $unit = $dispatch->confirmed_quantity_unit ?? config('rice.order_unit');
        $bags = $validated['bag_count'] ?? Loading::bagsFor($validated['quantity'], $unit, $validated['packing_type'] ?? null);
        $loaded = $dispatch->loadedTotals()[$unit] ?? 0;

        $rows = [
            ['Order', "{$dispatch->dispatch_number} · {$dispatch->buyer->name} · {$dispatch->sample->sample_number} {$dispatch->sample->variety->name}"],
            ['Agreed', $dispatch->confirmedQuantityLabel().' (loaded so far: '.SampleDispatch::formatQuantity($loaded, $unit).')'],
            ['Truck', $validated['truck_number']],
            ['Quantity', SampleDispatch::formatQuantity($validated['quantity'], $unit)],
            ['Bags', $bags ? number_format($bags).(filled($validated['packing_type'] ?? null) ? ' × '.$validated['packing_type'] : '') : '—'],
            ['Loading date', Carbon::parse($validated['loading_date'])->format('d M Y')],
        ];
        foreach (['driver_name' => 'Driver', 'driver_phone' => 'Driver phone', 'notes' => 'Notes'] as $key => $label) {
            if (filled($validated[$key] ?? null)) {
                $rows[] = [$label, $validated[$key]];
            }
        }
        if ($loaded + (float) $validated['quantity'] >= (float) $dispatch->confirmed_quantity) {
            $rows[] = ['Note', 'This completes the order (full quantity loaded).'];
        }

        return new ActionDraft("Record truck {$validated['truck_number']} for {$dispatch->dispatch_number}", ['dispatch_id' => $dispatch->id] + $validated, $rows);
    }

    public function execute(array $arguments, User $user): array
    {
        $dispatch = SampleDispatch::findOrFail($arguments['dispatch_id']);
        $loading = $this->loadings->create($dispatch, collect($arguments)->except('dispatch_id')->all(), [], $user, markLoaded: true);

        $dispatch->refresh()->load('loadings');
        $loaded = collect($dispatch->loadedTotals())->map(fn ($q, $u) => SampleDispatch::formatQuantity($q, $u))->join(' + ');
        $message = "Truck {$loading->truck_number} saved ({$loading->loading_number}). "
            .($dispatch->isLoadingCompleted()
                ? "Order {$dispatch->dispatch_number} completed: {$loaded} loaded."
                : "{$loaded} of {$dispatch->confirmedQuantityLabel()} loaded"
                    .(($left = $dispatch->remainingQuantity()) ? ' ('.SampleDispatch::formatQuantity($left, $dispatch->confirmed_quantity_unit).' left).' : '.'))
            .' Truck photos can be added on the truck page.';

        return [
            'message' => $message,
            'subject_type' => 'loading', 'subject_id' => $loading->id,
            'reference' => $loading->loading_number,
            'url' => self::path('loadings.show', $loading),
        ];
    }
}
