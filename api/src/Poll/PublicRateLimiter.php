<?php

namespace App\Poll;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Limite de débit des pages ouvertes sans connexion (F-98), par fenêtre fixe. Les seuils par adresse sont larges : une autre instance
 * d'Oscar (F-99) ou un établissement derrière une seule adresse y passent pour tous leurs utilisateurs.
 */
final class PublicRateLimiter
{
    public function __construct(private readonly CacheItemPoolInterface $cache)
    {
    }

    /** @throws PublicRateLimited quand la limite de la fenêtre est dépassée */
    public function hit(string $bucket, string $who, int $limit, int $seconds): void
    {
        $now = time();
        $window = intdiv($now, $seconds);
        $item = $this->cache->getItem('rate_'.sha1($bucket.'|'.$who.'|'.$window));
        $count = (int) $item->get() + 1;
        $this->cache->save($item->set($count)->expiresAfter($seconds));
        if ($count > $limit) {
            throw new PublicRateLimited(($window + 1) * $seconds - $now);
        }
    }
}
