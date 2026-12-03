<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Sondage d'une AUTRE instance d'Oscar, suivi depuis celle-ci (F-99). Le seul sésame est le jeton du lien reçu, gardé chiffré.
 * `snapshot` : dernière vue connue, validée champ par champ. `holds` : ce qu'Oscar a écrit dans l'agenda pour ce sondage.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'poll_subscription_once', columns: ['owner_id', 'token_hash'])]
class PollSubscription
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $id;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $snapshot = [];

    /** @var array<string, array{uid: string, calendarId: string, title: string, confirmed: bool}> par identifiant de créneau distant */
    #[ORM\Column(type: Types::JSON)]
    private array $holds = [];

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?CalendarAccount $holdCalendar = null;

    /** Le lien ne mène plus à rien : sondage supprimé ou module coupé là-bas. */
    #[ORM\Column]
    private bool $gone = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $fetchedAt;

    public function __construct(
        #[ORM\ManyToOne] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private User $owner,
        #[ORM\Column(length: 300)] private string $origin,
        #[ORM\Column(name: 'token_hash', length: 64)] private string $tokenHash,
        #[ORM\Column(type: Types::TEXT)] private string $tokenEncrypted,
    ) {
        $this->id = Uuid::v7()->toRfc4122();
        $this->fetchedAt = new \DateTimeImmutable();
    }

    public function getId(): string { return $this->id; }
    public function getOwner(): User { return $this->owner; }
    public function getOrigin(): string { return $this->origin; }
    public function getTokenEncrypted(): string { return $this->tokenEncrypted; }
    /** @return array<string, mixed> */
    public function getSnapshot(): array { return $this->snapshot; }
    /** @param array<string, mixed> $v */
    public function setSnapshot(array $v): void { $this->snapshot = $v; $this->gone = false; $this->fetchedAt = new \DateTimeImmutable(); }
    /** @return array<string, array{uid: string, calendarId: string, title: string, confirmed: bool}> */
    public function getHolds(): array { return $this->holds; }
    /** @param array<string, array{uid: string, calendarId: string, title: string, confirmed: bool}> $v */
    public function setHolds(array $v): void { $this->holds = $v; }
    public function getHoldCalendar(): ?CalendarAccount { return $this->holdCalendar; }
    public function setHoldCalendar(?CalendarAccount $c): void { $this->holdCalendar = $c; }
    public function isGone(): bool { return $this->gone; }
    public function markGone(): void { $this->gone = true; $this->fetchedAt = new \DateTimeImmutable(); }
    public function getFetchedAt(): \DateTimeImmutable { return $this->fetchedAt; }
}
