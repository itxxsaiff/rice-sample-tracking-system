<?php

namespace App\Ai\Tools;

use App\Ai\ActionDraft;
use App\Ai\FormRequestRunner;
use App\Http\Requests\Buyers\BuyerRequest;
use App\Http\Requests\Mills\MillRequest;
use App\Models\Buyer;
use App\Models\Mill;
use App\Models\User;
use App\Services\DirectoryService;
use Illuminate\Validation\ValidationException;

/** Change the details of an existing buyer or rice mill (phone, contact, address, …). */
class UpdateDirectoryEntryTool extends WriteTool
{
    private const FIELDS = ['name' => 'Name', 'city' => 'City', 'contact_person' => 'Contact person', 'phone' => 'Phone', 'address' => 'Address', 'notes' => 'Notes'];

    public function __construct(private readonly DirectoryService $directory) {}

    public function name(): string
    {
        return 'propose_update_directory_entry';
    }

    public function description(): string
    {
        return 'Propose changing the details of an existing buyer or rice mill (name, city, contact_person, phone, address, notes). '
            .'Give only the fields to change. Shows a confirmation card with old and new values.';
    }

    public function parameters(): array
    {
        return self::schema([
            'type' => self::str('buyer or mill', ['buyer', 'mill']),
            'id' => self::int('From search_directory'),
            'name' => self::str('New name'),
            'city' => self::str('New city'),
            'contact_person' => self::str('New contact person'),
            'phone' => self::str('New phone'),
            'address' => self::str('New address'),
            'notes' => self::str('New notes'),
        ], ['type', 'id']);
    }

    public function prepare(array $args, User $user): ActionDraft
    {
        $record = $this->record($args);
        $changes = collect($args)->only(array_keys(self::FIELDS))->filter(fn ($v) => $v !== null)->map(fn ($v) => is_string($v) ? trim($v) : $v)->all();
        if (! $changes) {
            throw ValidationException::withMessages(['fields' => 'Say which details to change.']);
        }

        $requestClass = $record instanceof Mill ? MillRequest::class : BuyerRequest::class;
        $validated = FormRequestRunner::run($requestClass, array_merge($record->only(array_keys(self::FIELDS)), $changes), $user, [
            $record instanceof Mill ? 'mill' : 'buyer' => $record,
        ])->validated();

        $changed = collect(self::FIELDS)->keys()->filter(fn ($k) => array_key_exists($k, $changes) && (string) ($validated[$k] ?? '') !== (string) ($record->{$k} ?? ''));
        if ($changed->isEmpty()) {
            throw ValidationException::withMessages(['fields' => 'These details are already saved; nothing would change.']);
        }

        $rows = [[$record instanceof Mill ? 'Rice mill' : 'Buyer', $record->label()]];
        foreach ($changed as $key) {
            $rows[] = [self::FIELDS[$key], trim(($record->{$key} ?: '—').' → '.($validated[$key] ?? '—'))];
        }

        return new ActionDraft('Update '.($record instanceof Mill ? 'rice mill' : 'buyer'), [
            'type' => $record instanceof Mill ? 'mill' : 'buyer', 'id' => $record->id,
        ] + $changed->mapWithKeys(fn ($k) => [$k => $validated[$k] ?? null])->all(), $rows);
    }

    public function execute(array $arguments, User $user): array
    {
        $record = $this->record($arguments);
        $data = collect($arguments)->only(array_keys(self::FIELDS))->all();
        $record = $record instanceof Mill ? $this->directory->updateMill($record, $data) : $this->directory->updateBuyer($record, $data);
        $record->recordActivity('updated', 'Updated details of '.$record->label().' (AI assistant)', ['fields' => array_keys($data)]);

        return [
            'message' => 'Details of '.$record->label().' updated.',
            'subject_type' => $record instanceof Mill ? 'mill' : 'buyer', 'subject_id' => $record->id,
            'reference' => $record->label(),
            'url' => self::path($record instanceof Mill ? 'mills.show' : 'buyers.show', $record),
            'details' => ['fields' => array_keys($data)],
        ];
    }

    private function record(array $args): Mill|Buyer
    {
        $id = self::idArg($args, 'id');
        $record = match ($args['type'] ?? null) {
            'mill' => $id ? Mill::find($id) : null,
            'buyer' => $id ? Buyer::find($id) : null,
            default => throw ValidationException::withMessages(['type' => 'type must be buyer or mill.']),
        };

        return $record ?? throw ValidationException::withMessages(['id' => 'No '.$args['type'].' with this id. Use search_directory.']);
    }
}
