<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/** Trace de ce qu'Oscar a écrit dans un agenda pour un créneau (F-92) : de quoi le confirmer ou le retirer. Organisateur comme invité. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'poll_hold_once', columns: ['slot_id', 'user_id'])]
class PollHold
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $id;

    #[ORM\Column(length: 255)]
    private string $uid;

    #[ORM\Column(length: 300)]
    private string $title = '';

    #[ORM\Column]
    private bool $confirmed = false;

    public function __construct(
        #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private PollSlot $slot,
        #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private User $user,
        #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private CalendarAccount $calendar,
    ) {
        $this->id = Uuid::v7()->toRfc4122();
        $this->uid = Uuid::v4()->toRfc4122().'@oscar';
    }

    public function getSlot(): PollSlot { return $this->slot; }
    public function getUser(): User { return $this->user; }
    public function getCalendar(): CalendarAccount { return $this->calendar; }
    public function getUid(): string { return $this->uid; }
    public function getTitle(): string { return $this->title; }
    public function isConfirmed(): bool { return $this->confirmed; }
    public function is(string $title, bool $confirmed): void { $this->title = $title; $this->confirmed = $confirmed; }
}
