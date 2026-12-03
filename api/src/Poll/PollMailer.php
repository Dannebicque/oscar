<?php

namespace App\Poll;

use App\Entity\Poll;
use App\Entity\PollInvitee;
use App\Entity\PollSlot;
use App\Entity\UserSettings;
use App\Mail\IdentityResolver;
use App\Mail\MailboxReaderFactory;
use App\Mail\OutgoingMailer;
use App\Security\CredentialVault;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Diffusion d'un sondage (F-93), depuis la messagerie de l'organisateur : un message par destinataire, avec son lien personnel. Toujours à la
 * suite d'un clic de l'organisateur qui nomme les destinataires ; rien ne part de soi-même.
 */
final class PollMailer
{
    public function __construct(
        private readonly OutgoingMailer $mailer,
        private readonly MailboxReaderFactory $factory,
        private readonly IdentityResolver $identities,
        private readonly CredentialVault $vault,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(FRONT_URL)%')] private readonly string $frontUrl,
    ) {
    }

    /** Le jeton voyage dans le fragment : il n'apparaît pas dans les journaux du serveur web. */
    public function link(PollInvitee $i): string
    {
        return rtrim($this->frontUrl, '/').'/repondre#t='.$this->vault->decrypt($i->getTokenEncrypted());
    }

    public function invite(PollInvitee $i): bool
    {
        $poll = $i->getPoll();
        $en = $this->english($poll);
        $body = ($poll->getMessage() !== '' ? $poll->getMessage()."\n\n" : '')
            .($en ? 'Answer here, no account needed:' : 'Pour répondre, sans compte à créer :')."\n".$this->link($i)."\n\n".$this->deadlineLine($poll, $en)
            .($en ? 'This link is yours: please do not forward it.' : 'Ce lien est personnel : ne le transfère pas.')."\n\n".$poll->getOwner()->getDisplayName()."\n";
        $messageId = $this->send($i, ($en ? 'Pick a time: ' : 'À toi de choisir : ').$poll->getTitle(), $body);
        if ($messageId === null) {
            return false;
        }
        $i->markSent($messageId, new \DateTimeImmutable());

        return true;
    }

    /** Relance, relue et cochée une à une par l'organisateur avant ce clic (F-97). */
    public function reminder(PollInvitee $i, string $note): bool
    {
        $poll = $i->getPoll();
        $en = $this->english($poll);
        $body = ($note !== '' ? $note."\n\n" : '').($en ? 'Answer here, no account needed:' : 'Pour répondre, sans compte à créer :')."\n".$this->link($i)."\n\n".$this->deadlineLine($poll, $en).$poll->getOwner()->getDisplayName()."\n";
        if ($this->send($i, ($en ? 'Reminder: ' : 'Petit rappel : ').$poll->getTitle(), $body) === null) {
            return false;
        }
        $i->markReminded(new \DateTimeImmutable());

        return true;
    }

    private function deadlineLine(Poll $poll, bool $en): string
    {
        if ($poll->getDeadline() === null) {
            return '';
        }
        $tz = new \DateTimeZone((string) $this->settings($poll)['timezone']);
        $d = $poll->getDeadline()->setTimezone($tz);

        return ($en ? 'Please answer before ' : 'Réponds avant le ').$d->format('d/m/Y').($en ? ' at ' : ' à ').$d->format('H:i').' ('.$tz->getName().").\n\n";
    }

    public function decision(PollInvitee $i, PollSlot $slot): bool
    {
        $poll = $i->getPoll();
        $en = $this->english($poll);
        $body = ($en ? 'The date is set for “' : 'La date est arrêtée pour « ').$poll->getTitle().($en ? '”: ' : ' » : ').$this->when($slot).".\n"
            .($poll->getLocation() !== '' ? ($en ? 'Where: ' : 'Lieu : ').$poll->getLocation()."\n" : '')."\n".$poll->getOwner()->getDisplayName()."\n";

        return $this->send($i, ($en ? 'Date set: ' : 'Date retenue : ').$poll->getTitle(), $body, $this->ics($slot)) !== null;
    }

