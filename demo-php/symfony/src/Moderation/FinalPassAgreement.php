<?php

declare(strict_types=1);

namespace App\Moderation;

enum FinalPassAgreement: string
{
    case Agree = 'agree';
    case Disagree = 'disagree';
}
