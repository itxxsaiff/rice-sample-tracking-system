<?php

namespace App\Ai\Tools;

use App\Ai\ActionDraft;
use App\Ai\FormRequestRunner;
use App\Http\Requests\Dispatches\StoreDispatchesRequest;
use App\Models\Buyer;
use App\Models\Sample;
use App\Models\User;
use App\Services\DispatchService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Send samples to one buyer (one dispatch), with the same checks as the "Dispatch Samples" form. */
class DispatchSamplesTool extends WriteTool
{
    public function __construct(private readonly DispatchService $dispatches) {}

    public function name(): string
    {
        return 'propose_dispatch_samples';
    }

    public function description(): string
    {
        return 'Propose sending one or more samples to ONE buyer (one dispatch). Needs buyer_id (search_directory), the samples '
            .'(sample numbers like SMP-0301) and dispatch_date (default today). The dispatch number is automatic. '
            .'For several buyers, call it once per buyer. Shows a confirmation card.';
    }

    public function parameters(): array
    {
        return self::schema([
            'buyer_id' => self::int('Buyer id'),
            'sample_numbers' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'e.g. ["SMP-0301","SMP-0302"]'],
            'dispatch_date' => self::date('Date sent (default today)'),
            'notes' => self::str('Notes'),
        ], ['buyer_id', 'sample_numbers']);
    }

    public function prepare(array $args, User $user): ActionDraft
    {
        $numbers = collect((array) ($args['sample_numbers'] ?? []))->map(fn ($n) => Describe::number('sample', $n))->filter()->unique()->values();
        if ($numbers->isEmpty() || $numbers->count() > 50) {
            throw ValidationException::withMessages(['sample_numbers' => 'Give the sample numbers to send (1 to 50).']);
        }

        $samples = Sample::with(['mill:id,name,city', 'variety:id,name'])->whereIn('sample_number', $numbers)->get()->keyBy('sample_number');
        if ($missing = $numbers->diff($samples->keys())->all()) {
            throw ValidationException::withMessages(['sample_numbers' => 'No sample with number '.implode(', ', $missing).'.']);
        }
        $ordered = $numbers->map(fn ($n) => $samples[$n]);

        $group = [
            'sample_ids' => $ordered->pluck('id')->all(),
            'buyer_id' => self::idArg($args, 'buyer_id'),
            'dispatch_date' => self::dateArg($args, 'dispatch_date') ?? now()->toDateString(),
            'notes' => filled($args['notes'] ?? null) ? trim($args['notes']) : null,
        ];
        $request = FormRequestRunner::run(StoreDispatchesRequest::class, ['dispatches' => [$group]], $user);
        $valid = $request->groups()[0];

        $buyer = Buyer::findOrFail($valid['buyer_ids'][0]);
        $rows = [['Buyer', $buyer->label()]];
        foreach ($ordered as $i => $sample) {
            $rows[] = [$ordered->count() > 1 ? 'Sample '.($i + 1) : 'Sample', "{$sample->sample_number} · {$sample->variety->name} · {$sample->mill->label()}"];
        }
        $rows[] = ['Dispatch date', Carbon::parse($valid['dispatch_date'])->format('d M Y')];
        if ($valid['notes']) {
            $rows[] = ['Notes', $valid['notes']];
        }
        $rows[] = ['Dispatch number', 'Given automatically when saved'];

        return new ActionDraft('Dispatch '.$ordered->count().' sample'.($ordered->count() > 1 ? 's' : '').' to '.$buyer->name, [
            'buyer_id' => $buyer->id,
            'sample_numbers' => $numbers->all(),
            'dispatch_date' => $valid['dispatch_date'],
            'notes' => $valid['notes'],
        ], $rows);
    }

    public function execute(array $arguments, User $user): array
    {
        $ids = Sample::whereIn('sample_number', $arguments['sample_numbers'])->pluck('id', 'sample_number');
        $sampleIds = collect($arguments['sample_numbers'])->map(fn ($n) => $ids[$n])->all();

        $lines = DB::transaction(fn () => $this->dispatches->dispatch(
            $sampleIds, [$arguments['buyer_id']], $arguments['dispatch_date'], $arguments['notes'] ?? null, $user,
        ));
        $first = $lines->first();
        $buyer = $first->buyer()->value('name');

        return [
            'message' => "Dispatch {$first->groupLabel()} recorded: ".$lines->count().' sample'.($lines->count() > 1 ? 's' : '')." to {$buyer}"
                .($lines->count() > 1 ? ' ('.$lines->pluck('dispatch_number')->join(', ').')' : '').'.',
            'subject_type' => 'dispatch', 'subject_id' => $first->id,
            'reference' => $first->groupLabel(),
            'url' => self::path('dispatches.show', $first),
            'details' => ['lines' => $lines->pluck('dispatch_number')->all()],
        ];
    }
}
