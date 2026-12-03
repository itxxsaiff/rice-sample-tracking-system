<?php

namespace App\Ai\Tools;

use App\Ai\ToolContext;
use App\Models\Loading;
use App\Models\SampleDispatch;
use Illuminate\Support\Facades\Gate;

class FindLoadingsTool extends Tool
{
    public function name(): string
    {
        return 'find_truck_loadings';
    }

    public function description(): string
    {
        return 'List trucks loaded for confirmed orders (truck number, date, quantity, bags, driver, buyer), with totals. '
            .'Filter by loading date range, buyer, mill, order (dispatch line id) or truck number.';
    }

    public function parameters(): array
    {
        return self::schema([
            'date_from' => self::date('Loaded on or after'),
            'date_to' => self::date('Loaded on or before'),
            'buyer_id' => self::int('From search_directory'),
            'mill_id' => self::int('From search_directory'),
            'dispatch_id' => self::int('Order = dispatch line id'),
            'truck_number' => self::str('Truck number or part of it'),
            'limit' => self::limit(),
            'offset' => self::int('Skip this many rows (next page)'),
        ]);
    }

    public function run(array $args, ToolContext $context): array
    {
        Gate::forUser($context->user)->authorize('viewAny', SampleDispatch::class);

        $from = self::dateArg($args, 'date_from');
        $to = self::dateArg($args, 'date_to');

        $query = Loading::query()
            ->when($from, fn ($q, $d) => $q->whereDate('loading_date', '>=', $d))
            ->when($to, fn ($q, $d) => $q->whereDate('loading_date', '<=', $d))
            ->when(self::idArg($args, 'dispatch_id'), fn ($q, $id) => $q->where('sample_dispatch_id', $id))
            ->when(self::idArg($args, 'buyer_id'), fn ($q, $id) => $q->whereHas('dispatch', fn ($d) => $d->where('buyer_id', $id)))
            ->when(self::idArg($args, 'mill_id'), fn ($q, $id) => $q->whereHas('dispatch.sample', fn ($s) => $s->where('mill_id', $id)))
            ->when(filled($args['truck_number'] ?? null), fn ($q) => $q->where('truck_number', 'like', '%'.strtoupper(trim($args['truck_number'])).'%'));

        $totals = (clone $query)->toBase()
            ->selectRaw('count(*) as trucks, coalesce(sum(bag_count),0) as bags, coalesce(sum('.Describe::maundSql('quantity', 'quantity_unit').'),0) as maund, count(distinct sample_dispatch_id) as orders')
            ->first();

        $limit = self::rows($args);
        $offset = max(0, (int) ($args['offset'] ?? 0));
        $rows = $query
            ->with(['dispatch:id,dispatch_number,buyer_id,sample_id', 'dispatch.buyer:id,name', 'dispatch.sample:id,sample_number,rice_variety_id', 'dispatch.sample.variety:id,name'])
            ->latest('loading_date')->latest('id')
            ->offset($offset)->limit($limit)->get();

        return [
            'totals' => [
                'trucks' => (int) $totals->trucks,
                'quantity_maund' => Describe::round($totals->maund),
                'bags' => (int) $totals->bags,
                'orders' => (int) $totals->orders,
            ],
            'showing' => $rows->count(),
            'offset' => $offset,
            'trucks' => $rows->map(fn (Loading $l) => Describe::loading($l) + [
                'buyer' => $l->dispatch->buyer->name,
                'order' => $l->dispatch->dispatch_number,
                'sample' => $l->dispatch->sample->sample_number.' · '.$l->dispatch->sample->variety->name,
            ])->all(),
        ];
    }
}
