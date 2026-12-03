<?php

namespace App\Controller;

use App\Entity\CalendarAccount;
use App\Entity\Mail;
use App\Entity\Poll;
use App\Entity\PollHold;
use App\Entity\PollInvitee;
use App\Entity\User;
use App\Poll\BusyReader;
use App\Poll\PollGate;
use App\Poll\PollResponder;
use App\Poll\PollView;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Sondages reçus par un utilisateur de la même instance (F-95). La preuve qu'il en est destinataire : le message d'invitation est dans SA
 * messagerie (même Message-ID, tiré au hasard). Une adresse de compte déclarée ne suffirait pas, elle n'est pas vérifiée.
 */
final class PollInvitationController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly PollGate $gate, private readonly PollView $view, private readonly BusyReader $busy)
    {
    }

    #[Route('/api/poll-invitations', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $this->gate->check();

        return new JsonResponse(array_map(fn (PollInvitee $i) => $this->present($i, $user), $this->received($user)));
    }

    #[Route('/api/poll-invitations/{id}/respond', methods: ['POST'])]
    public function respond(string $id, Request $r, #[CurrentUser] User $user, PollResponder $responder): JsonResponse
    {
        $this->gate->check();
        $invitee = array_values(array_filter($this->received($user), static fn (PollInvitee $i) => $i->getId() === $id))[0] ?? null;
        if ($invitee === null) {
            return new JsonResponse(['title' => 'Sondage inconnu.'], Response::HTTP_NOT_FOUND);
        }
        $in = $r->toArray();
        $calendar = null;
        if (($in['calendarId'] ?? null) !== null && $in['calendarId'] !== '') {
            $calendar = Uuid::isValid((string) $in['calendarId']) ? $this->em->find(CalendarAccount::class, (string) $in['calendarId']) : null;
            if ($calendar === null || $calendar->getOwner()?->getId() !== $user->getId()) {
                return new JsonResponse(['title' => 'Agenda inconnu.'], Response::HTTP_NOT_FOUND);
            }
        }
        // Changer d'agenda : ce qui était dans l'ancien est d'abord retiré par la mise à jour, le nouveau est rempli ensuite.
        $invitee->holdIn($user, $calendar);
        $responder->respond($invitee, $in);

        return new JsonResponse($this->present($invitee, $user));
    }

    /** @return list<PollInvitee> */
    private function received(User $user): array
    {
        return $this->em->createQuery(
            'SELECT i FROM '.PollInvitee::class.' i JOIN i.poll p WHERE p.status <> :draft AND p.owner <> :u AND (i.user IS NULL OR i.user = :u)'
            .' AND EXISTS (SELECT m.id FROM '.Mail::class.' m WHERE m.owner = :u AND (m.messageId = i.messageId OR m.messageId = CONCAT(\'<\', CONCAT(i.messageId, \'>\')))) ORDER BY p.createdAt DESC'
        )->setParameter('draft', Poll::DRAFT)->setParameter('u', $user->getId())->getResult();
    }

    /** @return array<string, mixed> la vue d'invité, plus : mes créneaux déjà pris ailleurs (calculé pour moi seul) */
    private function present(PollInvitee $invitee, User $user): array
    {
        $data = $this->view->invitee($invitee);
        $slots = $invitee->getPoll()->getSlots()->toArray();
        // Mes propres pré-réservations pour ce sondage ne comptent pas comme un conflit.
        $own = $slots === [] ? [] : array_map(static fn (PollHold $h) => $h->getUid(), $this->em->getRepository(PollHold::class)->findBy(['slot' => $slots, 'user' => $user]));
        $busy = $this->busy->busy($user, new \DateTimeImmutable('-1 day'), $own);
        foreach ($data['slots'] as &$slot) {
            $start = new \DateTimeImmutable($slot['start']);
            $end = new \DateTimeImmutable($slot['end']);
            $slot['conflict'] = array_any($busy, static fn (array $b) => $b['start'] < $end && $b['end'] > $start);
        }

        return ['id' => $invitee->getId(), 'holdCalendarId' => $invitee->getHoldCalendar()?->getId()] + $data;
    }
}
