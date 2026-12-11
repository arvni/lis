<?php

declare(strict_types=1);

namespace App\Domains\Reception\Exceptions;

use Exception;
use Throwable;

/**
 * Thrown when an edit tries to move an acceptance item onto a different test
 * after the item has already started its life in the lab in a way the new
 * test could not carry on from: the item is already reported, or the new
 * test's method runs on a different workflow than the one the item's samples
 * and states belong to.
 */
class AcceptanceItemTestNotChangeableException extends Exception
{
    public function __construct(string $message, int $code = 422, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }

    public static function reported(int|string $acceptanceItemId): self
    {
        return new self("Item #{$acceptanceItemId} has already been reported; its test can no longer be changed.");
    }

    public static function workflowDiffers(int|string $acceptanceItemId): self
    {
        return new self(
            "Item #{$acceptanceItemId} is already under way; it can only be moved to a test whose method uses the same workflow."
        );
    }
}
