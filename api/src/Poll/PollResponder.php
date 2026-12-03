<?php

namespace App\Poll;

use App\Entity\Notification;
use App\Entity\Poll;
use App\Entity\PollInvitee;
use App\Entity\PollSlot;
use App\Notification\NotificationCenter;
use Doctrine\ORM\EntityManagerInterface;

/** Enregistre la réponse d'un invité (lien public ou depuis son Oscar), prévient l'organisateur et met les agendas à jour. */
final class PollResponder
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly PollCalendar $calendar, private readonly NotificationCenter $center)
    {
    }

    /** @param array<string, mixed> $in `answers` (vote) ou `slotId` (réservation, null pour se désister), et `comment` */
    public function respond(PollInvitee $me, array $in): void
    {
        $poll = $me->getPoll();
        if ($poll->getStatus() !== Poll::OPEN) {
            throw new PollProblem(409, 'Ce sondage n’accepte plus de réponses.');
        }
        $now = new \DateTimeImmutable();
        if (!$poll->isAccepting($now)) {
            throw new PollProblem(409, 'La date limite de réponse est passée.');
        }
        $comment = mb_substr(trim(\is_string($in['comment'] ?? null) ? $in['comment'] : ''), 0, 500);
        if ($poll->isBooking()) {
            $answers = $this->book($me, \is_string($in['slotId'] ?? null) ? $in['slotId'] : null, $now);
        } else {
            $answers = [];
            foreach (\is_array($in['answers'] ?? null) ? $in['answers'] : [] as $slotId => $answer) {
                if ($poll->slot((string) $slotId) !== null && \in_array($answer, ['yes', 'maybe', 'no'], true)) {
                    $answers[(string) $slotId] = $answer;
                }
            }
            if ($answers === []) {
                throw new PollProblem(422, 'Réponds à au moins un créneau.');
            }
        }
        $me->answer($answers, $comment, $now);
        $this->center->deliver($poll->getOwner(), new Notification('pollAnswered', ['who' => $me->getName(), 'subject' => $poll->getTitle()], 'sondages', 'poll:'.$me->getId().':'.$now->format('U.u'), $now));
        $this->em->flush();
        $this->calendar->reconcile($poll);
    }

    /** @return array<string, string> */
    private function book(PollInvitee $me, ?string $slotId, \DateTimeImmutable $now): array
    {
        $poll = $me->getPoll();
        $slot = $slotId === null ? null : $poll->slot($slotId);
        if ($slotId !== null && ($slot === null || $slot->getStart() <= $now)) {
            throw new PollProblem(422, 'Ce créneau n’est plus proposé.');
        }
        if ($slot !== null) {
            // Une seule requête conditionnelle : deux personnes au même instant ne peuvent pas prendre le même créneau.
            $taken = $this->em->createQuery('UPDATE '.PollSlot::class.' s SET s.bookedBy = :i WHERE s.id = :s AND (s.bookedBy IS NULL OR s.bookedBy = :i)')
                ->setParameter('i', $me->getId())->setParameter('s', $slot->getId())->execute();
            if ($taken === 0) {
                throw new PollProblem(409, 'Ce créneau vient d’être pris. Choisis-en un autre.');
            }
        }
        $this->em->createQuery('UPDATE '.PollSlot::class.' s SET s.bookedBy = NULL WHERE s.bookedBy = :i AND s.id <> :s')
            ->setParameter('i', $me->getId())->setParameter('s', $slot?->getId() ?? '00000000-0000-0000-0000-000000000000')->execute();
        foreach ($poll->getSlots() as $s) {
            $this->em->refresh($s);
        }

        return $slot === null ? [] : [$slot->getId() => 'yes'];
    }
}
