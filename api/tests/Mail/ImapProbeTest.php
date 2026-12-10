<?php

namespace App\Tests\Mail;

use App\Mail\ImapProbeFailed;
use App\Mail\WebklexMailboxReader;
use PHPUnit\Framework\TestCase;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;

/** Test de connexion IMAP (F-79) : il dit l'étape qui échoue, et ce qu'il journalise ne contient jamais le mot de passe. */
final class ImapProbeTest extends TestCase
{
    public function testAServerThatDoesNotAnswerIsAConnectionProblem(): void
    {
        try {
            (new WebklexMailboxReader('127.0.0.1', 1, 'ada', 'secret', 'none', false))->probe();
            self::fail('Le port 1 ne devrait pas répondre.');
        } catch (ImapProbeFailed $e) {
            self::assertSame('connect', $e->step);
            self::assertStringContainsString('joindre le serveur', $e->userMessage());
        }
    }

    public function testARefusedCertificateIsSaidAsSuch(): void
    {
        $e = ImapProbeFailed::fromConnect(new ConnectionFailedException('connection setup failed', 0, new \RuntimeException('stream_socket_client(): SSL operation failed: certificate verify failed')));
        self::assertSame('certificate', $e->step);
        self::assertStringContainsString('certificat', $e->userMessage());
    }

    public function testAnythingAfterTheConnectionIsTheLogin(): void
    {
        $e = ImapProbeFailed::fromConnect(new AuthFailedException());
        self::assertSame('login', $e->step);
        self::assertStringContainsString('identifiant ou le mot de passe', $e->userMessage());
    }

    public function testTheLoggedDetailHidesThePassword(): void
    {
        $e = new ImapProbeFailed('login', new \RuntimeException('NO LOGIN failed for ada / s3cr3t!'));
        self::assertStringNotContainsString('s3cr3t!', $e->detail('s3cr3t!'));
        self::assertStringContainsString('NO LOGIN failed', $e->detail('s3cr3t!'));
    }

    /** Contre le Dovecot de test, s'il tourne : le bon mot de passe passe, un mauvais est dit « identifiant ou mot de passe ». */
    public function testAgainstTheTestDovecot(): void
    {
        $host = $_SERVER['IMAP_HOST'] ?? '127.0.0.1';
        $port = (int) ($_SERVER['IMAP_PORT'] ?? 1143);
        $sock = @fsockopen($host, $port, $errno, $errstr, 0.5);
        if ($sock === false) {
            self::markTestSkipped("Dovecot de test indisponible sur $host:$port");
        }
        fclose($sock);
        (new WebklexMailboxReader($host, $port, $_SERVER['IMAP_USER'] ?? 'david', $_SERVER['IMAP_PASSWORD'] ?? 'oscar-test', 'none', false))->probe();

        try {
            (new WebklexMailboxReader($host, $port, $_SERVER['IMAP_USER'] ?? 'david', 'pas-le-bon', 'none', false))->probe();
            self::fail('Un mauvais mot de passe devrait être refusé.');
        } catch (ImapProbeFailed $e) {
            self::assertSame('login', $e->step);
        }
    }
}
