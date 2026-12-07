<?php

namespace App\Ai\Tools;

use App\Ai\ActionDraft;
use App\Models\Sample;
use App\Models\User;
use App\Services\SampleStockService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Make a sample active or inactive by hand (inactive samples cannot be dispatched). */
class SetSampleActiveTool extends WriteTool
{
    public function __construct(private readonly SampleStockService $stock) {}

    public function name(): string
    {
        return 'propose_set_sample_active';
    }

    public function description(): string
    {
        return 'Propose making a sample inactive (e.g. not selling; it stays in the register but cannot be dispatched) '
            .'or active again. Shows a confirmation card.';
    }

    public function parameters(): array
    {
        return self::schema([
            'sample_number' => self::str('e.g. SMP-0301'),
            'active' => ['type' => 'boolean', 'description' => 'true = make active, false = make inactive'],
        ], ['sample_number', 'active']);
    }

    public function prepare(array $args, User $user): ActionDraft
    {
        $number = Describe::number('sample', $args['sample_number'] ?? null);
        $sample = Sample::with(['mill:id,name,city', 'variety:id,name'])->where('sample_number', $number)->first()
            ?? throw ValidationException::withMessages(['sample_number' => "No sample {$number}."]);
        if (! Gate::forUser($user)->allows('update', $sample)) {
            throw new AuthorizationException;
        }
        if (! is_bool($args['active'] ?? null)) {
            throw ValidationException::withMessages(['active' => 'Say whether to make it active or inactive.']);
        }
        if ($sample->is_active === $args['active']) {
            throw ValidationException::withMessages(['active' => "{$sample->sample_number} is already ".($sample->is_active ? 'active' : 'inactive').'.']);
        }

        return new ActionDraft(($args['active'] ? 'Make active: ' : 'Make inactive: ').$sample->sample_number, [
            'sample_number' => $sample->sample_number, 'active' => $args['active'],
        ], [
            ['Sample', "{$sample->sample_number} · {$sample->variety->name} · {$sample->mill->label()}"],
            ['Change', $args['active'] ? 'Make active (can be dispatched again)' : 'Make inactive (stays in the register, cannot be dispatched)'],
        ]);
    }

    public function execute(array $arguments, User $user): array
    {
        $sample = $this->stock->setActive(Sample::where('sample_number', $arguments['sample_number'])->firstOrFail(), $arguments['active'], $user);

        return [
            'message' => "Sample {$sample->sample_number} is now ".($sample->is_active ? 'active.' : 'inactive. It stays in the register but cannot be dispatched.'),
            'subject_type' => 'sample', 'subject_id' => $sample->id,
            'reference' => $sample->sample_number,
            'url' => self::path('samples.show', $sample),
        ];
    }
}
