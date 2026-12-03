<?php

namespace App\Controller;

use App\Entity\CalendarAccount;
use App\Entity\PollSubscription;
use App\Entity\User;
use App\Poll\BusyReader;
use App\Poll\PollGate;
use App\Poll\PollProblem;
use App\Poll\PollSubscriptions;
use App\Poll\RemotePollClient;
use App\Security\CredentialVault;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/** Sondages d'autres instances d'Oscar (F-99) : ajoutés à partir du lien reçu, sur un clic ; rien n'est contacté sans lui. */
final class PollSubscriptionController extends AbstractController
{
    private const MAX = 100;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PollGate $gate,
        private readonly PollSubscriptions $subscriptions,
        private readonly BusyReader $busy,
    ) {
    }

    #[Route('/api/poll-subscriptions', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $this->gate->check();
        $rows = $this->em->getRepository(PollSubscription::class)->findBy(['owner' => $user], ['id' => 'DESC']);

        return new JsonResponse(array_map(fn (PollSubscription $s) => $this->present($s), $rows));
    }

    #[Route('/api/poll-subscriptions', methods: ['POST'])]
    public function add(Request $r, #[CurrentUser] User $user, RemotePollClient $remote, CredentialVault $vault, #[Autowire('%env(FRONT_URL)%')] string $frontUrl): JsonResponse
    {
        $this->gate->check();
        $link = $r->toArray()['link'] ?? null;
        $parsed = \is_string($link) ? $remote->parseLink($link) : null;
        if ($parsed === null) {
            throw new PollProblem(422, 'Ce n’est pas un lien de sondage Oscar.');
        }
        if ($parsed['origin'] === strtolower(rtrim($frontUrl, '/'))) {
            throw new PollProblem(422, 'Ce sondage vient de ton propre Oscar : il apparaît dans « Reçus » quand son mail est dans ta messagerie.');
        }
        $hash = hash('sha256', $parsed['token']);
        $repo = $this->em->getRepository(PollSubscription::class);
        $s = $repo->findOneBy(['owner' => $user, 'tokenHash' => $hash]);
        if ($s === null) {
            if ($repo->count(['owner' => $user]) >= self::MAX) {
                throw new PollProblem(422, 'Tu suis déjà beaucoup de sondages : retires-en un.');
            }
            $s = new PollSubscription($user, $parsed['origin'], $hash, $vault->encrypt($parsed['token']));
            $this->em->persist($s);
        }
        $this->subscriptions->refresh($s); // rien n'est gardé si l'autre instance ne répond pas
        if ($s->isGone()) {
            $this->em->remove($s);
            $this->em->flush();
            throw new PollProblem(404, 'Ce lien ne mène à aucun sondage.');
        }

        return new JsonResponse($this->present($s), Response::HTTP_CREATED);
    }

    #[Route('/api/poll-subscriptions/{id}/refresh', methods: ['POST'])]
    public function refresh(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $s = $this->mine($id, $user);
        $this->subscriptions->refresh($s);

        return new JsonResponse($this->present($s));
    }

    #[Route('/api/poll-subscriptions/{id}/respond', methods: ['POST'])]
    public function respond(string $id, Request $r, #[CurrentUser] User $user): JsonResponse
    {
        $s = $this->mine($id, $user);
        $in = $r->toArray();
        $calendar = null;
        if (($in['calendarId'] ?? null) !== null && $in['calendarId'] !== '') {
            $calendar = Uuid::isValid((string) $in['calendarId']) ? $this->em->find(CalendarAccount::class, (string) $in['calendarId']) : null;
            if ($calendar === null || $calendar->getOwner()?->getId() !== $user->getId()) {
                throw new PollProblem(404, 'Agenda inconnu.');
            }
        }
        $before = $s->getHoldCalendar();
        $s->setHoldCalendar($calendar);
        try {
            $this->subscriptions->respond($s, $in);
        } catch (PollProblem $e) {
            $s->setHoldCalendar($before);
            throw $e;
        }

        return new JsonResponse($this->present($s));
    }

    #[Route('/api/poll-subscriptions/{id}', methods: ['DELETE'])]
    public function forget(string $id, #[CurrentUser] User $user): JsonResponse
    {
        if (!$this->subscriptions->forget($this->mine($id, $user))) {
            throw new PollProblem(409, 'Le serveur d’agenda ne répond pas : des créneaux y sont encore. Réessaie dans un instant.');
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    private function mine(string $id, User $user): PollSubscription
    {
        $this->gate->check();
        $s = Uuid::isValid($id) ? $this->em->find(PollSubscription::class, $id) : null;

        return $s !== null && $s->getOwner()->getId() === $user->getId() ? $s : throw new PollProblem(404, 'Sondage inconnu.');
    }

    /** @return array<string, mixed> la vue d'invité, l'instance d'origine, et mes conflits calculés ici */
    private function present(PollSubscription $s): array
    {
        $view = $s->getSnapshot();
        $busy = $this->busy->busy($s->getOwner(), new \DateTimeImmutable('-1 day'), array_column($s->getHolds(), 'uid'));
        foreach ($view['slots'] as &$slot) {
            $start = new \DateTimeImmutable($slot['start']);
            $end = new \DateTimeImmutable($slot['end']);
            $slot['conflict'] = array_any($busy, static fn (array $b) => $b['start'] < $end && $b['end'] > $start);
        }
        unset($slot);
        $view['me']['answers'] = (object) $view['me']['answers'];

        return [
            'id' => $s->getId(), 'holdCalendarId' => $s->getHoldCalendar()?->getId(), 'host' => (string) parse_url($s->getOrigin(), \PHP_URL_HOST),
            'gone' => $s->isGone(), 'fetchedAt' => $s->getFetchedAt()->format(\DATE_ATOM),
        ] + $view;
    }
}
