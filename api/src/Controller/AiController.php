<?php

namespace App\Controller;

use App\Ai\AiProviderRegistry;
use App\Ai\ExternalAiProvider;
use App\Entity\AiCall;
use App\Entity\CalendarEvent;
use App\Entity\Identity;
use App\Entity\Mail;
use App\Entity\SharedMailbox;
use App\Entity\Suivi;
use App\Entity\User;
use App\Entity\UserSettings;
use App\Mail\MailboxReaderFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Suggestions de l'IA : elle propose et prépare, elle ne décide ni n'envoie (§5). */
final class AiController extends AbstractController
{
    private const MAX_REWRITE = 8000;
    private const NONE = ['availability' => null, 'event' => null, 'task' => null, 'suggestFollow' => false, 'summary' => null, 'fromModel' => []];

    public function __construct(private readonly EntityManagerInterface $em, private readonly AiProviderRegistry $registry, private readonly MailboxReaderFactory $factory)
    {
    }

    #[Route('/api/mails/{id}/hints', methods: ['GET'])]
    public function hints(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $mail = $this->em->find(Mail::class, $id);
        if ($mail === null || $mail->getOwner()?->getId() !== $user->getId()) {
            return new JsonResponse(['title' => 'Mail inconnu'], Response::HTTP_NOT_FOUND);
        }
        $settings = $this->settings($user);
        // L'IA est coupée, ou interdite sur cette boîte (confidentielle, RH) : aucune lecture du mail.
        if (!$mail->getAccount()->isAiAllowed() || ($mail->getSharedMailbox() !== null && !$mail->getSharedMailbox()->isAiEnabled()) || ($provider = $this->registry->for((string) $settings['aiMode'], $user)) === null || !$settings['aiSuggestTasks'] && !$settings['aiSuggestFollow']) {
            return new JsonResponse(self::NONE);
        }
        try {
            $body = $this->factory->create($mail->getAccount())->fetchBody($mail->getFolder(), $mail->getUid()) ?? '';
        } catch (\Throwable) {
            return new JsonResponse(['title' => 'Je n’ai pas pu lire ce message pour te faire des suggestions.'], Response::HTTP_BAD_GATEWAY);
        }
        // Agenda : uniquement des créneaux occupés (début/fin). Titres, lieux et participants ne sortent jamais d'ici.
        $busy = [];
        $qb = $this->em->createQueryBuilder()->select('e', 'c')->from(CalendarEvent::class, 'e')->join('e.calendar', 'c')->where('e.owner = :u AND e.end > :from')->setParameter('u', $user->getId())->setParameter('from', $mail->getDate());
        if (!$settings['includePersonalCalendar']) {
            $qb->andWhere('c.personal = false');
        }
        foreach ($qb->getQuery()->getResult() as $e) {
            $busy[] = ['start' => $e->getStart(), 'end' => $e->getEnd()];
        }
        // Un créneau déjà proposé à quelqu'un (provisoire, F-74) n'est pas reproposé.
        foreach ($this->em->getRepository(\App\Entity\SlotHold::class)->findBy(['owner' => $user]) as $h) {
            $busy[] = ['start' => $h->getStart(), 'end' => $h->getEnd()];
        }
        $a = $provider->analyse($mail->getSubject(), $body, $mail->getDate()->setTimezone(new \DateTimeZone((string) $settings['timezone'])), $busy);
        $out = $a->toArray();
        if (!$settings['aiSuggestTasks']) {
            $out['task'] = $out['event'] = $out['availability'] = $out['summary'] = null;
        }
        if (!$settings['aiSuggestFollow']) {
            $out['suggestFollow'] = false;
        }
        // Rien n'est dit « venu du modèle » pour un champ retiré par les réglages.
        $out['fromModel'] = array_values(array_filter($out['fromModel'], static fn (string $k) => !empty($out[$k])));
        $this->em->persist((new AiCall($provider->name(), 'mail-hints', sprintf('mail %s, objet de %d caractères, %d créneaux occupés', $mail->getId(), mb_strlen($mail->getSubject()), \count($busy)), $out, $this->byModel($provider)))->setOwner($user));
        $this->em->flush();

        return new JsonResponse($out);
    }

