<?php

namespace App\Ai\Tools;

use App\Ai\ToolContext;
use App\Models\Sample;
use Illuminate\Support\Facades\Gate;

class FindSamplesTool extends Tool
{
    public function name(): string
    {
        return 'find_samples';
    }

    public function description(): string
    {
        return 'List samples received from rice mills, with the buyers each was sent to. Filter by mill, variety, city, '
            .'collection date range, sample number range, or whether it was sent. Returns the total count too.';
    }

    public function parameters(): array
    {
        return self::schema([
            'sample_number' => self::str('One sample, e.g. SMP-0301 or 301'),
            'from_number' => self::str('Sample number range start'),
            'to_number' => self::str('Sample number range end'),
            'mill_id' => self::int('From search_directory'),
            'variety_id' => self::int('From search_directory'),
            'city' => self::str('Mill city'),
            'date_from' => self::date('Collected on or after'),
            'date_to' => self::date('Collected on or before'),
            'sent' => self::str('Only samples already sent (yes) or not yet sent (no)', ['yes', 'no']),
            'active' => self::str('Only active (yes) or inactive (no) samples. Inactive samples cannot be dispatched.', ['yes', 'no']),
            'text' => self::str('Free text: sample number, notes, mill or variety name'),
            'limit' => self::limit(),
            'offset' => self::int('Skip this many rows (next page)'),
        ]);
    }

    public function run(array $args, ToolContext $context): array
    {
        Gate::forUser($context->user)->authorize('viewAny', Sample::class);

        $filters = array_filter([
            'q' => $args['text'] ?? null,
            'mill_id' => self::idArg($args, 'mill_id'),
            'variety_id' => self::idArg($args, 'variety_id'),
            'city' => $args['city'] ?? null,
            'from' => self::dateArg($args, 'date_from'),
            'to' => self::dateArg($args, 'date_to'),
            'from_no' => $args['from_number'] ?? null,
            'to_no' => $args['to_number'] ?? null,
            'sent' => in_array($args['sent'] ?? null, ['yes', 'no'], true) ? $args['sent'] : null,
            'active' => in_array($args['active'] ?? null, ['yes', 'no'], true) ? $args['active'] : null,
        ], fn ($v) => $v !== null && $v !== '');

        $query = Sample::query()->filter($filters)
            ->when(Describe::number('sample', $args['sample_number'] ?? null), fn ($q, $n) => $q->where('sample_number', $n));

        $total = (clone $query)->count();
        $limit = self::rows($args);
        $offset = max(0, (int) ($args['offset'] ?? 0));

        $samples = $query
            ->with(['mill:id,name,city', 'variety:id,name', 'dispatches' => fn ($q) => $q->latest('dispatch_date')->latest('id'), 'dispatches.buyer:id,name'])
            ->latest('collection_date')->latest('id')
            ->offset($offset)->limit($limit)->get();

        return [
            'total' => $total,
            'showing' => $samples->count(),
            'offset' => $offset,
            'samples' => $samples->map(fn (Sample $s) => Describe::sample($s) + [
                'sent_to' => $s->dispatches->take(6)->map(fn ($d) => "{$d->buyer->name} ({$d->dispatch_number}, {$d->stageLabel()})")->all(),
            ])->all(),
        ];
    }
}
