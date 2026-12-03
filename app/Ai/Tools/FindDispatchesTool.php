<?php

namespace App\Ai\Tools;

use App\Ai\ToolContext;
use App\Enums\DispatchStatus;
use App\Enums\LoadingStatus;
use App\Models\SampleDispatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Samples sent to buyers. Each row is one sample sent to one buyer (DSP-0045/1);
 * samples sent together share the dispatch number (DSP-0045).
 */
class FindDispatchesTool extends Tool
{
    private const STAGES = ['awaiting_response', 'confirmed', 'rejected', 'loading_pending', 'loading_in_progress', 'completed', 'open_orders'];

    public function name(): string
    {
        return 'find_dispatches';
    }

    public function description(): string
    {
        return 'List samples sent to buyers and their answers: awaiting response (pending), confirmed (with quantity in maund, '
            .'rate and loading progress) or rejected. One row = one sample to one buyer; samples sent together share a dispatch '
            .'number (DSP-0045 → lines DSP-0045/1, /2). Use stage=open_orders for confirmed orders still to be loaded.';
    }

    public function parameters(): array
    {
        return self::schema([
            'stage' => self::str('awaiting_response = pending; open_orders = confirmed and not fully loaded', self::STAGES),
            'buyer_id' => self::int('From search_directory'),
            'mill_id' => self::int('From search_directory'),
            'variety_id' => self::int('From search_directory'),
            'sample_number' => self::str('e.g. SMP-0301'),
            'dispatch_number' => self::str('e.g. DSP-0045 (whole dispatch) or DSP-0045/2 (one line)'),
            'date_field' => self::str('Which date the range applies to (default dispatch)', ['dispatch', 'confirmation', 'rejection']),
            'date_from' => self::date('From'),
            'date_to' => self::date('To'),
            'limit' => self::limit(),
            'offset' => self::int('Skip this many rows (next page)'),
        ]);
    }

    public function run(array $args, ToolContext $context): array
    {
        Gate::forUser($context->user)->authorize('viewAny', SampleDispatch::class);

        $dateColumn = match ($args['date_field'] ?? 'dispatch') {
            'confirmation' => 'confirmation_date', 'rejection' => 'rejection_date', default => 'dispatch_date',
        };
        $from = self::dateArg($args, 'date_from');
        $to = self::dateArg($args, 'date_to');
        $stage = in_array($args['stage'] ?? null, self::STAGES, true) ? $args['stage'] : null;

        $query = SampleDispatch::query()
            ->filter(array_filter([
                'buyer_id' => self::idArg($args, 'buyer_id'),
                'mill_id' => self::idArg($args, 'mill_id'),
                'variety_id' => self::idArg($args, 'variety_id'),
            ]))
            ->when($stage, fn (Builder $q, $s) => $this->stage($q, $s))
            ->when(Describe::number('sample', $args['sample_number'] ?? null), fn ($q, $n) => $q->whereHas('sample', fn ($s) => $s->where('sample_number', $n)))
            ->when(Describe::number('dispatch', $args['dispatch_number'] ?? null), fn ($q, $n) => str_contains($n, '/')
                ? $q->where('dispatch_number', $n)
                : $q->where(fn ($w) => $w->where('group_number', $n)->orWhere('dispatch_number', $n)))
            ->when($from, fn ($q, $d) => $q->whereDate($dateColumn, '>=', $d))
            ->when($to, fn ($q, $d) => $q->whereDate($dateColumn, '<=', $d));

        $total = (clone $query)->count();
        $dispatchCount = (clone $query)->distinct()->count('group_uuid');
        $limit = self::rows($args);
        $offset = max(0, (int) ($args['offset'] ?? 0));

        $rows = $query
            ->with(['buyer:id,name', 'sample:id,sample_number,mill_id,rice_variety_id', 'sample.mill:id,name,city', 'sample.variety:id,name', 'loadings:id,sample_dispatch_id,quantity,quantity_unit,status'])
            ->latest($dateColumn)->latest('id')
            ->offset($offset)->limit($limit)->get();

        return [
            'total_lines' => $total,
            'total_dispatches' => $dispatchCount,
            'showing' => $rows->count(),
            'offset' => $offset,
            'lines' => $rows->map(fn (SampleDispatch $d) => Describe::dispatch($d))->all(),
        ];
    }

    private function stage(Builder $query, string $stage): void
    {
        match ($stage) {
            'awaiting_response' => $query->where('status', DispatchStatus::Pending),
            'confirmed' => $query->where('status', DispatchStatus::Confirmed),
            'rejected' => $query->where('status', DispatchStatus::Rejected),
            'loading_pending' => $query->where('status', DispatchStatus::Confirmed)->where('loading_status', LoadingStatus::Pending),
            'loading_in_progress' => $query->where('status', DispatchStatus::Confirmed)->where('loading_status', LoadingStatus::InProgress),
            'completed' => $query->where('status', DispatchStatus::Confirmed)->where('loading_status', LoadingStatus::Completed),
            'open_orders' => $query->where('status', DispatchStatus::Confirmed)->whereIn('loading_status', [LoadingStatus::Pending, LoadingStatus::InProgress]),
        };
    }
}
