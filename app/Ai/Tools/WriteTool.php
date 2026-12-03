<?php

namespace App\Ai\Tools;

use App\Ai\ActionDraft;
use App\Ai\ActionManager;
use App\Ai\ToolContext;
use App\Models\User;

/**
 * A tool that would create or change records. The model can only *propose*
 * the change: prepare() validates it with the app's own rules and a
 * confirmation card is shown. execute() runs only after the user presses
 * Confirm, and validates everything again first.
 */
abstract class WriteTool extends Tool
{
    /** Validate the proposed change and describe it for the confirmation card. */
    abstract public function prepare(array $args, User $user): ActionDraft;

    /**
     * Make the change with the app's own services.
     *
     * @return array{message: string, subject_type: string, subject_id: int, reference: string, url: string, details?: array}
     */
    abstract public function execute(array $arguments, User $user): array;

    /** Several identical records may be legitimate (samples, trucks); directory entries are unique anyway. */
    public function allowsRepeat(): bool
    {
        return false;
    }

    final public function run(array $args, ToolContext $context): array
    {
        return app(ActionManager::class)->propose($this, $args, $context);
    }
}
