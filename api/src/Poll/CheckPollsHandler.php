<?php

namespace App\Poll;

use App\Entity\Notification;
use App\Entity\Poll;
use App\Entity\PollSubscription;
use App\Instance\InstanceConfig;
use App\Notification\NotificationCenter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Prévient l'organisateur qu'une date limite est passée (une fois), sans rien clore ni relancer ; relit les sondages d'autres instances
 * pour confirmer ou libérer les créneaux pré-réservés.
 */
#[AsMessageHandler]
final class CheckPollsHandler
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly NotificationCenter $center, private readonly PollSubscriptions $subscriptions, private readonly InstanceConfig $config)
    {
    }

    public function __invoke(CheckPollsMessage $m): void
    {
        if (!$this->config->pollsEnabled()) {
            return;
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $due = $this->em->createQuery('SELECT p FROM '.Poll::class.' p WHERE p.status = :open AND p.deadline IS NOT NULL AND p.deadline <= :now')
            ->setParameter('open', Poll::OPEN)->setParameter('now', $now, \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE)->getResult();
        foreach ($due as $p) {
            $this->center->deliver($p->getOwner(), new Notification('pollDeadline', ['subject' => $p->getTitle()], 'sondages', 'polldeadline:'.$p->getId().':'.$p->getDeadline()->getTimestamp(), $now));
        }
        $this->em->flush();
        foreach ($this->em->getRepository(PollSubscription::class)->findBy(['gone' => false]) as $s) {
            $view = $s->getSnapshot();
            // Un sondage tranché ne bouge presque plus : on ne relit que ceux encore ouverts, ou dont l'agenda attend une écriture.
            if ($s->getOwner()->isDisabled() || (($view['status'] ?? null) !== 'open' && $s->getHolds() === [])) {
                continue;
            }
            try {
                ($view['status'] ?? null) === 'open' ? $this->subscriptions->refresh($s) : $this->subscriptions->reconcile($s);
            } catch (PollProblem) {
                // L'autre instance ne répond pas : on garde ce qu'on sait et on réessaiera.
            }
        }
    }
}
