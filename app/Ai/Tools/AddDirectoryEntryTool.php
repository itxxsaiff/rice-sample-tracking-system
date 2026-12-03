<?php

namespace App\Ai\Tools;

use App\Ai\ActionDraft;
use App\Ai\FormRequestRunner;
use App\Http\Requests\Buyers\BuyerRequest;
use App\Http\Requests\Mills\MillRequest;
use App\Http\Requests\Varieties\RiceVarietyRequest;
use App\Models\Buyer;
use App\Models\Mill;
use App\Models\User;
use App\Services\DirectoryService;
use Illuminate\Validation\ValidationException;

/** Add a buyer, a rice mill (supplier) or a rice variety, with the same rules as the "Add" forms. */
class AddDirectoryEntryTool extends WriteTool
{
    private const TYPES = ['buyer' => [BuyerRequest::class, 'buyer'], 'mill' => [MillRequest::class, 'rice mill'], 'variety' => [RiceVarietyRequest::class, 'rice variety']];

    public function __construct(private readonly DirectoryService $directory) {}

    public function name(): string
    {
        return 'propose_add_directory_entry';
    }

    public function description(): string
    {
        return 'Propose adding a new buyer, rice mill (supplier) or rice variety. Required: buyer/mill = name and city; variety = name. '
            .'Optional: contact_person, phone, address, notes (variety: description). Shows a confirmation card; nothing is saved until the user presses Confirm.';
    }

    public function parameters(): array
    {
        return self::schema([
            'type' => self::str('What to add', array_keys(self::TYPES)),
            'name' => self::str('Name'),
            'city' => self::str('City (buyer and mill)'),
            'contact_person' => self::str('Contact person'),
            'phone' => self::str('Phone'),
            'address' => self::str('Address'),
            'notes' => self::str('Notes'),
            'description' => self::str('Variety description'),
        ], ['type', 'name']);
    }

    public function prepare(array $args, User $user): ActionDraft
    {
        $type = $args['type'] ?? null;
        if (! isset(self::TYPES[$type])) {
            throw ValidationException::withMessages(['type' => 'type must be buyer, mill or variety.']);
        }
        [$requestClass, $noun] = self::TYPES[$type];

        $fields = $type === 'variety' ? ['name', 'description'] : ['name', 'city', 'contact_person', 'phone', 'address', 'notes'];
        $data = collect($args)->only($fields)->map(fn ($v) => is_string($v) ? trim($v) : $v)->filter(fn ($v) => $v !== null && $v !== '')->all();
        $validated = FormRequestRunner::run($requestClass, $data, $user)->validated();

        $labels = ['name' => 'Name', 'city' => 'City', 'contact_person' => 'Contact person', 'phone' => 'Phone', 'address' => 'Address', 'notes' => 'Notes', 'description' => 'Description'];
        $rows = collect($labels)->filter(fn ($l, $k) => filled($validated[$k] ?? null))->map(fn ($l, $k) => [$l, (string) $validated[$k]])->values()->all();

        return new ActionDraft('Add '.$noun, ['type' => $type] + collect($validated)->only($fields)->all(), $rows);
    }

    /** Names already in the directory that look like this one (to avoid near-duplicates). */
    public function similar(array $arguments): array
    {
        $model = match ($arguments['type'] ?? null) {
            'buyer' => Buyer::class, 'mill' => Mill::class, default => null,
        };
        $word = collect(preg_split('/\s+/', (string) ($arguments['name'] ?? '')))->first(fn ($w) => mb_strlen($w) >= 3);
        if (! $model || ! $word) {
            return [];
        }

        return $model::query()->where('name', 'like', "%{$word}%")->orderBy('name')->limit(5)->get(['id', 'name', 'city'])
            ->map(fn ($r) => "{$r->name}, {$r->city} (id {$r->id})")->all();
    }

    public function execute(array $arguments, User $user): array
    {
        $type = $arguments['type'];
        $data = collect($arguments)->except('type')->all();

        return match ($type) {
            'buyer' => $this->result($this->directory->createBuyer($data, $user), 'buyer', 'buyers.show', 'Buyer'),
            'mill' => $this->result($this->directory->createMill($data, $user), 'mill', 'mills.show', 'Rice mill'),
            'variety' => (function () use ($data) {
                $variety = $this->directory->createVariety($data);

                return [
                    'message' => "Rice variety {$variety->name} added.",
                    'subject_type' => 'variety', 'subject_id' => $variety->id,
                    'reference' => $variety->name, 'url' => self::path('varieties.index'),
                ];
            })(),
        };
    }

    private function result(Mill|Buyer $record, string $type, string $route, string $noun): array
    {
        return [
            'message' => "{$noun} {$record->name} ({$record->city}) added.",
            'subject_type' => $type, 'subject_id' => $record->id,
            'reference' => $record->label(), 'url' => self::path($route, $record),
        ];
    }
}
