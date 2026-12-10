<?php

namespace App\Mail;

/**
 * Échec du test de connexion IMAP, avec l'étape en cause : dire à l'utilisateur quoi vérifier plutôt qu'un « connexion impossible » unique.
 * Étapes : `connect` (serveur injoignable ou chiffrement qui ne s'établit pas), `certificate`, `login`, `inbox`.
 */
final class ImapProbeFailed extends \RuntimeException
{
    public function __construct(public readonly string $step, \Throwable $previous)
    {
        parent::__construct($step, 0, $previous);
    }

    public static function fromConnect(\Throwable $e): self
    {
        if (!$e instanceof \Webklex\PHPIMAP\Exceptions\ConnectionFailedException) {
            return new self('login', $e);
        }
        $why = '';
        for ($p = $e; $p !== null; $p = $p->getPrevious()) {
            $why .= ' '.$p->getMessage();
        }

        return new self(str_contains(strtolower($why), 'certificate') ? 'certificate' : 'connect', $e);
    }

    public function userMessage(): string
    {
        return match ($this->step) {
            'certificate' => 'Réception : le certificat du serveur n’est pas reconnu. Vérifie l’adresse du serveur ; si elle est juste, ton service informatique saura pourquoi.',
            'login' => 'Réception : le serveur refuse l’identifiant ou le mot de passe. Vérifie-les, majuscules comprises.',
            'inbox' => 'Réception : connecté, mais la boîte de réception ne s’ouvre pas. Réessaie dans un instant.',
            default => 'Réception : je n’arrive pas à joindre le serveur. Vérifie l’adresse, le port et le chiffrement (SSL sur 993, STARTTLS sur 143).',
        };
    }

    /** Ce qu'on journalise : la chaîne des erreurs, sans le mot de passe s'il y apparaissait. */
    public function detail(#[\SensitiveParameter] string $password): string
    {
        $parts = [];
        for ($p = $this->getPrevious(); $p !== null; $p = $p->getPrevious()) {
            $parts[] = $p::class.': '.trim($p->getMessage());
        }
        $text = implode(' <- ', $parts);

        return $password === '' ? $text : str_replace($password, '***', $text);
    }
}
