<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/** Un créneau proposé, gardé en UTC. `bookedBy` : en prise de rendez-vous, l'invité qui l'a réservé (un seul). */
#[ORM\Entity]
class PollSlot
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?PollInvitee $bookedBy = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'slots')] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private Poll $poll,
        #[ORM\Column(name: 'starts_at', type: Types::DATETIME_IMMUTABLE)] private \DateTimeImmutable $start,
        #[ORM\Column(name: 'ends_at', type: Types::DATETIME_IMMUTABLE)] private \DateTimeImmutable $end,
    ) {
        $this->id = Uuid::v7()->toRfc4122();
    }

    public function getId(): string { return $this->id; }
    public function getPoll(): Poll { return $this->poll; }
    public function getStart(): \DateTimeImmutable { return $this->start; }
    public function getEnd(): \DateTimeImmutable { return $this->end; }
    public function getBookedBy(): ?PollInvitee { return $this->bookedBy; }
}