    public function cancellation(PollInvitee $i): bool
    {
        $poll = $i->getPoll();
        $en = $this->english($poll);
        $body = ($en ? '“'.$poll->getTitle().'” is cancelled. Nothing more to answer.' : '« '.$poll->getTitle().' » est annulé. Il n’y a plus rien à répondre.')."\n\n".$poll->getOwner()->getDisplayName()."\n";

        return $this->send($i, ($en ? 'Cancelled: ' : 'Annulé : ').$poll->getTitle(), $body) !== null;
    }

    /** Fichier .ics d'un créneau retenu, à ajouter dans n'importe quel agenda. */
    public function ics(PollSlot $slot): string
    {
        $poll = $slot->getPoll();
        $cal = new VCalendar(['METHOD' => 'PUBLISH']);
        $cal->add('VEVENT', [
            'UID' => $slot->getId().'@oscar', 'SUMMARY' => $poll->getTitle(), 'DTSTAMP' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            'DTSTART' => $slot->getStart()->setTimezone(new \DateTimeZone('UTC')), 'DTEND' => $slot->getEnd()->setTimezone(new \DateTimeZone('UTC')),
        ] + ($poll->getLocation() !== '' ? ['LOCATION' => $poll->getLocation()] : []));

        return $cal->serialize();
    }

    private function when(PollSlot $slot): string
    {
        $tz = new \DateTimeZone((string) $this->settings($slot->getPoll())['timezone']);
        $start = $slot->getStart()->setTimezone($tz);

        return $start->format('d/m/Y').', '.$start->format('H:i').' – '.$slot->getEnd()->setTimezone($tz)->format('H:i').' ('.$tz->getName().')';
    }

    private function english(Poll $poll): bool
    {
        return $this->settings($poll)['locale'] === 'en';
    }

    /** @return array<string, scalar> */
    private function settings(Poll $poll): array
    {
        return ($this->em->getRepository(UserSettings::class)->findOneBy(['owner' => $poll->getOwner()]) ?? new UserSettings($poll->getOwner()))->all();
    }

    /** @return ?string le Message-ID si le message est parti */
    private function send(PollInvitee $i, string $subject, string $body, ?string $ics = null): ?string
    {
        $poll = $i->getPoll();
        $account = $poll->getMailAccount();
        if ($account === null) {
            return null;
        }
        $owner = $poll->getOwner();
        try {
            $identity = $this->identities->resolve($owner, $account, null);
            $email = (new Email())
                ->from($identity !== null ? new Address($identity->address, $identity->name) : new Address($account->getAddress(), $owner->getDisplayName()))
                ->to(new Address($i->getEmail(), $i->getName()))->subject($subject)->text($body)->date(new \DateTimeImmutable());
            if ($identity?->replyTo !== null) {
                $email->replyTo(new Address($identity->replyTo));
            }
            if ($ics !== null) {
                $email->attach($ics, 'rendez-vous.ics', 'text/calendar; method=PUBLISH; charset=UTF-8');
            }
            $id = sprintf('%s@%s', bin2hex(random_bytes(12)), substr(strrchr($account->getAddress(), '@') ?: '@localhost', 1));
            $email->getHeaders()->addIdHeader('Message-ID', $id);
            $this->mailer->send($account, $email);
        } catch (\Throwable $e) {
            $this->logger->warning('Message de sondage non envoyé : '.$e->getMessage());

            return null;
        }
        // La copie dans Envoyés ne doit pas faire croire que le message n'est pas parti.
        try {
            $this->factory->create($account)->append('Sent', $email->toString());
        } catch (\Throwable $e) {
            $this->logger->warning('Copie dans Envoyés impossible : '.$e->getMessage());
        }

        return $id; // sans chevrons ; la recherche accepte les deux formes (la synchro n'en garde pas)
    }
}
