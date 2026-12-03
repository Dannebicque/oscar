<?php

namespace App\Poll;

use App\Entity\CalendarAccount;
use App\Entity\PollSubscription;
use App\Security\CredentialVault;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/** Sondages d'autres instances : relire, répondre, et garder l'agenda d'accord avec la dernière vue connue (F-99). */
final class PollSubscriptions
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly RemotePollClient $remote, private readonly PollCalendar $calendar, private readonly CredentialVault $vault)
    {
    }

    /** @throws PollProblem */
    public function refresh(PollSubscription $s): void
    {
        $view = $this->remote->call($s->getOrigin(), '', ['token' => $this->vault->decrypt($s->getTokenEncrypted())]);
        $view === null ? $s->markGone() : $s->setSnapshot($view);
        $this->reconcile($s);
    }

    /** @param array<string, mixed> $reply @throws PollProblem */
    public function respond(PollSubscription $s, array $reply): void
    {
        $body = array_intersect_key($reply, array_flip(['answers', 'slotId', 'comment'])) + ['token' => $this->vault->decrypt($s->getTokenEncrypted())];
        $view = $this->remote->call($s->getOrigin(), '/respond', $body);
        if ($view === null) {
            $s->markGone();
            $this->reconcile($s);
            throw new PollProblem(404, 'Ce sondage n’existe plus sur l’autre instance.');
        }
        $s->setSnapshot($view);
        $this->reconcile($s);
    }

    /** @return int nombre d'écritures refusées par le serveur d'agenda, retentées à la prochaine lecture */
    public function reconcile(PollSubscription $s): int
    {
        $view = $s->getSnapshot();
        $holds = $s->getHolds();
        $wanted = [];
        $calendar = $s->getHoldCalendar();
        $open = ($view['status'] ?? null) === 'open';
        foreach ($calendar !== null && ($view['status'] ?? 'cancelled') !== 'cancelled' ? $view['slots'] : [] as $slot) {
            $booking = $view['mode'] === 'booking';
            $says = \in_array($view['me']['answers'][$slot['id']] ?? 'no', ['yes', 'maybe'], true);
            if ($booking ? $slot['mine'] : ($says && ($open || $slot['id'] === $view['chosenSlotId']))) {
                $confirmed = $booking || !$open;
                // Sondage disparu : ce qui était seulement proposé part, un rendez-vous confirmé reste.
                if ($s->isGone() && !$confirmed) {
                    continue;
                }
                $wanted[$slot['id']] = ['slot' => $slot, 'confirmed' => $confirmed, 'title' => mb_substr(($confirmed ? '' : 'Provisoire · ').$view['title'].' · '.$view['organizer'], 0, 300)];
            }
        }
        $failures = 0;
        foreach ($holds as $slotId => $hold) {
            $want = $wanted[$slotId] ?? null;
            if ($want !== null && $calendar->getId() === $hold['calendarId'] && $want['title'] === $hold['title'] && $want['confirmed'] === $hold['confirmed']) {
                unset($wanted[$slotId]);
                continue;
            }
            if ($want !== null && $calendar->getId() === $hold['calendarId']) {
                continue; // à mettre à jour ci-dessous
            }
            $old = Uuid::isValid($hold['calendarId']) ? $this->em->find(CalendarAccount::class, $hold['calendarId']) : null;
            try {
                if ($old !== null) {
                    $this->calendar->drop($old, $hold['uid']);
                }
                unset($holds[$slotId]);
            } catch (\Throwable) {
                ++$failures;
                unset($wanted[$slotId]);
            }
        }
        foreach ($wanted as $slotId => $want) {
            $existing = $holds[$slotId] ?? null;
            $uid = $existing['uid'] ?? Uuid::v4()->toRfc4122().'@oscar';
            try {
                $this->calendar->put($s->getOwner(), $calendar, $uid, $want['title'], (new \DateTimeImmutable($want['slot']['start']))->setTimezone(new \DateTimeZone('UTC')),
                    (new \DateTimeImmutable($want['slot']['end']))->setTimezone(new \DateTimeZone('UTC')), $view['location'] ?: null, $want['confirmed'], $existing === null);
                $holds[$slotId] = ['uid' => $uid, 'calendarId' => $calendar->getId(), 'title' => $want['title'], 'confirmed' => $want['confirmed']];
            } catch (\Throwable) {
                ++$failures;
            }
        }
        $s->setHolds($holds);
        $this->em->flush();

        return $failures;
    }

    /** Ne plus suivre : les créneaux seulement proposés quittent l'agenda, les rendez-vous confirmés restent. */
    public function forget(PollSubscription $s): bool
    {
        $s->markGone();
        if ($this->reconcile($s) > 0) {
            return false;
        }
        $this->em->remove($s);
        $this->em->flush();

        return true;
    }
}
