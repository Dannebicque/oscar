<?php

namespace App\Poll;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Parle aux pages publiques d'une autre instance d'Oscar (F-99). L'adresse vient d'un lien reçu par mail, donc d'une donnée non fiable :
 * https seulement et jamais de réseau interne en production, aucune redirection, réponse bornée et revalidée champ par champ.
 */
final class RemotePollClient
{
    private const MAX_BYTES = 512 * 1024;

    public function __construct(private readonly HttpClientInterface $http, #[Autowire('%kernel.environment%')] private readonly string $env)
    {
    }

    /** @return ?array{origin: string, token: string} */
    public function parseLink(string $link): ?array
    {
        $scheme = $this->env === 'prod' ? 'https' : 'https?';

        return preg_match('~^('.$scheme.'://[a-z0-9.\-]+(?::\d{1,5})?)/repondre#t=([0-9a-f]{64})$~i', trim($link), $m) && \strlen($m[1]) <= 300
            ? ['origin' => strtolower($m[1]), 'token' => $m[2]]
            : null;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return ?array<string, mixed> la vue validée ; null si le lien ne mène plus à rien
     *
     * @throws PollProblem instance injoignable, réponse illisible ou refus
     */
    public function call(string $origin, string $path, array $body): ?array
    {
        $client = $this->env === 'prod' ? new NoPrivateNetworkHttpClient($this->http) : $this->http;
        try {
            $response = $client->request('POST', $origin.'/api/public/poll'.$path, [
                'json' => $body, 'headers' => ['Accept' => 'application/json'], 'timeout' => 10, 'max_duration' => 15, 'max_redirects' => 0,
                'on_progress' => static function (int $now): void {
                    if ($now > self::MAX_BYTES) {
                        throw new \RuntimeException('Réponse trop grosse.');
                    }
                },
            ]);
            $status = $response->getStatusCode();
            $text = $response->getContent(false);
        } catch (\Throwable) {
            throw new PollProblem(502, 'L’autre instance ne répond pas. Réessaie dans un instant.');
        }
        if ($status === 404) {
            return null;
        }
        $data = \strlen($text) <= self::MAX_BYTES ? json_decode($text, true, 16) : null;
        if ($status === 409 || $status === 422 || $status === 429) {
            $title = \is_array($data) && \is_string($data['title'] ?? null) ? mb_substr(strip_tags($data['title']), 0, 200) : '';
            throw new PollProblem($status, $title !== '' ? $title : 'L’autre instance a refusé la réponse.');
        }
        $view = $status === 200 && \is_array($data) ? $this->clean($data) : null;

        return $view ?? throw new PollProblem(502, 'L’autre instance a répondu quelque chose que je ne sais pas lire.');
    }

    /** @param array<string, mixed> $d @return ?array<string, mixed> */
    private function clean(array $d): ?array
    {
        $text = static fn (mixed $v, int $max): string => \is_string($v) ? mb_substr(strip_tags($v), 0, $max) : '';
        $date = static function (mixed $v): ?string {
            try {
                return \is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $v) ? (new \DateTimeImmutable($v))->format(\DATE_ATOM) : null;
            } catch (\Exception) {
                return null;
            }
        };
        $answer = static fn (mixed $v): ?string => \in_array($v, ['yes', 'maybe', 'no'], true) ? $v : null;
        $id = static fn (mixed $v): bool => \is_string($v) && preg_match('/^[0-9a-f-]{36}$/', $v) === 1;
        if (!\in_array($d['mode'] ?? null, ['vote', 'booking'], true) || !\in_array($d['status'] ?? null, ['open', 'closed', 'cancelled'], true) || !\is_array($d['slots'] ?? null) || \count($d['slots']) > 200) {
            return null;
        }
        $slots = [];
        foreach ($d['slots'] as $s) {
            if (!\is_array($s) || !$id($s['id'] ?? null) || ($start = $date($s['start'] ?? null)) === null || ($end = $date($s['end'] ?? null)) === null || $end <= $start) {
                return null;
            }
            $row = ['id' => $s['id'], 'start' => $start, 'end' => $end, 'available' => ($s['available'] ?? false) === true, 'mine' => ($s['mine'] ?? false) === true];
            foreach (['yes', 'maybe', 'no'] as $k) {
                if (\is_int($s[$k] ?? null)) {
                    $row[$k] = $s[$k];
                }
            }
            $slots[] = $row;
        }
        $known = array_column($slots, 'id');
        $me = \is_array($d['me'] ?? null) ? $d['me'] : [];
        $answers = [];
        foreach (\is_array($me['answers'] ?? null) ? $me['answers'] : [] as $k => $v) {
            if (\in_array($k, $known, true) && $answer($v) !== null) {
                $answers[$k] = $v;
            }
        }

        return [
            'title' => $text($d['title'] ?? null, 200), 'description' => $text($d['description'] ?? null, 5000), 'location' => $text($d['location'] ?? null, 300),
            'organizer' => $text($d['organizer'] ?? null, 160), 'mode' => $d['mode'], 'status' => $d['status'], 'visibility' => 'hidden',
            'chosenSlotId' => \in_array($d['chosenSlotId'] ?? null, $known, true) ? $d['chosenSlotId'] : null,
            'deadline' => $date($d['deadline'] ?? null), 'accepting' => ($d['accepting'] ?? false) === true,
            'me' => ['name' => $text($me['name'] ?? null, 160), 'answers' => $answers, 'comment' => $text($me['comment'] ?? null, 500), 'respondedAt' => $date($me['respondedAt'] ?? null)],
            'slots' => $slots, 'ics' => null,
        ];
    }
}
