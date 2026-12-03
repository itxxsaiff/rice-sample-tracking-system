<?php

namespace App\Ai\Tools;

use App\Ai\ToolContext;
use App\Models\Buyer;
use App\Models\Loading;
use App\Models\Mill;
use App\Models\Sample;
use App\Models\SampleDispatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/** The complete history of one buyer or one rice mill (supplier): totals and latest records. */
class HistoryTool extends Tool
{
    public function name(): string
    {
        return 'get_history';
    }

    public function description(): string
    {
        return 'Complete history of one buyer or one rice mill (supplier): profile, totals (samples, dispatches, confirmations, '
            .'rejections, quantities, trucks) and the latest records. Optional date range. Get the id from search_directory first.';
    }

    public function parameters(): array
    {
        return self::schema([
            'type' => self::str('buyer or mill', ['buyer', 'mill']),
            'id' => self::int('From search_directory'),
            'date_from' => self::date('Period start (optional)'),
            'date_to' => self::date('Period end (optional)'),
            'limit' => self::limit(),
        ], ['type', 'id']);
    }

    public function run(array $args, ToolContext $context): array
    {
        $from = self::dateArg($args, 'date_from');
        $to = self::dateArg($args, 'date_to');
        $limit = self::rows($args);
        $period = fn (Builder $q, string $column) => $q
            ->when($from, fn ($w) => $w->whereDate($column, '>=', $from))
            ->when($to, fn ($w) => $w->whereDate($column, '<=', $to));

        return ($args['type'] ?? null) === 'mill'
            ? $this->mill(Mill::findOrFail(self::idArg($args, 'id')), $context, $period, $limit)
            : $this->buyer(Buyer::findOrFail(self::idArg($args, 'id')), $context, $period, $limit);
    }

    private function buyer(Buyer $buyer, ToolContext $context, callable $period, int $limit): array
    {
        Gate::forUser($context->user)->authorize('view', $buyer);

        $lines = fn () => $period(SampleDispatch::query()->where('buyer_id', $buyer->id), 'dispatch_date');
        $counts = $lines()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $maund = Describe::maundSql('confirmed_quantity', 'confirmed_quantity_unit');
        $confirmed = $lines()->where('status', 'confirmed')->toBase()
            ->selectRaw("coalesce(sum({$maund}),0) as maund, coalesce(sum(case when rate_unit = 'per_maund' then ({$maund}) * rate else 0 end),0) as value")
            ->first();
        $trucks = Loading::query()->whereIn('sample_dispatch_id', $lines()->select('id'))->toBase()
            ->selectRaw('count(*) as trucks, coalesce(sum('.Describe::maundSql('quantity', 'quantity_unit').'),0) as maund, coalesce(sum(bag_count),0) as bags')
            ->first();

        $recent = $lines()->with(['sample:id,sample_number,mill_id,rice_variety_id', 'sample.mill:id,name,city', 'sample.variety:id,name', 'loadings:id,sample_dispatch_id,quantity,quantity_unit,status'])
            ->latest('dispatch_date')->latest('id')->limit($limit)->get();
        $recent->each->setRelation('buyer', $buyer);

        return [
            'buyer' => array_filter([
                'id' => $buyer->id, 'name' => $buyer->name, 'city' => $buyer->city,
                'contact_person' => $buyer->contact_person, 'phone' => $buyer->phone, 'address' => $buyer->address,
                'since' => $buyer->created_at?->toDateString(), 'url' => self::path('buyers.show', $buyer),
            ]),
            'totals' => [
                'samples_sent' => (int) $counts->sum(),
                'dispatches' => $lines()->distinct()->count('group_uuid'),
                'awaiting_response' => (int) ($counts['pending'] ?? 0),
                'confirmed' => (int) ($counts['confirmed'] ?? 0),
                'rejected' => (int) ($counts['rejected'] ?? 0),
                'completed_orders' => $lines()->where('loading_status', 'completed')->count(),
                'confirmed_quantity_maund' => Describe::round($confirmed->maund),
                'confirmed_value_rs' => Describe::round($confirmed->value),
                'trucks_loaded' => (int) $trucks->trucks,
                'loaded_maund' => Describe::round($trucks->maund),
                'bags' => (int) $trucks->bags,
                'first_dispatch' => $lines()->min('dispatch_date'),
                'last_dispatch' => $lines()->max('dispatch_date'),
            ],
            'latest' => $recent->map(fn ($d) => Describe::dispatch($d))->all(),
        ];
    }

    private function mill(Mill $mill, ToolContext $context, callable $period, int $limit): array
    {
        Gate::forUser($context->user)->authorize('view', $mill);

        $samples = fn () => $period(Sample::query()->where('mill_id', $mill->id), 'collection_date');
        $lines = fn () => SampleDispatch::query()->whereIn('sample_id', $samples()->select('id'));
        $counts = $lines()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $byVariety = $samples()->join('rice_varieties as v', 'v.id', '=', 'samples.rice_variety_id')
            ->toBase()->selectRaw('v.name as variety, count(*) as samples')->groupBy('v.name')->orderByDesc('samples')->limit(10)->get();

        $recent = $samples()->with(['variety:id,name', 'dispatches' => fn ($q) => $q->latest('dispatch_date'), 'dispatches.buyer:id,name'])
            ->latest('collection_date')->latest('id')->limit($limit)->get();
        $recent->each->setRelation('mill', $mill);

        return [
            'mill' => array_filter([
                'id' => $mill->id, 'name' => $mill->name, 'city' => $mill->city,
                'contact_person' => $mill->contact_person, 'phone' => $mill->phone, 'address' => $mill->address,
                'since' => $mill->created_at?->toDateString(), 'url' => self::path('mills.show', $mill),
            ]),
            'totals' => [
                'samples' => $samples()->count(),
                'samples_sent_to_buyers' => $samples()->has('dispatches')->count(),
                'buyer_answers' => [
                    'awaiting_response' => (int) ($counts['pending'] ?? 0),
                    'confirmed' => (int) ($counts['confirmed'] ?? 0),
                    'rejected' => (int) ($counts['rejected'] ?? 0),
                ],
                'confirmed_quantity_maund' => Describe::round($lines()->where('status', 'confirmed')->toBase()
                    ->selectRaw('coalesce(sum('.Describe::maundSql('confirmed_quantity', 'confirmed_quantity_unit').'),0) as m')->value('m')),
                'first_sample' => $samples()->min('collection_date'),
                'last_sample' => $samples()->max('collection_date'),
                'by_variety' => $byVariety->map(fn ($r) => ['variety' => $r->variety, 'samples' => (int) $r->samples])->all(),
            ],
            'latest_samples' => $recent->map(fn (Sample $s) => Describe::sample($s) + [
                'sent_to' => $s->dispatches->take(6)->map(fn ($d) => "{$d->buyer->name} ({$d->stageLabel()})")->all(),
            ])->all(),
        ];
    }
}