    /**
     * Suggestion pendant la rédaction (F-73) : le texte que l'utilisateur écrit demande-t-il une réponse « avant mardi » ? Une tâche proposée,
     * à valider : rien n'est créé tant qu'il ne coche pas. Seuls l'objet et le texte écrits sont analysés ; aucun agenda, aucune pièce jointe.
     */
    #[Route('/api/ai/compose-hints', methods: ['POST'])]
    public function composeHints(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $settings = $this->settings($user);
        $provider = $this->registry->for((string) $settings['aiMode'], $user);
        if ($provider === null || !$settings['aiSuggestTasks']) {
            return new JsonResponse(['task' => null]);
        }
        $in = json_decode($request->getContent(), true) ?: [];
        $subject = mb_substr((string) ($in['subject'] ?? ''), 0, 300);
        $body = mb_substr((string) ($in['body'] ?? ''), 0, 8000);
        if (mb_strlen(trim($body)) < 15) {
            return new JsonResponse(['task' => null]);
        }
        $a = $provider->analyse($subject, $body, new \DateTimeImmutable('now', new \DateTimeZone((string) $settings['timezone'])), []);
        $this->em->persist((new AiCall($provider->name(), 'compose-hints', sprintf('rédaction, objet de %d caractères', mb_strlen($subject)), ['task' => $a->task !== null], $this->byModel($provider)))->setOwner($user));
        $this->em->flush();

        return new JsonResponse(['task' => $a->task, 'ai' => \in_array('task', $a->fromModel, true)]);
    }

