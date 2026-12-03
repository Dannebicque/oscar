<?php

namespace App\Poll;

use App\Entity\CalendarEvent;
use App\Entity\SlotHold;
use App\Entity\User;
use App\Entity\UserSettings;
use Doctrine\ORM\EntityManagerInterface;

/** Libre ou occupé, rien d'autre : début et fin des événements et des créneaux déjà proposés (§5). */
final class BusyReader
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return list<array{start: \DateTimeImmutable, end: \DateTimeImmutable}> */
    public function busy(User $user, \DateTimeImmutable $from, array $ignoreUids = []): array
    {
        $personal = ($this->em->getRepository(UserSettings::class)->findOneBy(['owner' => $user]) ?? new UserSettings($user))->all()['includePersonalCalendar'];
        $qb = $this->em->createQueryBuilder()->select('e', 'c')->from(CalendarEvent::class, 'e')->join('e.calendar', 'c')
            ->where('e.owner = :u AND e.end > :from')->setParameter('u', $user->getId())->setParameter('from', $from);
        if (!$personal) {
            $qb->andWhere('c.personal = false');
        }
        $out = [];
        foreach ($qb->getQuery()->getResult() as $e) {
            if (!\in_array($e->getUid(), $ignoreUids, true)) {
                $out[] = ['start' => $e->getStart(), 'end' => $e->getEnd()];
            }
        }
        foreach ($this->em->getRepository(SlotHold::class)->findBy(['owner' => $user]) as $h) {
            $out[] = ['start' => $h->getStart(), 'end' => $h->getEnd()];
        }

        return $out;
    }
}
