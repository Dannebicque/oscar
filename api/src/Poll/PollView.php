<?php

namespace App\Poll;

use App\Entity\Poll;
use App\Entity\PollInvitee;
use App\Entity\PollSlot;

/** Ce que chacun voit d'un sondage : tout pour l'organisateur ; pour un invité, sa réponse et, selon le réglage, un peu des autres. */
final class PollView
{
    public function __construct(private readonly PollMailer $mailer)
    {
    }

    /** @return array<string, mixed> */
    public function organizer(Poll $p): array
    {
        $invitees = $p->getInvitees()->toArray();

        return [
            'id' => $p->getId(), 'title' => $p->getTitle(), 'description' => $p->getDescription(), 'location' => $p->getLocation(), 'message' => $p->getMessage(),
            'mode' => $p->getMode(), 'status' => $p->getStatus(), 'visibility' => $p->getVisibility(), 'chosenSlotId' => $p->getChosenSlotId(),
            'calendarId' => $p->getCalendar()?->getId(), 'mailAccountId' => $p->getMailAccount()?->getId(), 'createdAt' => $p->getCreatedAt()->format(\DATE_ATOM),
            'deadline' => $p->getDeadline()?->format(\DATE_ATOM), 'accepting' => $p->isAccepting(),
            'slots' => array_values(array_map(fn (PollSlot $s) => $this->slot($s) + ['bookedBy' => $s->getBookedBy()?->getId()] + $this->counts($s, $invitees), $p->getSlots()->toArray())),
            'invitees' => array_values(array_map(fn (PollInvitee $i) => [
                'id' => $i->getId(), 'email' => $i->getEmail(), 'name' => $i->getName(), 'sentAt' => $i->getSentAt()?->format(\DATE_ATOM),
                'respondedAt' => $i->getRespondedAt()?->format(\DATE_ATOM), 'answers' => (object) $i->getAnswers(), 'comment' => $i->getComment(),
                'inOscar' => $i->getUser() !== null, 'reminderCount' => $i->getReminderCount(), 'remindedAt' => $i->getRemindedAt()?->format(\DATE_ATOM),
                'remindable' => $p->isAccepting() && $i->canBeReminded(new \DateTimeImmutable()), 'link' => $this->mailer->link($i),
            ], $invitees)),
        ];
    }

    /** @return array<string, mixed> */
    public function invitee(PollInvitee $me): array
    {
        $p = $me->getPoll();
        $invitees = $p->getInvitees()->toArray();
        $slots = [];
        $ics = null;
        foreach ($p->getSlots() as $s) {
            $mine = $s->getBookedBy() === $me;
            $row = $this->slot($s) + ['available' => !$p->isBooking() || $s->getBookedBy() === null || $mine, 'mine' => $mine];
            if ($p->getVisibility() !== 'hidden') {
                $row += $this->counts($s, $invitees);
            }
            if ($p->getVisibility() === 'names') {
                $row['others'] = array_values(array_filter(array_map(function (PollInvitee $i) use ($s, $me, $p) {
                    $answer = $p->isBooking() ? ($s->getBookedBy() === $i ? 'yes' : null) : ($i->getAnswers()[$s->getId()] ?? null);

                    return $i === $me || $answer === null ? null : ['name' => $i->getName(), 'answer' => $answer];
                }, $invitees)));
            }
            $slots[] = $row;
            // La date est acquise : le rendez-vous réservé, ou le créneau retenu par l'organisateur.
            if ($p->getStatus() !== Poll::CANCELLED && ($p->isBooking() ? $mine : $s->getId() === $p->getChosenSlotId())) {
                $ics = $this->mailer->ics($s);
            }
        }

        return [
            'title' => $p->getTitle(), 'description' => $p->getDescription(), 'location' => $p->getLocation(), 'organizer' => $p->getOwner()->getDisplayName(),
            'mode' => $p->getMode(), 'status' => $p->getStatus(), 'visibility' => $p->getVisibility(), 'chosenSlotId' => $p->getChosenSlotId(),
            'me' => ['name' => $me->getName(), 'answers' => (object) $me->getAnswers(), 'comment' => $me->getComment(), 'respondedAt' => $me->getRespondedAt()?->format(\DATE_ATOM)],
            'slots' => $slots, 'ics' => $ics, 'deadline' => $p->getDeadline()?->format(\DATE_ATOM), 'accepting' => $p->isAccepting(),
        ];
    }

    /** @return array{id: string, start: string, end: string} */
    private function slot(PollSlot $s): array
    {
        return ['id' => $s->getId(), 'start' => $s->getStart()->format(\DATE_ATOM), 'end' => $s->getEnd()->format(\DATE_ATOM)];
    }

    /**
     * @param list<PollInvitee> $invitees
     *
     * @return array{yes: int, maybe: int, no: int}
     */
    private function counts(PollSlot $s, array $invitees): array
    {
        $out = ['yes' => 0, 'maybe' => 0, 'no' => 0];
        if ($s->getPoll()->isBooking()) {
            $out['yes'] = $s->getBookedBy() === null ? 0 : 1;

            return $out;
        }
        foreach ($invitees as $i) {
            if (isset($out[$a = $i->getAnswers()[$s->getId()] ?? ''])) {
                ++$out[$a];
            }
        }

        return $out;
    }
}
