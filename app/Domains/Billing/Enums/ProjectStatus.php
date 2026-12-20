<?php

declare(strict_types=1);

namespace App\Domains\Billing\Enums;

use Kongulov\Traits\InteractWithEnum;

enum ProjectStatus: string
{
    use InteractWithEnum;

    case OPEN = 'open';
    case CLOSED = 'closed';
    case CANCELLED = 'cancelled';
}