    /**
     * Reformulation d'un message que l'utilisateur rédige : une proposition, qu'il accepte ou non ; rien n'est envoyé ni enregistré.
     * Il faut un modèle de langage. Refusée si l'IA est coupée, ou interdite sur la boîte d'envoi ou celle du mail auquel on répond.
     */
    #[Route('/api/ai/rewrite', methods: ['POST'])]
    public function rewrite(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $in = json_decode($request->getContent(), true) ?: [];
        $text = trim(\is_string($in['text'] ?? null) ? $in['text'] : '');
        $intent = \is_string($in['intent'] ?? null) ? $in['intent'] : '';
        if (!isset(ExternalAiProvider::REWRITES[$intent])) {
            return new JsonResponse(['title' => 'Choisis ce que je dois faire du texte.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($text === '') {
            return new JsonResponse(['title' => 'Écris d’abord ton message, je le reformule ensuite.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        // Jamais tronqué en silence : la proposition remplace le texte entier.
        if (mb_strlen($text) > self::MAX_REWRITE) {
            return new JsonResponse(['title' => 'Ce texte est trop long pour être reformulé d’un coup (8 000 caractères au plus).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $provider = $this->registry->for((string) $this->settings($user)['aiMode'], $user);
        if ($provider === null) {
            return new JsonResponse(['title' => 'L’IA est coupée dans Réglages.'], Response::HTTP_FORBIDDEN);
        }
        $boxes = $this->boxesAllowAi($user, \is_string($in['identityId'] ?? null) ? $in['identityId'] : '', \is_string($in['mailId'] ?? null) ? $in['mailId'] : '');
        if ($boxes === null) {
            return new JsonResponse(['title' => 'Boîte ou mail inconnu'], Response::HTTP_NOT_FOUND);
        }
        if (!$boxes) {
            return new JsonResponse(['title' => 'L’IA est désactivée pour cette boîte.'], Response::HTTP_FORBIDDEN);
        }
        if (!$provider instanceof ExternalAiProvider) {
            return new JsonResponse(['title' => 'Pour reformuler, il me faut un modèle de langage, et aucun n’est branché. Tu peux en choisir un dans Réglages, ou le demander à ton administrateur.'], Response::HTTP_CONFLICT);
        }
        $out = $provider->rewrite($text, $intent);
        // Le texte est parti au modèle, qu'il ait bien répondu ou non : l'appel est journalisé, sans le contenu.
        $this->em->persist((new AiCall($provider->name(), 'rewrite', sprintf('rédaction, %d caractères, %s', mb_strlen($text), $intent), ['chars' => mb_strlen($out ?? '')], $this->byModel($provider)))->setOwner($user));
        $this->em->flush();
        if ($out === null) {
            return new JsonResponse(['title' => 'Je n’ai pas pu reformuler : le modèle ne répond pas comme prévu. Ton texte n’a pas changé, réessaie dans un instant.'], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse(['text' => $out, 'ai' => true]);
    }

    /** La boîte d'envoi et le mail d'origine acceptent-ils l'IA ? null : l'un des deux n'est pas à cet utilisateur. */
    private function boxesAllowAi(User $user, string $identityId, string $mailId): ?bool
    {
        $allowed = true;
        if (str_starts_with($identityId, 'shared:')) {
            $box = $this->em->find(SharedMailbox::class, substr($identityId, 7));
            if ($box === null || $box->memberOf($user) === null) {
                return null;
            }
            $allowed = $box->isAiEnabled();
        } elseif ($identityId !== '') {
            $identity = $this->em->find(Identity::class, $identityId);
            if ($identity === null || $identity->getOwner()->getId() !== $user->getId()) {
                return null;
            }
            $allowed = $identity->getAccount()->isAiAllowed();
        }
        if ($mailId !== '') {
            $mail = $this->em->find(Mail::class, $mailId);
            if ($mail === null || $mail->getOwner()?->getId() !== $user->getId()) {
                return null;
            }
            $allowed = $allowed && $mail->getAccount()->isAiAllowed() && ($mail->getSharedMailbox() === null || $mail->getSharedMailbox()->isAiEnabled());
        }

        return $allowed;
    }

    /** Brouillon de réponse à un mail : l'utilisateur choisit le ton et les créneaux, relit, puis envoie lui-même. */
    #[Route('/api/mails/{id}/reply-draft', methods: ['POST'])]
    public function replyDraft(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mail = $this->em->find(Mail::class, $id);
        if ($mail === null || $mail->getOwner()?->getId() !== $user->getId()) {
            return new JsonResponse(['title' => 'Mail inconnu'], Response::HTTP_NOT_FOUND);
        }
        $settings = $this->settings($user);
        $provider = $this->registry->for((string) $settings['aiMode'], $user);
        if ($provider === null || !$mail->getAccount()->isAiAllowed() || ($mail->getSharedMailbox() !== null && !$mail->getSharedMailbox()->isAiEnabled())) {
            return new JsonResponse(['title' => 'Le brouillon par l’IA est désactivé pour cette boîte.'], Response::HTTP_FORBIDDEN);
        }
        $in = json_decode($request->getContent(), true) ?: [];
        $tone = ($in['tone'] ?? 'warm') === 'short' ? 'short' : 'warm';
        $lines = array_values(array_filter(array_map(static fn ($l) => \is_string($l) ? mb_substr(trim($l), 0, 120) : '', (array) ($in['slots'] ?? [])), static fn ($l) => $l !== ''));
        $original = '';
        if ($provider instanceof \App\Ai\ExternalAiProvider) {
            try {
                $original = $this->factory->create($mail->getAccount())->fetchBody($mail->getFolder(), $mail->getUid()) ?? '';
            } catch (\Throwable) {
                $original = ''; // sans le texte d'origine, le brouillon reste possible
            }
        }
        $body = $provider->draftReply($mail->getFromName() ?: $mail->getFromAddress(), $mail->getSubject(), $user->getDisplayName(), (string) $settings['locale'], $tone, \array_slice($lines, 0, 8), $original);
        $this->em->persist((new AiCall($provider->name(), 'reply-draft', 'mail '.$mail->getId(), ['chars' => mb_strlen($body), 'slots' => \count($lines)], $this->byModel($provider)))->setOwner($user));
        $this->em->flush();

        return new JsonResponse(['body' => $body, 'ai' => $this->byModel($provider)]);
    }

    #[Route('/api/suivis/{id}/relance-draft', methods: ['POST'])]
    public function relanceDraft(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $s = $this->em->find(Suivi::class, $id);
        if ($s === null || $s->getOwner()?->getId() !== $user->getId()) {
            return new JsonResponse(['title' => 'Suivi inconnu'], Response::HTTP_NOT_FOUND);
        }
        $settings = $this->settings($user);
        $provider = $this->registry->for((string) $settings['aiMode'], $user);
        if ($provider === null || !$settings['aiDraftRelance']) {
            return new JsonResponse(['title' => 'Le brouillon par l’IA est désactivé dans Réglages.'], Response::HTTP_FORBIDDEN);
        }
        $body = $provider->draftRelance($s->getContact(), $s->getSubject(), $user->getDisplayName(), (string) $settings['locale']);
        $this->em->persist((new AiCall($provider->name(), 'relance-draft', 'suivi '.$s->getId(), ['chars' => mb_strlen($body)], $this->byModel($provider)))->setOwner($user));
        $this->em->flush();

        return new JsonResponse(['body' => $body, 'ai' => $this->byModel($provider)]);
    }

    /** « IA » seulement quand un modèle a réellement écrit : des règles locales ne sont pas de l'IA. */
    private function byModel(\App\Ai\AiProvider $provider): bool
    {
        return $provider instanceof \App\Ai\ExternalAiProvider && $provider->answeredByModel();
    }

    /** @return array<string, scalar> */
    private function settings(User $user): array
    {
        return ($this->em->getRepository(UserSettings::class)->findOneBy(['owner' => $user]) ?? new UserSettings($user))->all();
    }
}
