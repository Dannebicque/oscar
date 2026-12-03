<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Un destinataire et sa réponse. Le jeton de son lien personnel est cherché par son empreinte et gardé chiffré (pour renvoyer le même lien).
 * `user` et `holdCalendar` : seulement quand la personne a répondu depuis son Oscar et demandé la pré-réservation.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'poll_invitee_token', columns: ['token_hash'])]
#[ORM\UniqueConstraint(name: 'poll_invitee_email', columns: ['poll_id', 'email'])]
#[ORM\Index(columns: ['message_id'])]
class PollInvitee
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $id;

    #[ORM\Column(name: 'message_id', length: 400, nullable: true)]
    private ?string $messageId = null;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $respondedAt = null;

    /** Relances envoyées à la demande de l'organisateur (F-97) : au plus une par jour, trois en tout. */
    #[ORM\Column(options: ['default' => 0])]
    private int $reminderCount = 0;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $remindedAt = null;

    /** @var array<string, string> identifiant de créneau => yes | maybe | no */
    #[ORM\Column(type: Types::JSON)]
    private array $answers = [];

    #[ORM\Column(length: 500)]
    private string $comment = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $user = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?CalendarAccount $holdCalendar = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'invitees')] #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')] private Poll $poll,
        #[ORM\Column(length: 180)] private string $email,
        #[ORM\Column(length: 160)] private string $name,
        #[ORM\Column(name: 'token_hash', length: 64)] private string $tokenHash,
        #[ORM\Column(type: Types::TEXT)] private string $tokenEncrypted,
    ) {
        $this->id = Uuid::v7()->toRfc4122();
    }

    public function getId(): string { return $this->id; }
    public function getPoll(): Poll { return $this->poll; }
    public function getEmail(): string { return $this->email; }
    public function getName(): string { return $this->name; }
    public function getTokenEncrypted(): string { return $this->tokenEncrypted; }
    public function getMessageId(): ?string { return $this->messageId; }
    public function getSentAt(): ?\DateTimeImmutable { return $this->sentAt; }
    public function getRespondedAt(): ?\DateTimeImmutable { return $this->respondedAt; }
    /** @return array<string, string> */
    public function getAnswers(): array { return $this->answers; }
    public function getComment(): string { return $this->comment; }
    public function getUser(): ?User { return $this->user; }
    public function getHoldCalendar(): ?CalendarAccount { return $this->holdCalendar; }

    public const MAX_REMINDERS = 3;
    public function getReminderCount(): int { return $this->reminderCount; }
    public function getRemindedAt(): ?\DateTimeImmutable { return $this->remindedAt; }
    public function markReminded(\DateTimeImmutable $at): void { ++$this->reminderCount; $this->remindedAt = $at; }
    /** Peut être relancé : invité, sans réponse, pas contacté depuis 24 h, moins de trois relances. */
    public function canBeReminded(\DateTimeImmutable $now): bool
    {
        $last = $this->remindedAt ?? $this->sentAt;

        return $this->sentAt !== null && $this->respondedAt === null && $this->reminderCount < self::MAX_REMINDERS && $last <= $now->modify('-24 hours');
    }

    public function markSent(string $messageId, \DateTimeImmutable $at): void { $this->messageId = $messageId; $this->sentAt = $at; }
    /** @param array<string, string> $answers */
    public function answer(array $answers, string $comment, \DateTimeImmutable $at): void { $this->answers = $answers; $this->comment = $comment; $this->respondedAt = $at; }
    public function holdIn(User $user, ?CalendarAccount $calendar): void { $this->user = $user; $this->holdCalendar = $calendar; }
}
