<?php

namespace App\Controller;

use App\Ai\AiProviderRegistry;
use App\Ai\ExternalAiProvider;
use App\Entity\AiCall;
use App\Entity\CalendarAccount;
use App\Entity\MailAccount;
use App\Entity\Poll;
use App\Entity\PollInvitee;
use App\Entity\PollSlot;
use App\Entity\User;
use App\Entity\UserSettings;
use App\Poll\BusyReader;
use App\Poll\PollCalendar;
use App\Poll\PollGate;
use App\Poll\PollMailer;
use App\Poll\PollProblem;
use App\Poll\PollView;
use App\Poll\SlotCriteria;
use App\Poll\SlotGenerator;
use App\Poll\SlotPhraseParser;
use App\Security\CredentialVault;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/** Sondages de l'organisateur (F-90 à F-94) : proposer des créneaux, préparer, envoyer, suivre, décider. Chacun ne voit que les siens. */
final class PollController extends AbstractController
{
    private const MAX_INVITEES = 100;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PollGate $gate,
        private readonly PollCalendar $calendar,
        private readonly PollMailer $mailer,
        private readonly PollView $view,
        private readonly CredentialVault $vault,
    ) {
    }

    /** Propose des créneaux libres à partir d'une phrase, ou de critères corrigés à la main. Ne crée rien. */
    #[Route('/api/polls/suggest', methods: ['POST'])]
    public function suggest(Request $r, #[CurrentUser] User $user, SlotPhraseParser $parser, SlotGenerator $generator, BusyReader $busy, AiProviderRegistry $registry): JsonResponse
    {
        $this->gate->check();
        $in = $r->toArray();
        $settings = ($this->em->getRepository(UserSettings::class)->findOneBy(['owner' => $user]) ?? new UserSettings($user))->all();
        $now = new \DateTimeImmutable('now', new \DateTimeZone((string) $settings['timezone']));
        $sentence = mb_substr(trim(\is_string($in['sentence'] ?? null) ? $in['sentence'] : ''), 0, 500);
        $byModel = false;
        $assumed = [];
        if ($sentence !== '') {
            $local = $parser->parse($sentence, $now);
            $assumed = $local['assumed'];
            $criteria = SlotCriteria::clean($local, $local);
            $provider = $registry->for((string) $settings['aiMode'], $user);
            if ($provider instanceof ExternalAiProvider && ($raw = $provider->slotCriteria($sentence, $now)) !== null) {
                // Seule la phrase est partie : aucun agenda. Chaque champ est validé, le reste vient de la lecture locale.
                $criteria = SlotCriteria::clean($raw, $criteria);
                $byModel = true;
                $assumed = array_values(array_filter($assumed, static fn (string $k) => !isset($raw[['duration' => 'duration', 'period' => 'from', 'hours' => 'ranges'][$k]])));
                $this->em->persist((new AiCall($provider->name(), 'poll-slots', sprintf('phrase de %d caractères', mb_strlen($sentence)), ['criteria' => true], true))->setOwner($user));
                $this->em->flush();
            }
        } elseif (\is_array($in['criteria'] ?? null)) {
            $criteria = SlotCriteria::clean($in['criteria'], $parser->parse('', $now));
        } else {
            return $this->problem422('Dis-moi quels créneaux chercher.', 'sentence');
        }
        $result = $generator->generate($criteria, $busy->busy($user, $now), $now);

        return new JsonResponse(['criteria' => $criteria, 'assumed' => $assumed, 'ai' => $byModel] + $result);
    }

    #[Route('/api/polls', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $this->gate->check();
        $polls = $this->em->getRepository(Poll::class)->findBy(['owner' => $user], ['createdAt' => 'DESC', 'id' => 'DESC']);

        return new JsonResponse(array_map($this->view->organizer(...), $polls));
    }

    #[Route('/api/polls', methods: ['POST'])]
    public function create(Request $r, #[CurrentUser] User $user): JsonResponse
    {
        $this->gate->check();

        return $this->save(new Poll($user), $r->toArray(), $user, Response::HTTP_CREATED);
    }

    #[Route('/api/polls/{id}', methods: ['PUT'])]
    public function update(string $id, Request $r, #[CurrentUser] User $user): JsonResponse
    {
        $poll = $this->mine($id, $user);
        if ($poll->getStatus() !== Poll::DRAFT) {
            return $this->conflict('Ce sondage est déjà parti : il ne se réécrit plus.');
        }

        return $this->save($poll, $r->toArray(), $user, Response::HTTP_OK);
    }

    #[Route('/api/polls/{id}', methods: ['GET'])]
    public function show(string $id, #[CurrentUser] User $user): JsonResponse
    {
        return new JsonResponse($this->view->organizer($this->mine($id, $user)));
    }

    #[Route('/api/polls/{id}', methods: ['DELETE'])]
    public function delete(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $poll = $this->mine($id, $user);
        if ($poll->getStatus() === Poll::OPEN) {
            return $this->conflict('Clos ou annule ce sondage avant de le supprimer.');
        }
        // Un créneau provisoire encore dans un agenda ne doit pas devenir orphelin.
        if ($this->calendar->reconcile($poll) > 0) {
            return $this->conflict('Le serveur d’agenda ne répond pas : des créneaux y sont encore. Réessaie dans un instant.');
        }
        $this->em->remove($poll);
        $this->em->flush();

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /** Pré-réserve les créneaux puis envoie les invitations. Si rien ne part, rien n'est réservé. */
    #[Route('/api/polls/{id}/send', methods: ['POST'])]
    public function send(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $poll = $this->mine($id, $user);
        if ($poll->getCalendar() === null || $poll->getMailAccount() === null) {
            return $this->problem422('Choisis un agenda et une messagerie.', 'calendarId');
        }
        $future = $poll->getSlots()->exists(static fn (int $k, PollSlot $s) => $s->getStart() > new \DateTimeImmutable());
        if (!$future || $poll->getInvitees()->isEmpty()) {
            return $this->problem422('Il faut au moins un créneau à venir et un destinataire.', $future ? 'invitees' : 'slots');
        }
        // Passage atomique de brouillon à ouvert : un double clic n'envoie pas deux fois.
        $moved = $this->em->createQuery('UPDATE '.Poll::class.' p SET p.status = :open WHERE p.id = :id AND p.status = :draft')
            ->setParameter('open', Poll::OPEN)->setParameter('draft', Poll::DRAFT)->setParameter('id', $poll->getId())->execute();
        if ($moved === 0) {
            return $this->conflict('Ce sondage est déjà parti.');
        }
        $poll->setStatus(Poll::OPEN);
        if ($this->calendar->reconcile($poll) > 0) {
            $this->revert($poll);

            return new JsonResponse(['title' => 'Le serveur d’agenda a refusé les créneaux. Rien n’est parti, réessaie dans un instant.'], Response::HTTP_BAD_GATEWAY);
        }
        $failed = $this->invite($poll->getInvitees()->toArray());
        if (\count($failed) === $poll->getInvitees()->count()) {
            $this->revert($poll);

            return new JsonResponse(['title' => 'Aucun message n’est parti : le serveur d’envoi ne répond pas. Rien n’est réservé, réessaie dans un instant.'], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse(['poll' => $this->view->organizer($poll), 'failed' => $failed]);
    }

    #[Route('/api/polls/{id}/invitees', methods: ['POST'])]
    public function addInvitees(string $id, Request $r, #[CurrentUser] User $user): JsonResponse
    {
        $poll = $this->mine($id, $user);
        if ($poll->getStatus() !== Poll::OPEN) {
            return $this->conflict('Ce sondage n’est pas ouvert.');
        }
        $known = array_map(static fn (PollInvitee $i) => $i->getEmail(), $poll->getInvitees()->toArray());
        $people = $this->people($r->toArray()['invitees'] ?? null);
        if ($people === null) {
            return $this->problem422('Vérifie les adresses des destinataires.', 'invitees');
        }
        $new = array_diff_key($people, array_flip($known));
        if ($new === [] || \count($known) + \count($new) > self::MAX_INVITEES) {
            return $this->problem422($new === [] ? 'Ces personnes sont déjà invitées.' : sprintf('Pas plus de %d destinataires.', self::MAX_INVITEES), 'invitees');
        }
        $added = [];
        foreach ($new as $email => $name) {
            $added[] = $this->newInvitee($poll, $email, $name);
        }
        $this->em->flush();
        $failed = $this->invite($added);

        return new JsonResponse(['poll' => $this->view->organizer($poll), 'failed' => $failed]);
    }

    #[Route('/api/polls/{id}/invitees/{inviteeId}/resend', methods: ['POST'])]
    public function resend(string $id, string $inviteeId, #[CurrentUser] User $user): JsonResponse
    {
        $poll = $this->mine($id, $user);
        $invitee = $poll->getInvitees()->findFirst(static fn (int $k, PollInvitee $i) => $i->getId() === $inviteeId);
        if ($invitee === null) {
            return new JsonResponse(['title' => 'Destinataire inconnu.'], Response::HTTP_NOT_FOUND);
        }
        if ($poll->getStatus() !== Poll::OPEN) {
            return $this->conflict('Ce sondage n’est pas ouvert.');
        }
        if ($this->invite([$invitee]) !== []) {
            return new JsonResponse(['title' => 'Le message n’est pas parti : le serveur d’envoi ne répond pas.'], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse(['poll' => $this->view->organizer($poll), 'failed' => []]);
    }

    /** Vote : retenir une date. Les autres créneaux sont libérés ; prévenir les invités reste une case cochée. */
    #[Route('/api/polls/{id}/choose', methods: ['POST'])]
    public function choose(string $id, Request $r, #[CurrentUser] User $user): JsonResponse
    {
        $poll = $this->mine($id, $user);
        $in = $r->toArray();
        $slot = $poll->slot((string) ($in['slotId'] ?? ''));
        if ($poll->isBooking() || $poll->getStatus() !== Poll::OPEN || $slot === null) {
            return $this->conflict('Il n’y a pas de date à retenir ici.');
        }
        $poll->setStatus(Poll::CLOSED)->setChosenSlotId($slot->getId());
        $this->em->flush();
        $calendarFailures = $this->calendar->reconcile($poll);
        $failed = [];
        if (($in['notify'] ?? false) === true) {
            foreach ($poll->getInvitees() as $i) {
                if (!$this->mailer->decision($i, $slot)) {
                    $failed[] = $i->getEmail();
                }
            }
        }

        return new JsonResponse(['poll' => $this->view->organizer($poll), 'failed' => $failed, 'calendarFailures' => $calendarFailures]);
    }

    /** Clore : plus de réponses ; les créneaux restés libres quittent l'agenda, les réservations restent. */
    #[Route('/api/polls/{id}/close', methods: ['POST'])]
    public function close(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $poll = $this->mine($id, $user);
        if ($poll->getStatus() !== Poll::OPEN) {
            return $this->conflict('Ce sondage n’est pas ouvert.');
        }
        $poll->setStatus(Poll::CLOSED);
        $this->em->flush();

        return new JsonResponse(['poll' => $this->view->organizer($poll), 'failed' => [], 'calendarFailures' => $this->calendar->reconcile($poll)]);
    }

    #[Route('/api/polls/{id}/cancel', methods: ['POST'])]
    public function cancel(string $id, Request $r, #[CurrentUser] User $user): JsonResponse
    {
        $poll = $this->mine($id, $user);
        if (!\in_array($poll->getStatus(), [Poll::OPEN, Poll::CLOSED], true)) {
            return $this->conflict('Il n’y a rien à annuler.');
        }
        $poll->setStatus(Poll::CANCELLED);
        $this->em->flush();
        $calendarFailures = $this->calendar->reconcile($poll);
        $failed = [];
        if (($r->toArray()['notify'] ?? false) === true) {
            foreach ($poll->getInvitees() as $i) {
                if ($i->getSentAt() !== null && !$this->mailer->cancellation($i)) {
                    $failed[] = $i->getEmail();
                }
            }
        }

        return new JsonResponse(['poll' => $this->view->organizer($poll), 'failed' => $failed, 'calendarFailures' => $calendarFailures]);
    }

    /** Poser, repousser ou retirer la date limite d'un sondage ouvert. */
    #[Route('/api/polls/{id}/deadline', methods: ['POST'])]
    public function setDeadline(string $id, Request $r, #[CurrentUser] User $user): JsonResponse
    {
        $poll = $this->mine($id, $user);
        if ($poll->getStatus() !== Poll::OPEN) {
            return $this->conflict('Ce sondage n’est pas ouvert.');
        }
        $deadline = $this->deadline($r->toArray()['deadline'] ?? null);
        if ($deadline === false) {
            return $this->problem422('La date limite doit être à venir.', 'deadline');
        }
        $poll->setDeadline($deadline);
        $this->em->flush();

        return new JsonResponse(['poll' => $this->view->organizer($poll), 'failed' => []]);
    }

    /** Relancer les non-répondants cochés un à un (F-97) : jamais de relance automatique, une par jour et trois au plus par personne. */
    #[Route('/api/polls/{id}/remind', methods: ['POST'])]
    public function remind(string $id, Request $r, #[CurrentUser] User $user): JsonResponse
    {
        $poll = $this->mine($id, $user);
        if (!$poll->isAccepting()) {
            return $this->conflict('Ce sondage n’accepte plus de réponses : rien à relancer.');
        }
        $in = $r->toArray();
        $note = trim(\is_string($in['message'] ?? null) ? $in['message'] : '');
        $ids = array_values(array_unique(array_filter(\is_array($in['inviteeIds'] ?? null) ? $in['inviteeIds'] : [], 'is_string')));
        if ($ids === [] || mb_strlen($note) > 5000) {
            return $this->problem422($ids === [] ? 'Coche au moins une relance.' : 'Ton message est trop long.', $ids === [] ? 'inviteeIds' : 'message');
        }
        $now = new \DateTimeImmutable();
        $chosen = $poll->getInvitees()->filter(static fn (PollInvitee $i) => \in_array($i->getId(), $ids, true) && $i->canBeReminded($now))->toArray();
        // Tout ou rien : une personne cochée qui ne peut plus être relancée, et on le dit avant d'écrire à qui que ce soit.
        if (\count($chosen) !== \count($ids)) {
            return $this->conflict('La liste a changé : quelqu’un a répondu ou vient d’être relancé. Relis-la.');
        }
        $failed = [];
        foreach ($chosen as $i) {
            if (!$this->mailer->reminder($i, $note)) {
                $failed[] = $i->getEmail();
            }
            $this->em->flush();
        }
        if (\count($failed) === \count($chosen)) {
            return new JsonResponse(['title' => 'Aucune relance n’est partie : le serveur d’envoi ne répond pas.'], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse(['poll' => $this->view->organizer($poll), 'failed' => $failed]);
    }

    /** Retenter ce que le serveur d'agenda a refusé. */
    #[Route('/api/polls/{id}/calendar', methods: ['POST'])]
    public function syncCalendar(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $poll = $this->mine($id, $user);

        return new JsonResponse(['poll' => $this->view->organizer($poll), 'failed' => [], 'calendarFailures' => $this->calendar->reconcile($poll)]);
    }

    private function revert(Poll $poll): void
    {
        $poll->setStatus(Poll::DRAFT);
        $this->em->flush();
        $this->calendar->reconcile($poll);
    }

    /**
     * @param list<PollInvitee> $invitees
     *
     * @return list<string> les adresses à qui le message n'est pas parti
     */
    private function invite(array $invitees): array
    {
        $failed = [];
        foreach ($invitees as $i) {
            if (!$this->mailer->invite($i)) {
                $failed[] = $i->getEmail();
            }
            $this->em->flush(); // chaque envoi réussi est noté tout de suite
        }

        return $failed;
    }

    private function newInvitee(Poll $poll, string $email, string $name): PollInvitee
    {
        $token = bin2hex(random_bytes(32));
        $invitee = new PollInvitee($poll, $email, $name, hash('sha256', $token), $this->vault->encrypt($token));
        $poll->getInvitees()->add($invitee);
        $this->em->persist($invitee);

        return $invitee;
    }

    /** @return ?array<string, string> adresse => nom, ou null si une adresse est invalide */
    private function people(mixed $in): ?array
    {
        $out = [];
        foreach (\is_array($in) ? $in : [] as $p) {
            $email = mb_strtolower(trim((string) (\is_array($p) ? ($p['email'] ?? '') : $p)));
            if (!filter_var($email, \FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
                return null;
            }
            $name = trim(preg_replace('/[\r\n<>"]+/', ' ', (string) (\is_array($p) ? ($p['name'] ?? '') : '')) ?? '');
            $out[$email] = mb_substr($name !== '' ? $name : ucwords(str_replace(['.', '_', '-'], ' ', explode('@', $email)[0])), 0, 160);
        }

        return $out;
    }

    /** @param array<string, mixed> $in */
    private function save(Poll $poll, array $in, User $user, int $status): JsonResponse
    {
        $text = static fn (string $k) => trim(\is_string($in[$k] ?? null) ? $in[$k] : '');
        $title = $text('title');
        if ($title === '' || mb_strlen($title) > 200 || preg_match('/[\r\n]/', $title)) {
            return $this->problem422('Donne un titre, sur une ligne.', 'title');
        }
        if (mb_strlen($text('description')) > 5000 || mb_strlen($text('message')) > 5000 || mb_strlen($text('location')) > 300) {
            return $this->problem422('Un des textes est trop long.', 'description');
        }
        $mode = ($in['mode'] ?? '') === Poll::BOOKING ? Poll::BOOKING : Poll::VOTE;
        $visibility = \in_array($in['visibility'] ?? null, Poll::VISIBILITIES, true) ? $in['visibility'] : 'hidden';
        $calendar = Uuid::isValid($text('calendarId')) ? $this->em->find(CalendarAccount::class, $text('calendarId')) : null;
        if ($calendar === null || $calendar->getOwner()?->getId() !== $user->getId()) {
            return $this->problem422('Choisis un de tes agendas.', 'calendarId');
        }
        $mail = Uuid::isValid($text('mailAccountId')) ? $this->em->find(MailAccount::class, $text('mailAccountId')) : null;
        if ($mail === null || $mail->getOwner()?->getId() !== $user->getId()) {
            return $this->problem422('Choisis une de tes messageries.', 'mailAccountId');
        }
        $deadline = $this->deadline($in['deadline'] ?? null);
        if ($deadline === false) {
            return $this->problem422('La date limite doit être à venir.', 'deadline');
        }
        $slots = $this->slots($in['slots'] ?? null);
        if ($slots === null) {
            return $this->problem422(sprintf('Garde entre 1 et %d créneaux à venir, la fin après le début.', SlotGenerator::MAX_SLOTS), 'slots');
        }
        $people = $this->people($in['invitees'] ?? null);
        if ($people === null || \count($people) > self::MAX_INVITEES) {
            return $this->problem422(sprintf('Vérifie les adresses (%d au plus).', self::MAX_INVITEES), 'invitees');
        }
        $poll->describe($title, $text('description'), $text('location'), $text('message'), $mode, $visibility, $calendar, $mail)->setDeadline($deadline);
        // Un brouillon se réécrit en entier ; rien n'en est encore sorti.
        if ($status === Response::HTTP_OK) {
            $poll->getSlots()->clear();
            $poll->getInvitees()->clear();
            $this->em->flush();
        }
        foreach ($slots as [$start, $end]) {
            $slot = new PollSlot($poll, $start, $end);
            $poll->getSlots()->add($slot);
        }
        foreach ($people as $email => $name) {
            $this->newInvitee($poll, $email, $name);
        }
        $this->em->persist($poll);
        $this->em->flush();

        return new JsonResponse($this->view->organizer($poll), $status);
    }

    /** @return ?list<array{\DateTimeImmutable, \DateTimeImmutable}> en UTC, sans doublon, dans l'ordre */
    private function slots(mixed $in): ?array
    {
        $out = [];
        $utc = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable();
        foreach (\is_array($in) ? $in : [] as $s) {
            if (!\is_array($s) || !\is_string($s['start'] ?? null) || !\is_string($s['end'] ?? null)) {
                return null;
            }
            try {
                $start = (new \DateTimeImmutable($s['start']))->setTimezone($utc);
                $end = (new \DateTimeImmutable($s['end']))->setTimezone($utc);
            } catch (\Exception) {
                return null;
            }
            if ($end <= $start || $start <= $now || $end > $start->modify('+24 hours') || $start > $now->modify('+2 years')) {
                return null;
            }
            $out[$start->format('c').$end->format('c')] = [$start, $end];
        }
        ksort($out);

        return $out === [] || \count($out) > SlotGenerator::MAX_SLOTS ? null : array_values($out);
    }

    /** @return \DateTimeImmutable|false|null null : pas de date limite ; false : valeur refusée */
    private function deadline(mixed $in): \DateTimeImmutable|false|null
    {
        if ($in === null || $in === '') {
            return null;
        }
        try {
            $d = \is_string($in) ? (new \DateTimeImmutable($in))->setTimezone(new \DateTimeZone('UTC')) : null;
        } catch (\Exception) {
            return false;
        }
        $now = new \DateTimeImmutable();

        return $d !== null && $d > $now && $d < $now->modify('+2 years') ? $d : false;
    }

    private function mine(string $id, User $user): Poll
    {
        $this->gate->check();
        $poll = Uuid::isValid($id) ? $this->em->find(Poll::class, $id) : null;
        if ($poll === null || $poll->getOwner()->getId() !== $user->getId()) {
            throw new PollProblem(404, 'Sondage inconnu.');
        }

        return $poll;
    }

    private function conflict(string $message): JsonResponse
    {
        return new JsonResponse(['title' => $message], Response::HTTP_CONFLICT);
    }

    private function problem422(string $message, string $field): JsonResponse
    {
        return new JsonResponse(['title' => $message, 'field' => $field], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
