<?php

namespace App\Ai\Tools;

use App\Ai\ActionDraft;
use App\Ai\FormRequestRunner;
use App\Http\Requests\Samples\StoreSamplesRequest;
use App\Models\Mill;
use App\Models\RiceVariety;
use App\Models\Sample;
use App\Models\User;
use App\Services\SampleService;
use App\Support\ReferenceNumber;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Record samples received from mills, exactly like the "Add Sample" form (numbers are automatic). */
class AddSamplesTool extends WriteTool
{
    public function __construct(private readonly SampleService $samples) {}

    public function name(): string
    {
        return 'propose_add_samples';
    }

    public function description(): string
    {
        return 'Propose recording one or more samples received from rice mills. Each needs mill_id and variety_id (from search_directory) '
            .'and collection_date (default today; past or future dates are fine). Optional: the quantity the mill is offering '
            .'(e.g. "2000 bags/40" = lot_quantity 2000, lot_unit bag, lot_bag_kg 40); the sample becomes inactive by itself when '
            .'that much has been loaded. The sample number (SMP-…) is given automatically when saved. '
            .'Shows a confirmation card; nothing is saved until the user presses Confirm.';
    }

    public function parameters(): array
    {
        return self::schema([
            'samples' => [
                'type' => 'array',
                'description' => 'One entry per sample (max 20)',
                'items' => self::schema([
                    'mill_id' => self::int('Mill id'),
                    'variety_id' => self::int('Rice variety id'),
                    'collection_date' => self::date('Date collected (default today)'),
                    'notes' => self::str('Notes'),
                    'lot_quantity' => self::num('Optional: quantity the mill is offering, e.g. 2000'),
                    'lot_unit' => self::str('Unit of lot_quantity', array_keys(config('rice.lot_units'))),
                    'lot_bag_kg' => self::num('Bag size in kg when lot_unit = bag, e.g. 40'),
                ], ['mill_id', 'variety_id']),
            ],
            'allow_repeat' => ['type' => 'boolean', 'description' => 'Only true if the user explicitly wants another identical sample to one already recorded in this chat'],
        ], ['samples']);
    }

    public function allowsRepeat(): bool
    {
        return true;
    }

    public function prepare(array $args, User $user): ActionDraft
    {
        $rows = array_values(array_filter((array) ($args['samples'] ?? []), 'is_array'));
        if (! $rows || count($rows) > 20) {
            throw ValidationException::withMessages(['samples' => 'Give between 1 and 20 samples.']);
        }

        $data = array_map(fn (array $r) => array_filter([
            'mill_id' => $r['mill_id'] ?? null,
            'rice_variety_id' => $r['variety_id'] ?? $r['rice_variety_id'] ?? null,
            'collection_date' => self::dateArg($r, 'collection_date') ?? now()->toDateString(),
            'notes' => filled($r['notes'] ?? null) ? trim($r['notes']) : null,
            'lot_quantity' => $r['lot_quantity'] ?? null,
            'lot_unit' => isset($r['lot_quantity']) ? ($r['lot_unit'] ?? 'bag') : null,
            'lot_bag_kg' => isset($r['lot_quantity']) && ($r['lot_unit'] ?? 'bag') === 'bag' ? ($r['lot_bag_kg'] ?? null) : null,
        ], fn ($v) => $v !== null), $rows);

        $validated = FormRequestRunner::run(StoreSamplesRequest::class, ['samples' => $data], $user)->rows();

        $mills = Mill::findMany(array_column($validated, 'mill_id'))->keyBy('id');
        $varieties = RiceVariety::findMany(array_column($validated, 'rice_variety_id'))->keyBy('id');
        $card = [];
        foreach ($validated as $i => $row) {
            $card[] = [count($validated) > 1 ? 'Sample '.($i + 1) : 'Sample', $varieties[$row['rice_variety_id']]->name
                .' · '.$mills[$row['mill_id']]->label()
                .' · '.Carbon::parse($row['collection_date'])->format('d M Y')
                .(filled($row['notes'] ?? null) ? ' · '.$row['notes'] : '')];
            if (filled($row['lot_quantity'] ?? null)) {
                $card[] = ['Offered', (new Sample(collect($row)->only(['lot_quantity', 'lot_unit', 'lot_bag_kg'])->all()))->lotLabel()];
            }
        }
        $card[] = ['Sample number', 'Given automatically when saved (next: '.ReferenceNumber::peek('sample').')'];

        return new ActionDraft(count($validated) > 1 ? 'Add '.count($validated).' samples' : 'Add sample', ['samples' => $validated], $card);
    }

    public function execute(array $arguments, User $user): array
    {
        $samples = new EloquentCollection($this->samples->createMany($arguments['samples'], $user)->all());
        $samples->load(['mill:id,name,city', 'variety:id,name']);
        $first = $samples->first();

        $message = $samples->count() === 1
            ? "Sample {$first->sample_number} saved: {$first->variety->name} from {$first->mill->label()}."
            : $samples->count().' samples saved: '.$samples->map(fn (Sample $s) => "{$s->sample_number} ({$s->variety->name}, {$s->mill->name})")->join('; ').'.';

        return [
            'message' => $message,
            'subject_type' => 'sample', 'subject_id' => $first->id,
            'reference' => $samples->pluck('sample_number')->join(', '),
            'url' => $samples->count() === 1 ? self::path('samples.show', $first) : self::path('samples.index'),
            'details' => ['samples' => $samples->map(fn ($s) => ['id' => $s->id, 'number' => $s->sample_number, 'url' => self::path('samples.show', $s)])->all()],
        ];
    }
}
