<?php

namespace App\Controller;

use App\Entity\PollInvitee;
use App\Poll\PollGate;
use App\Poll\PollResponder;
use App\Poll\PollView;
use App\Poll\PublicRateLimiter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Répondre sans compte (F-94). Le seul sésame est le jeton du lien personnel, envoyé dans le corps de la requête (jamais dans l'adresse).
 * Rien d'autre que ce sondage n'est accessible d'ici.
 */
final class PublicPollController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly PollGate $gate, private readonly PollView $view, private readonly PublicRateLimiter $limiter)
    {
    }

    #[Route('/api/public/poll', methods: ['POST'])]
    public function show(Request $r): JsonResponse
    {
        $this->limiter->hit('poll-view', (string) $r->getClientIp(), 120, 60);
        $invitee = $this->find($r->toArray(), $r);

        return $invitee === null ? $this->unknown() : new JsonResponse($this->view->invitee($invitee));
    }

    #[Route('/api/public/poll/respond', methods: ['POST'])]
    public function respond(Request $r, PollResponder $responder): JsonResponse
    {
        $this->limiter->hit('poll-respond', (string) $r->getClientIp(), 40, 60);
        $in = $r->toArray();
        $invitee = $this->find($in, $r);
        if ($invitee === null) {
            return $this->unknown();
        }
        // Par lien aussi : chaque réponse prévient l'organisateur et écrit dans son agenda.
        $this->limiter->hit('poll-link', $invitee->getId(), 30, 3600);
        $responder->respond($invitee, $in);

        return new JsonResponse($this->view->invitee($invitee));
    }

    /** @param array<string, mixed> $in */
    private function find(array $in, Request $r): ?PollInvitee
    {
        $this->gate->check();
        $token = \is_string($in['token'] ?? null) ? $in['token'] : '';
        $invitee = preg_match('/^[0-9a-f]{64}$/', $token) ? $this->em->getRepository(PollInvitee::class)->findOneBy(['tokenHash' => hash('sha256', $token)]) : null;

        if ($invitee === null) {
            $this->limiter->hit('poll-unknown', (string) $r->getClientIp(), 30, 600); // essais de liens au hasard
        }

        // Brouillon (jamais parti) ou compte désactivé : le lien ne mène nulle part.
        return $invitee === null || $invitee->getPoll()->getStatus() === \App\Entity\Poll::DRAFT || $invitee->getPoll()->getOwner()->isDisabled() ? null : $invitee;
    }

    private function unknown(): JsonResponse
    {
        return new JsonResponse(['title' => 'Ce lien ne mène à aucun sondage. Il a peut-être été retiré par son auteur.'], Response::HTTP_NOT_FOUND);
    }
}
