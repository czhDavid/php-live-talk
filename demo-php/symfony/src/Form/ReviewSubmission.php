<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Data of the moderate-page form. Not readonly on purpose: the Form component writes into it.
 */
final class ReviewSubmission
{
    public const int MAX_LENGTH = 5000;

    public function __construct(
        #[Assert\NotBlank(message: 'Paste a review to moderate.', normalizer: 'trim')]
        #[Assert\Length(max: self::MAX_LENGTH)]
        public ?string $text = null,
    ) {
    }
}
