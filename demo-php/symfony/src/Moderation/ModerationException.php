<?php

declare(strict_types=1);

namespace App\Moderation;

/**
 * A moderation stage failed (model or transport error, invalid structured output).
 * A review that hits this is never approved.
 */
final class ModerationException extends \RuntimeException
{
}
