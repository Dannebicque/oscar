<?php

namespace App\Poll;

use App\Instance\InstanceConfig;

/** Module activable par l'administrateur de l'instance (F-90) : coupé, ses points d'accès n'existent pas, publics compris. */
final class PollGate
{
    public function __construct(private readonly InstanceConfig $config)
    {
    }

    public function check(): void
    {
        if (!$this->config->pollsEnabled()) {
            throw new PollProblem(404, 'Les sondages ne sont pas activés sur cette instance.');
        }
    }
}
