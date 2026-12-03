<?php

namespace App\Poll;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

#[AsEventListener(priority: 8)]
final class PollProblemListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        if ($e instanceof PublicRateLimited) {
            $event->setResponse(new JsonResponse(['title' => $e->getMessage()], 429, ['Retry-After' => (string) max(1, $e->retryAfter)]));
        }
        if ($e instanceof PollProblem) {
            $event->setResponse(new JsonResponse(['title' => $e->getMessage()], $e->getStatusCode()));
        }
    }
}
