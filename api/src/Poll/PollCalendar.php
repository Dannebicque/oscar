<?php

namespace App\Poll;

use App\Calendar\CalendarEventData;
use App\Calendar\CalendarProvider;
use App\Entity\CalendarAccount;
use App\Entity\CalendarEvent;
use App\Entity\Poll;
use App\Entity\PollHold;
use App\Entity\PollSlot;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Met les agendas d'accord avec l'état du sondage (F-92) : on calcule ce qui doit y être, puis on crée, confirme ou retire. Serveur d'agenda
 * d'abord, base ensuite. Ce qui échoue reste tel quel et sera retenté ; le nombre d'échecs est rendu pour le dire.
 */
final class PollCalendar
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly CalendarProvider $provider)
    {
    }

    public function reconcile(Poll $poll): int
    {
        $wanted = $this->wanted($poll);
        $slots = $poll->getSlots()->toArray();
        $existing = $slots === [] ? [] : $this->em->getRepository(PollHold::class)->findBy(['slot' => $slots]);
        $failures = 0;
        foreach ($existing as $hold) {
            $key = $hold->getSlot()->getId().'|'.$hold->getUser()->getId();
            $want = $wanted[$key] ?? null;
            // Agenda changé : retirer de l'ancien avant d'écrire dans le nouveau.
            $moved = $want !== null && $want['calendar'] !== $hold->getCalendar();
            if (!$moved) {
                unset($wanted[$key]);
            }
            try {
                if ($want === null) {
                    $this->remove($hold);
                } elseif ($moved) {
                    $this->remove($hold);
                    $this->em->flush(); // avant la nouvelle ligne : un seul créneau par personne
                } elseif ($hold->getTitle() !== $want['title'] || $hold->isConfirmed() !== $want['confirmed']) {
                    $this->write($hold, $want['title'], $want['confirmed'], false);
                }
            } catch (\Throwable) {
                ++$failures;
                unset($wanted[$key]);
            }
        }
        foreach ($wanted as $want) {
            try {
                $this->write(new PollHold($want['slot'], $want['user'], $want['calendar']), $want['title'], $want['confirmed'], true);
            } catch (\Throwable) {
                ++$failures;
            }
        }
        $this->em->flush();

        return $failures;
    }

    /** @return array<string, array{slot: PollSlot, user: User, calendar: CalendarAccount, title: string, confirmed: bool}> */
    private function wanted(Poll $poll): array
    {
        $out = [];
        $status = $poll->getStatus();
        if ($status === Poll::DRAFT || $status === Poll::CANCELLED) {
            return $out;
        }
        $open = $status === Poll::OPEN;
        $add = static function (PollSlot $slot, User $user, CalendarAccount $calendar, bool $confirmed, string $title) use (&$out): void {
            $out[$slot->getId().'|'.$user->getId()] = ['slot' => $slot, 'user' => $user, 'calendar' => $calendar, 'confirmed' => $confirmed, 'title' => mb_substr(($confirmed ? '' : 'Provisoire · ').$title, 0, 300)];
        };
        foreach ($poll->getSlots() as $slot) {
            $chosen = $slot->getId() === $poll->getChosenSlotId();
            $booked = $slot->getBookedBy();
            if ($poll->getCalendar() !== null) {
                if ($poll->isBooking()) {
                    if ($booked !== null) {
                        $add($slot, $poll->getOwner(), $poll->getCalendar(), true, $poll->getTitle().' · '.$booked->getName());
                    } elseif ($open) {
                        $add($slot, $poll->getOwner(), $poll->getCalendar(), false, $poll->getTitle());
                    }
                } elseif ($open || $chosen) {
                    $add($slot, $poll->getOwner(), $poll->getCalendar(), $chosen && !$open, $poll->getTitle());
                }
            }
            foreach ($poll->getInvitees() as $i) {
                if ($i->getUser() === null || $i->getHoldCalendar() === null) {
                    continue;
                }
                $says = \in_array($i->getAnswers()[$slot->getId()] ?? 'no', ['yes', 'maybe'], true);
                if ($poll->isBooking() ? $booked === $i : ($says && ($open || $chosen))) {
                    $add($slot, $i->getUser(), $i->getHoldCalendar(), $poll->isBooking() || !$open, $poll->getTitle().' · '.$poll->getOwner()->getDisplayName());
                }
            }
        }

        return $out;
    }

    private function write(PollHold $hold, string $title, bool $confirmed, bool $new): void
    {
        $slot = $hold->getSlot();
        $this->put($hold->getUser(), $hold->getCalendar(), $hold->getUid(), $title, $slot->getStart(), $slot->getEnd(), $slot->getPoll()->getLocation() ?: null, $confirmed, $new);
        $hold->is($title, $confirmed);
        $this->em->persist($hold);
    }

    private function remove(PollHold $hold): void
    {
        $this->drop($hold->getCalendar(), $hold->getUid());
        $this->em->remove($hold);
    }

    /** Écrit un créneau : serveur d'agenda d'abord, copie locale ensuite. Sert aussi aux sondages d'autres instances. */
    public function put(User $user, CalendarAccount $calendar, string $uid, string $title, \DateTimeImmutable $start, \DateTimeImmutable $end, ?string $location, bool $confirmed, bool $new): void
    {
        $data = new CalendarEventData($uid, $title, $start, $end, $location, [], !$confirmed);
        $new ? $this->provider->create($calendar, $data) : $this->provider->update($calendar, $data);
        $event = $this->event($calendar, $uid) ?? (new CalendarEvent())->setOwner($user)->setCalendar($calendar)->setUid($uid);
        $event->setTitle($title)->setStart($start)->setEnd($end)->setLocation($location)->setProvisional(!$confirmed);
        $this->em->persist($event);
    }

    public function drop(CalendarAccount $calendar, string $uid): void
    {
        $this->provider->delete($calendar, $uid);
        if (($event = $this->event($calendar, $uid)) !== null) {
            $this->em->remove($event);
        }
    }

    private function event(CalendarAccount $calendar, string $uid): ?CalendarEvent
    {
        return $this->em->getRepository(CalendarEvent::class)->findOneBy(['calendar' => $calendar, 'uid' => $uid]);
    }
}
