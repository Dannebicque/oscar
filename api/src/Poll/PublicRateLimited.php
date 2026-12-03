<?php

namespace App\Poll;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class PublicRateLimited extends HttpException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct(429, 'Beaucoup de demandes d’un coup. Patiente un instant puis réessaie.');
    }
}
