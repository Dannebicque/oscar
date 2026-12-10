<?php

namespace App\Tests;

use App\Ai\ExternalAiProvider;
use App\Ai\HeuristicProvider;
use App\Entity\AiCall;
use App\Entity\Identity;
use App\Entity\MailAccount;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** F-73, §5 : reformuler un message qu'on rédige. Une proposition seulement, avec un modèle, et jamais un texte amputé. */
final class RewriteTest extends ApiTestCase
{
    private const TEXT = 'salut sophie, tu peut m envoyer le planing avant mardi ?';
    private const SERVER = ['kind' => 'openai', 'baseUrl' => 'https://ia.univ.example/v1', 'model' => 'llama3.1', 'apiKey' => 'k', 'hostedByUs' => true];

    private string $token;
    private Identity $identity;

    protected function setUp(): void
    {
        parent::setUp();
        $david = $this->user('david')->setInstanceAdmin(true);
        $account = (new MailAccount())->setOwner($david)->setLabel('IUT')->setAddress('d@x.fr')->setImapHost('h')->setSmtpHost('h')->setUsername('d');
        $this->em->persist($account);
        $this->identity = new Identity($david, $account, 'David', 'd@x.fr');
        $this->em->persist($this->identity);
        $this->em->flush();
        $this->token = $this->tokenFor($david);
    }

    private function provider(array $payload, string $kind = 'openai', ?MockResponse &$response = null): ExternalAiProvider
    {
        $response = new MockResponse((string) json_encode($payload));

        return new ExternalAiProvider(new MockHttpClient($response), new HeuristicProvider(), $kind, 'https://ia.example', 'm', 'k');
    }

    public function testOnlyTheWrittenTextLeavesAndACutOrEmptyAnswerIsRefused(): void
    {
        $ok = $this->provider(['choices' => [['message' => ['content' => "```\nSalut Sophie.\n```"], 'finish_reason' => 'stop']]], 'openai', $sent);
        self::assertSame('Salut Sophie.', $ok->rewrite(self::TEXT, 'fix'));
        self::assertTrue($ok->answeredByModel());
        $payload = json_decode($sent->getRequestOptions()['body'], true);
        self::assertSame("<texte>\n".self::TEXT."\n</texte>", $payload['messages'][1]['content']);

        foreach ([
            $this->provider(['choices' => [['message' => ['content' => 'Salut'], 'finish_reason' => 'length']]]),
            $this->provider(['content' => [['type' => 'text', 'text' => 'Salut']], 'stop_reason' => 'max_tokens'], 'anthropic'),
            $this->provider(['choices' => [['message' => ['content' => '  ']]]]),
            $this->provider(['choices' => [['message' => ['content' => str_repeat('bla ', 400)]]]]),
            $this->provider(['oups' => true]),
        ] as $bad) {
            self::assertNull($bad->rewrite(self::TEXT, 'clearer'));
            self::assertFalse($bad->answeredByModel());
        }
    }

    public function testWithoutAModelOrWithAiForbiddenNothingIsRewritten(): void
    {
        $ask = fn (array $changes = []) => $this->call('POST', '/api/ai/rewrite', $this->token, $changes + ['text' => self::TEXT, 'intent' => 'fix', 'identityId' => $this->identity->getId()])[0];

        self::assertSame(409, $ask(), 'des règles locales ne reformulent pas');
        self::assertSame(422, $ask(['text' => '  ']));
        self::assertSame(422, $ask(['intent' => 'insulter']));
        self::assertSame(422, $ask(['text' => str_repeat('a', 8001)]));
        self::assertSame(404, $this->call('POST', '/api/ai/rewrite', $this->tokenFor($this->user('claire')), ['text' => self::TEXT, 'intent' => 'fix', 'identityId' => $this->identity->getId()])[0]);

        $this->em->find(Identity::class, $this->identity->getId())->getAccount()->setAiAllowed(false);
        $this->em->flush();
        self::assertSame(403, $ask(), 'compte où l’IA est interdite');
        $this->call('PUT', '/api/settings', $this->token, ['aiMode' => 'off']);
        self::assertSame(403, $ask(['identityId' => '']));
        self::assertSame(0, $this->em->getRepository(AiCall::class)->count([]));
    }

    public function testTheModelProposesAndTheCallIsJournaledWithoutContent(): void
    {
        $this->client->disableReboot();
        static::getContainer()->set(HttpClientInterface::class, new MockHttpClient(new MockResponse((string) json_encode(['choices' => [['message' => ['content' => 'Salut Sophie, peux-tu m’envoyer le planning avant mardi ?']]]]))));
        self::assertSame(200, $this->call('PUT', '/api/admin/ai-server', $this->token, self::SERVER)[0]);

        [$st, $r] = $this->call('POST', '/api/ai/rewrite', $this->token, ['text' => self::TEXT, 'intent' => 'fix', 'identityId' => $this->identity->getId()]);

        self::assertSame(200, $st);
        self::assertTrue($r['ai']);
        self::assertStringContainsString('planning', $r['text']);
        $calls = $this->em->getRepository(AiCall::class)->findAll();
        self::assertSame(['rewrite'], array_map(static fn (AiCall $c) => $c->getPurpose(), $calls));
        self::assertStringNotContainsString('sophie', mb_strtolower($calls[0]->getInputSummary().json_encode($calls[0]->getOutput())));
    }
}
