<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Sondage de dates (F-90). `vote` : chacun répond sur tous les créneaux, l'organisateur en retient un. `booking` : chaque invité réserve un
 * créneau, qui disparaît pour les autres. Rien ne se clôt de soi-même.
 */
#[ORM\Entity]
#[ORM\Index(columns: ['owner_id', 'created_at'])]
class Poll
{
    public const VOTE = 'vote';
    public const BOOKING = 'booking';
    public const DRAFT = 'draft';
    public const OPEN = 'open';
    public const CLOSED = 'closed';
    public const CANCELLED = 'cancelled';
    /** Ce qu'un invité voit des autres : rien, des totaux, ou les noms et réponses. */
    public const VISIBILITIES = ['hidden', 'counts', 'names'];

    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $id;

    #[ORM\Column(length: 200)]
    private string $title = '';
    #[ORM\Column(type: Types::TEXT)]
    private string $description = '';
    #[ORM\Column(length: 300)]
    private string $location = '';
    /** Le texte qui accompagne le lien dans le mail d'invitation. */
    #[ORM\Column(type: Types::TEXT)]
    private string $message = '';
    #[ORM\Column(length: 10)]
    private string $mode = self::VOTE;
    #[ORM\Column(length: 10)]
    private string $status = self::DRAFT;
    #[ORM\Column(length: 10)]
    private string $visibility = 'hidden';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?CalendarAccount $calendar = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?MailAccount $mailAccount = null;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    private ?string $chosenSlotId = null;

    /** Après cette heure, les invités ne répondent plus. Le sondage reste ouvert : c'est l'organisateur qui décide (F-96). */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deadline = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, PollSlot> */
    #[ORM\OneToMany(targetEntity: PollSlot::class, mappedBy: 'poll', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['start' => 'ASC', 'id' => 'ASC'])]
    private Collection $slots;

    /** @var Collection<int, PollInvitee> */
    #[ORM\OneToMany(targetEntity: PollInvitee::class, mappedBy: 'poll', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['email' => 'ASC'])]
    private Collection $invitees;

    public function __construct(#[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private User $owner)
    {
        $this->id = Uuid::v7()->toRfc4122();
        $this->createdAt = new \DateTimeImmutable();
        $this->slots = new ArrayCollection();
        $this->invitees = new ArrayCollection();
    }

    public function getId(): string { return $this->id; }
    public function getOwner(): User { return $this->owner; }
    public function getTitle(): string { return $this->title; }
    public function getDescription(): string { return $this->description; }
    public function getLocation(): string { return $this->location; }
    public function getMessage(): string { return $this->message; }
    public function getMode(): string { return $this->mode; }
    public function isBooking(): bool { return $this->mode === self::BOOKING; }
    public function getStatus(): string { return $this->status; }
    public function setStatus(string $v): static { $this->status = $v; return $this; }
    public function getVisibility(): string { return $this->visibility; }
    public function getCalendar(): ?CalendarAccount { return $this->calendar; }
    public function getMailAccount(): ?MailAccount { return $this->mailAccount; }
    public function getChosenSlotId(): ?string { return $this->chosenSlotId; }
    public function setChosenSlotId(?string $v): static { $this->chosenSlotId = $v; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getDeadline(): ?\DateTimeImmutable { return $this->deadline; }
    public function setDeadline(?\DateTimeImmutable $v): static { $this->deadline = $v; return $this; }
    public function isAccepting(?\DateTimeImmutable $now = null): bool { return $this->status === self::OPEN && ($this->deadline === null || $this->deadline > ($now ?? new \DateTimeImmutable())); }
    /** @return Collection<int, PollSlot> */
    public function getSlots(): Collection { return $this->slots; }
    /** @return Collection<int, PollInvitee> */
    public function getInvitees(): Collection { return $this->invitees; }

    public function slot(string $id): ?PollSlot
    {
        return $this->slots->findFirst(static fn (int $k, PollSlot $s) => $s->getId() === $id);
    }

    public function describe(string $title, string $description, string $location, string $message, string $mode, string $visibility, CalendarAccount $calendar, MailAccount $mail): static
    {
        [$this->title, $this->description, $this->location, $this->message] = [$title, $description, $location, $message];
        [$this->mode, $this->visibility, $this->calendar, $this->mailAccount] = [$mode, $visibility, $calendar, $mail];

        return $this;
    }
}
