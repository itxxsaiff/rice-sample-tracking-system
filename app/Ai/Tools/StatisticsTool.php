<?php

namespace App\Ai\Tools;

use App\Ai\ToolContext;
use App\Models\SampleDispatch;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Counts and totals calculated by the database (never by the model), grouped
 * by buyer, mill, variety, city, day or month.
 */
class StatisticsTool extends Tool
{
    private const METRICS = ['samples_received', 'samples_sent', 'confirmations', 'rejections', 'trucks_loaded', 'orders_completed'];

    private const GROUPS = ['none', 'buyer', 'mill', 'variety', 'city', 'status', 'truck', 'day', 'month'];

    public function name(): string
    {
        return 'get_statistics';
    }

    public function description(): string
    {
        return 'Exact counts and totals from the database for a period, optionally grouped and ranked. Metrics: '
            .'samples_received (samples collected from mills, by collection date); samples_sent (samples dispatched to buyers, by dispatch date); '
            .'confirmations (buyer confirmed = purchase: count, quantity in maund, average rate, value in Rs, by confirmation date); '
            .'rejections; trucks_loaded (trucks, maund, bags, by loading date); orders_completed. '
            .'"Which buyer bought the most" = confirmations (or trucks_loaded) grouped by buyer, sorted by quantity.';
    }

    public function parameters(): array
    {
        return self::schema([
            'metric' => self::str('What to count', self::METRICS),
            'group_by' => self::str('Break down by (default none)', self::GROUPS),
            'date_from' => self::date('Period start'),
            'date_to' => self::date('Period end'),
            'buyer_id' => self::int('Only this buyer'),
            'mill_id' => self::int('Only this mill'),
            'variety_id' => self::int('Only this variety'),
            'city' => self::str('Only mills in this city'),
            'sort_by' => self::str('Rank groups by count or quantity (default count; day/month are in date order)', ['count', 'quantity', 'value']),
            'limit' => self::limit(),
        ], ['metric']);
    }

    public function run(array $args, ToolContext $context): array
    {
        Gate::forUser($context->user)->authorize('viewAny', SampleDispatch::class);

        $metric = $args['metric'] ?? null;
        if (! in_array($metric, self::METRICS, true)) {
            throw ValidationException::withMessages(['metric' => 'Choose one of: '.implode(', ', self::METRICS).'.']);
        }
        $group = in_array($args['group_by'] ?? 'none', self::GROUPS, true) ? ($args['group_by'] ?? 'none') : 'none';
        $from = self::dateArg($args, 'date_from');
        $to = self::dateArg($args, 'date_to');

        [$query, $dateColumn] = $this->base($metric);

        if ($metric === 'samples_received' && in_array($group, ['buyer', 'status', 'truck'], true)) {
            throw ValidationException::withMessages(['group_by' => 'Samples received can be grouped by mill, variety, city, day or month.']);
        }
        if ($group === 'truck' && $metric !== 'trucks_loaded') {
            throw ValidationException::withMessages(['group_by' => 'Group by truck works with trucks_loaded only.']);
        }

        $query
            ->when($from, fn ($q, $d) => $q->whereDate($dateColumn, '>=', $d))
            ->when($to, fn ($q, $d) => $q->whereDate($dateColumn, '<=', $d))
            ->when(self::idArg($args, 'mill_id'), fn ($q, $id) => $q->where('s.mill_id', $id))
            ->when(self::idArg($args, 'variety_id'), fn ($q, $id) => $q->where('s.rice_variety_id', $id))
            ->when(filled($args['city'] ?? null), fn ($q) => $q->where('m.city', 'like', trim($args['city'])))
            ->when(self::idArg($args, 'buyer_id'), function ($q, $id) use ($metric) {
                if ($metric === 'samples_received') {
                    $q->whereExists(fn ($e) => $e->selectRaw('1')->from('sample_dispatches as bd')->whereColumn('bd.sample_id', 's.id')->where('bd.buyer_id', $id));
                } else {
                    $q->where('d.buyer_id', $id);
                }
            });

        $aggregates = $this->aggregates($metric);
        $totals = (array) (clone $query)->selectRaw(implode(', ', $aggregates))->first();

        $result = [
            'metric' => $metric,
            'period' => ['from' => $from ?? 'beginning', 'to' => $to ?? 'today'],
            'totals' => $this->clean($totals),
        ];

        if ($group !== 'none') {
            [$keys, $labels] = $this->grouping($group, $query, $dateColumn);
            $sort = $args['sort_by'] ?? 'count';
            $sortColumn = match (true) {
                $sort === 'quantity' && $this->has($aggregates, 'quantity_maund') => 'quantity_maund',
                $sort === 'value' && $this->has($aggregates, 'value_rs') => 'value_rs',
                default => 'count',
            };

            $grouped = (clone $query)->selectRaw(implode(', ', [...$labels, ...$aggregates]))->groupByRaw(implode(', ', $keys));
            $groupsTotal = DB::query()->fromSub((clone $grouped), 'g')->count();
            in_array($group, ['day', 'month'], true)
                ? $grouped->orderByRaw($keys[0])
                : $grouped->orderByDesc($sortColumn);

            $limit = self::rows($args, in_array($group, ['day', 'month'], true) ? 25 : 10);
            $result['group_by'] = $group;
            $result['groups_total'] = $groupsTotal;
            $result['groups'] = $grouped->limit($limit)->get()->map(fn ($row) => $this->clean((array) $row))->all();
            if ($groupsTotal > $limit) {
                $result['note'] = "Only the top {$limit} of {$groupsTotal} groups are listed.";
            }
        }

        if ($this->has($aggregates, 'quantity_maund')) {
            $result['units'] = 'quantity_maund is converted to maund (1 maund = 40 kg); value_rs = maund × rate per maund.';
        }

        return $result;
    }

