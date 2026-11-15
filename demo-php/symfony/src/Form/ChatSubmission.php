<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Data of the shopping chat form. Not readonly on purpose: the Form component writes into it.
 */
final class ChatSubmission
{
    public const int MAX_LENGTH = 1000;

    public function __construct(
        #[Assert\NotBlank(message: 'Type a message for the assistant.', normalizer: 'trim')]
        #[Assert\Length(max: self::MAX_LENGTH)]
        public ?string $message = null,
    ) {
    }
}
