<?php

declare(strict_types=1);

namespace App\Domains\Reception\Exceptions;

use DomainException;

class AcceptanceReferrerLockedByProjectException extends DomainException
{
    public function __construct()
    {
        parent::__construct('The referrer cannot be changed while the acceptance is in a project. Take it out of the project first.');
    }
}