    /** @return array{0: Builder, 1: string} */
    private function base(string $metric): array
    {
        if ($metric === 'samples_received') {
            return [DB::table('samples as s')
                ->join('mills as m', 'm.id', '=', 's.mill_id')
                ->join('rice_varieties as v', 'v.id', '=', 's.rice_variety_id'), 's.collection_date'];
        }

        $query = $metric === 'trucks_loaded'
            ? DB::table('loadings as l')->join('sample_dispatches as d', 'd.id', '=', 'l.sample_dispatch_id')
            : DB::table('sample_dispatches as d');

        $query->join('samples as s', 's.id', '=', 'd.sample_id')
            ->join('mills as m', 'm.id', '=', 's.mill_id')
            ->join('rice_varieties as v', 'v.id', '=', 's.rice_variety_id')
            ->join('buyers as b', 'b.id', '=', 'd.buyer_id');

        return match ($metric) {
            'confirmations' => [$query->where('d.status', 'confirmed'), 'd.confirmation_date'],
            'rejections' => [$query->where('d.status', 'rejected'), 'd.rejection_date'],
            'orders_completed' => [$query->where('d.status', 'confirmed')->where('d.loading_status', 'completed'), 'd.loading_completed_at'],
            'trucks_loaded' => [$query, 'l.loading_date'],
            default => [$query, 'd.dispatch_date'],
        };
    }

    /** @return list<string> */
    private function aggregates(string $metric): array
    {
        $confirmedMaund = Describe::maundSql('d.confirmed_quantity', 'd.confirmed_quantity_unit');

        return match ($metric) {
            'samples_received' => ['count(*) as count', 'count(distinct s.mill_id) as mills'],
            'samples_sent' => ['count(*) as count', 'count(distinct d.group_uuid) as dispatches', 'count(distinct d.buyer_id) as buyers'],
            'rejections' => ['count(*) as count', 'count(distinct d.buyer_id) as buyers'],
            'confirmations', 'orders_completed' => [
                'count(*) as count',
                "coalesce(sum({$confirmedMaund}),0) as quantity_maund",
                "avg(case when d.rate_unit = 'per_maund' then d.rate end) as avg_rate_per_maund",
                "coalesce(sum(case when d.rate_unit = 'per_maund' then ({$confirmedMaund}) * d.rate else 0 end),0) as value_rs",
            ],
            'trucks_loaded' => [
                'count(*) as count',
                'coalesce(sum('.Describe::maundSql('l.quantity', 'l.quantity_unit').'),0) as quantity_maund',
                'coalesce(sum(l.bag_count),0) as bags',
                'count(distinct l.sample_dispatch_id) as orders',
            ],
        };
    }

    /** @return array{0: list<string>, 1: list<string>} group-by expressions and their selected labels */
    private function grouping(string $group, Builder $query, string $dateColumn): array
    {
        return match ($group) {
            'buyer' => [['b.id', 'b.name', 'b.city'], ['b.id as buyer_id', 'b.name as buyer', 'b.city as buyer_city']],
            'mill' => [['m.id', 'm.name', 'm.city'], ['m.id as mill_id', 'm.name as mill', 'm.city as mill_city']],
            'variety' => [['v.id', 'v.name'], ['v.id as variety_id', 'v.name as variety']],
            'city' => [['m.city'], ['m.city as city']],
            'status' => [['d.status'], ['d.status as status']],
            'truck' => [['l.truck_number'], ['l.truck_number as truck']],
            'day' => [["date({$dateColumn})"], ["date({$dateColumn}) as day"]],
            'month' => [[Describe::monthSql($query, $dateColumn)], [Describe::monthSql($query, $dateColumn).' as month']],
        };
    }

    private function clean(array $row): array
    {
        return collect($row)->map(fn ($v, $k) => match (true) {
            $v === null => null,
            in_array($k, ['quantity_maund', 'avg_rate_per_maund', 'value_rs'], true) => Describe::round($v),
            in_array($k, ['count', 'mills', 'dispatches', 'buyers', 'bags', 'orders'], true) || str_ends_with($k, '_id') => (int) $v,
            default => $v,
        })->filter(fn ($v) => $v !== null)->all();
    }

    private function has(array $aggregates, string $alias): bool
    {
        return collect($aggregates)->contains(fn ($a) => str_ends_with($a, " as {$alias}"));
    }
}
