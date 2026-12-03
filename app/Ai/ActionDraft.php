<?php

namespace App\Ai;

/** A validated change waiting for the user's confirmation. */
final class ActionDraft
{
    /**
     * @param  array  $arguments  the cleaned arguments execute() will receive
     * @param  list<array{0: string, 1: string}>  $rows  label / value lines for the card
     */
    public function __construct(
        public readonly string $title,
        public readonly array $arguments,
        public readonly array $rows,
    ) {}
}
