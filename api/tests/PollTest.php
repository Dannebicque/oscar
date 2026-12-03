<?php

namespace App\Tests;

use App\Entity\CalendarAccount;
use App\Entity\CalendarEvent;
use App\Entity\Mail;
use App\Entity\MailAccount;
use App\Entity\User;
use App\Instance\InstanceConfig;
use App\Mail\MailHeader;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeCalendarProvider;
use App\Tests\Support\FakeOutgoingMailer;
use Symfony\Component\Mime\Email;

/** F-90 à F-95 : sondages de dates (module activable), créneaux provisoires, diffusion, réponse sans compte ou depuis son Oscar. */
final class PollTest extends ApiTestCase
{
    private User $david;
    private string $token;
    private MailAccount $mail;
    private CalendarAccount $calendar;
    private FakeCalendarProvider $server;
    private FakeOutgoingMailer $smtp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->david = $this->user('david');
        [$this->mail, $this->calendar] = $this->accounts($this->david, 'david@x.fr');
        $this->token = $this->tokenFor($this->david);
        $this->server = static::getContainer()->get(FakeCalendarProvider::class);
        $this->smtp = static::getContainer()->get(FakeOutgoingMailer::class);
        $this->enable(true);
    }

    private function enable(bool $on): void
    {
        self::assertSame([], static::getContainer()->get(InstanceConfig::class)->apply(['pollsEnabled' => $on]));
    }

    /** @return array{MailAccount, CalendarAccount} */
    private function accounts(User $u, string $address): array
    {
        $m = (new MailAccount())->setOwner($u)->setLabel('IUT')->setAddress($address)->setImapHost('h')->setSmtpHost('h')->setUsername('u');
        $c = (new CalendarAccount())->setOwner($u)->setLabel('Pro')->setUrl('https://cal.example/'.$u->getUsername());
        $this->em->persist($m);
        $this->em->persist($c);
        $this->em->flush();

        return [$m, $c];
    }

    private function slot(string $when, int $minutes = 15): array
    {
        $start = new \DateTimeImmutable($when);

        return ['start' => $start->format(\DATE_ATOM), 'end' => $start->modify("+$minutes minutes")->format(\DATE_ATOM)];
    }

    private function draft(array $extra = []): array
    {
        [$status, $poll] = $this->call('POST', '/api/polls', $this->token, $extra + [
            'title' => 'Soutenances', 'mode' => 'vote', 'calendarId' => $this->calendar->getId(), 'mailAccountId' => $this->mail->getId(),
            'message' => 'Choisis ce qui te va.', 'slots' => [$this->slot('+3 days 10:00'), $this->slot('+3 days 11:00')],
            'invitees' => [['email' => 'claire@x.fr', 'name' => 'Claire'], ['email' => 'marc@x.fr']],
        ]);
        self::assertSame(201, $status, json_encode($poll));

        return $poll;
    }

    private function publish(array $extra = []): array
    {
        [$status, $out] = $this->call('POST', '/api/polls/'.$this->draft($extra)['id'].'/send', $this->token);
        self::assertSame(200, $status, json_encode($out));

        return $out['poll'];
    }

    private function secret(array $poll, string $email): string
    {
        $link = array_column($poll['invitees'], 'link', 'email')[$email];

        return explode('#t=', $link)[1];
    }

    /** @return list<string> titres sur le serveur d'agenda */
    private function onServer(): array
    {
        $titles = array_values(array_map(static fn ($e) => $e->title, $this->server->stored));
        sort($titles);

        return $titles;
    }

    public function testTheModuleIsOffUntilTheAdministratorTurnsItOn(): void
    {
        $poll = $this->publish();
        $this->enable(false);
        self::assertFalse($this->call('GET', '/api/instance')[1]['polls']);
        self::assertSame(404, $this->call('GET', '/api/polls', $this->token)[0]);
        self::assertSame(404, $this->call('GET', '/api/poll-invitations', $this->token)[0]);
        self::assertSame(404, $this->call('POST', '/api/public/poll', null, ['token' => $this->secret($poll, 'claire@x.fr')])[0]);
        self::assertSame(403, $this->call('PATCH', '/api/admin/config', $this->token, ['pollsEnabled' => true])[0]);
    }

    public function testSlotsAreSuggestedFromASentenceAndSkipBusyTimes(): void
    {
        $tz = new \DateTimeZone('Europe/Paris');
        $monday = new \DateTimeImmutable('monday next week', $tz);
        $busy = (new CalendarEvent())->setOwner($this->david)->setCalendar($this->calendar)->setTitle('Secret')->setStart($monday->setTime(9, 0)->setTimezone(new \DateTimeZone('UTC')))->setEnd($monday->setTime(9, 30)->setTimezone(new \DateTimeZone('UTC')));
        $this->em->persist($busy);
        $this->em->flush();
        $sentence = sprintf('propose moi des créneaux de 15 minutes entre le %s et le %s de 9h à 10h sauf le mardi', $monday->format('d/m'), $monday->modify('+2 days')->format('d/m'));

        [$status, $out] = $this->call('POST', '/api/polls/suggest', $this->token, ['sentence' => $sentence]);

        self::assertSame(200, $status);
        self::assertSame(15, $out['criteria']['duration']);
        self::assertSame([['09:00', '10:00']], $out['criteria']['ranges']);
        self::assertFalse($out['ai']);
        self::assertSame(2, $out['busy']);
        self::assertCount(6, $out['slots'], '2 le lundi (le début est pris), 4 le mercredi, rien le mardi');
        self::assertSame([], $this->server->stored, 'proposer ne réserve rien');
        self::assertSame(422, $this->call('POST', '/api/polls/suggest', $this->token, [])[0]);
    }

    public function testADraftReservesNothingAndSendingHoldsTheSlotsThenSendsOneMailEach(): void
    {
        $draft = $this->draft();
        self::assertSame([], $this->server->stored);
        self::assertCount(0, $this->smtp->sent);
        self::assertSame(404, $this->call('POST', '/api/public/poll', null, ['token' => $this->secret($draft, 'claire@x.fr')])[0]);

        [$status, $out] = $this->call('POST', '/api/polls/'.$draft['id'].'/send', $this->token);

        self::assertSame(200, $status);
        self::assertSame([], $out['failed']);
        self::assertSame(['Provisoire · Soutenances', 'Provisoire · Soutenances'], $this->onServer());
        self::assertTrue(array_all($this->server->stored, static fn ($e) => $e->tentative));
        self::assertCount(2, $this->call('GET', '/api/calendar-events', $this->token)[1]);
        self::assertSame(['claire@x.fr', 'marc@x.fr'], array_map(static fn (Email $m) => $m->getTo()[0]->getAddress(), $this->smtp->sent));
        $claire = $this->smtp->sent[0]->getTextBody();
        self::assertStringContainsString($this->secret($out['poll'], 'claire@x.fr'), $claire);
        self::assertStringNotContainsString($this->secret($out['poll'], 'marc@x.fr'), $claire);
        self::assertSame(409, $this->call('POST', '/api/polls/'.$draft['id'].'/send', $this->token)[0], 'pas de second envoi');
        self::assertSame(404, $this->call('GET', '/api/polls/'.$draft['id'], $this->tokenFor($this->user('eve')))[0]);
    }

    public function testADraftCanBeRewrittenButNotOnceSent(): void
    {
        $draft = $this->draft();
        $body = ['title' => 'Jury', 'calendarId' => $this->calendar->getId(), 'mailAccountId' => $this->mail->getId(), 'slots' => [$this->slot('+5 days 09:00')], 'invitees' => [['email' => 'claire@x.fr']]];

        [$status, $out] = $this->call('PUT', '/api/polls/'.$draft['id'], $this->token, $body);

        self::assertSame(200, $status, json_encode($out));
        [, $read] = $this->call('GET', '/api/polls/'.$draft['id'], $this->token);
        self::assertSame(['Jury', 1, ['claire@x.fr']], [$read['title'], \count($read['slots']), array_column($read['invitees'], 'email')]);
        self::assertSame(422, $this->call('PUT', '/api/polls/'.$draft['id'], $this->token, ['slots' => []] + $body)[0]);
        self::assertSame(200, $this->call('POST', '/api/polls/'.$draft['id'].'/send', $this->token)[0]);
        self::assertSame(409, $this->call('PUT', '/api/polls/'.$draft['id'], $this->token, $body)[0]);
        self::assertSame(409, $this->call('DELETE', '/api/polls/'.$draft['id'], $this->token)[0], 'ouvert : clore ou annuler d’abord');
    }

    public function testNothingStaysReservedWhenNothingLeavesAndNothingLeavesWhenTheCalendarRefuses(): void
    {
        $id = $this->draft()['id'];
        $this->smtp->fail = true;
        self::assertSame(502, $this->call('POST', "/api/polls/$id/send", $this->token)[0]);
        self::assertSame([], $this->server->stored);
        self::assertSame('draft', $this->call('GET', "/api/polls/$id", $this->token)[1]['status']);

        $this->smtp->fail = false;
        $this->server->fail = true;
        self::assertSame(502, $this->call('POST', "/api/polls/$id/send", $this->token)[0]);
        self::assertCount(0, $this->smtp->sent);
        self::assertSame('draft', $this->call('GET', "/api/polls/$id", $this->token)[1]['status']);
    }

    public function testAnswerWithoutAccountThenTheOrganiserKeepsOneDate(): void
    {
        $poll = $this->publish();
        [$a, $b] = array_column($poll['slots'], 'id');
        $claire = $this->secret($poll, 'claire@x.fr');
        $marc = $this->secret($poll, 'marc@x.fr');

        [$status, $view] = $this->call('POST', '/api/public/poll/respond', null, ['token' => $claire, 'answers' => [$a => 'yes', $b => 'no', 'autre' => 'yes'], 'comment' => 'Matin']);
        self::assertSame(200, $status);
        self::assertSame([$a => 'yes', $b => 'no'], $view['me']['answers']);
        self::assertSame('open', $view['status'], 'une réponse ne clôt rien');

        // Masqué par défaut : Marc ne voit ni noms ni totaux.
        [, $seen] = $this->call('POST', '/api/public/poll', null, ['token' => $marc]);
        self::assertArrayNotHasKey('yes', $seen['slots'][0]);
        self::assertStringNotContainsString('Claire', json_encode($seen));
        self::assertSame(1, $this->call('GET', '/api/polls/'.$poll['id'], $this->token)[1]['slots'][0]['yes']);
        self::assertSame(['pollAnswered'], array_column($this->call('GET', '/api/notifications', $this->token)[1], 'kind'));

        [$status] = $this->call('POST', '/api/polls/'.$poll['id'].'/choose', $this->token, ['slotId' => $a, 'notify' => true]);
        self::assertSame(200, $status);
        self::assertSame(['Soutenances'], $this->onServer());
        self::assertCount(1, $this->call('GET', '/api/calendar-events', $this->token)[1]);
        self::assertCount(4, $this->smtp->sent, 'deux invitations puis deux annonces');
        self::assertStringContainsString('BEGIN:VCALENDAR', $this->call('POST', '/api/public/poll', null, ['token' => $claire])[1]['ics']);
        self::assertSame(409, $this->call('POST', '/api/public/poll/respond', null, ['token' => $marc, 'answers' => [$a => 'yes']])[0]);
        self::assertSame(404, $this->call('POST', '/api/public/poll', null, ['token' => str_repeat('0', 64)])[0]);
    }

    public function testABookedSlotDisappearsForTheOthers(): void
    {
        $poll = $this->publish(['mode' => 'booking', 'visibility' => 'names']);
        [$a, $b] = array_column($poll['slots'], 'id');
        $claire = $this->secret($poll, 'claire@x.fr');
        $marc = $this->secret($poll, 'marc@x.fr');

        self::assertSame(200, $this->call('POST', '/api/public/poll/respond', null, ['token' => $claire, 'slotId' => $a])[0]);
        self::assertSame(['Provisoire · Soutenances', 'Soutenances · Claire'], $this->onServer());
        self::assertSame(409, $this->call('POST', '/api/public/poll/respond', null, ['token' => $marc, 'slotId' => $a])[0]);
        [, $seen] = $this->call('POST', '/api/public/poll', null, ['token' => $marc]);
        self::assertSame([false, true], array_column($seen['slots'], 'available'));
        self::assertSame([['name' => 'Claire', 'answer' => 'yes']], $seen['slots'][0]['others']);

        // Claire change d'avis : l'ancien créneau redevient libre.
        self::assertSame(200, $this->call('POST', '/api/public/poll/respond', null, ['token' => $claire, 'slotId' => $b])[0]);
        self::assertSame(200, $this->call('POST', '/api/public/poll/respond', null, ['token' => $marc, 'slotId' => $a])[0]);
        self::assertSame(['Soutenances · Claire', 'Soutenances · Marc'], $this->onServer());

        self::assertSame(200, $this->call('POST', '/api/polls/'.$poll['id'].'/cancel', $this->token, [])[0]);
        self::assertSame([], $this->server->stored);
        self::assertCount(2, $this->smtp->sent, 'annuler sans prévenir n’envoie rien');
        self::assertSame(204, $this->call('DELETE', '/api/polls/'.$poll['id'], $this->token)[0]);
    }

    public function testAnOscarUserWhoReceivedTheMailAnswersFromTheirOwnAccount(): void
    {
        $poll = $this->publish();
        [$a, $b] = array_column($poll['slots'], 'id');
        // Même adresse déclarée mais pas le message : rien n'apparaît.
        $impostor = new User('imp', 'Imposteur', 'claire@x.fr');
        $this->em->persist($impostor);
        $claire = $this->user('claire');
        [$box, $agenda] = $this->accounts($claire, 'claire@x.fr');
        // Telle que la synchro la garde : sans chevrons.
        $messageId = $this->smtp->sent[0]->getHeaders()->get('Message-ID')->getId();
        $this->em->persist(Mail::fromHeader($box, new MailHeader($messageId, null, [], 'David', 'david@x.fr', [], 'À toi de choisir', new \DateTimeImmutable(), false, 1, 'INBOX')));
        $start = new \DateTimeImmutable($poll['slots'][1]['start']);
        $this->em->persist((new CalendarEvent())->setOwner($claire)->setCalendar($agenda)->setTitle('Cours')->setStart($start)->setEnd($start->modify('+1 hour')));
        $this->em->flush();
        $token = $this->tokenFor($claire);

        self::assertSame([], $this->call('GET', '/api/poll-invitations', $this->tokenFor($impostor))[1]);
        self::assertSame([], $this->call('GET', '/api/poll-invitations', $this->token)[1], 'pas chez l’organisateur');
        [, $list] = $this->call('GET', '/api/poll-invitations', $token);
        self::assertSame([false, true], array_column($list[0]['slots'], 'conflict'));

        [$status, $view] = $this->call('POST', '/api/poll-invitations/'.$list[0]['id'].'/respond', $token, ['answers' => [$a => 'yes', $b => 'no'], 'calendarId' => $agenda->getId()]);
        self::assertSame(200, $status, json_encode($view));
        self::assertContains('Provisoire · Soutenances · David', $this->onServer());
        self::assertSame([false, true], array_column($view['slots'], 'conflict'), 'sa propre pré-réservation n’est pas un conflit');

        self::assertSame(200, $this->call('POST', '/api/polls/'.$poll['id'].'/choose', $this->token, ['slotId' => $a])[0]);
        self::assertSame(['Soutenances', 'Soutenances · David'], $this->onServer());
        self::assertCount(2, $this->smtp->sent, 'sans « prévenir », rien de plus ne part');
    }

    public function testPastTheDeadlineNobodyAnswersButNothingCloses(): void
    {
        self::assertSame(422, $this->call('POST', '/api/polls', $this->token, ['title' => 't', 'deadline' => (new \DateTimeImmutable('-1 hour'))->format(\DATE_ATOM), 'calendarId' => $this->calendar->getId(), 'mailAccountId' => $this->mail->getId(), 'slots' => [$this->slot('+3 days 10:00')]])[0]);
        $poll = $this->publish(['deadline' => (new \DateTimeImmutable('+1 day'))->format(\DATE_ATOM)]);
        self::assertStringContainsString('Réponds avant le', $this->smtp->sent[0]->getTextBody());
        $claire = $this->secret($poll, 'claire@x.fr');
        $this->em->createQuery('UPDATE App\Entity\Poll p SET p.deadline = :d')->setParameter('d', new \DateTimeImmutable('-1 minute', new \DateTimeZone('UTC')), 'datetime_immutable')->execute();
        $this->em->clear();

        self::assertSame(409, $this->call('POST', '/api/public/poll/respond', null, ['token' => $claire, 'answers' => [$poll['slots'][0]['id'] => 'yes']])[0]);
        [, $view] = $this->call('POST', '/api/public/poll', null, ['token' => $claire]);
        self::assertSame(['open', false], [$view['status'], $view['accepting']]);
        $handler = static::getContainer()->get(\App\Poll\CheckPollsHandler::class);
        $handler(new \App\Poll\CheckPollsMessage());
        $handler(new \App\Poll\CheckPollsMessage());
        self::assertSame(['pollDeadline'], array_column($this->call('GET', '/api/notifications', $this->token)[1], 'kind'), 'une seule alerte');
        self::assertCount(2, $this->smtp->sent, 'aucune relance automatique');
        // Repousser la limite rouvre les réponses.
        self::assertSame(200, $this->call('POST', '/api/polls/'.$poll['id'].'/deadline', $this->token, ['deadline' => (new \DateTimeImmutable('+2 days'))->format(\DATE_ATOM)])[0]);
        self::assertSame(200, $this->call('POST', '/api/public/poll/respond', null, ['token' => $claire, 'answers' => [$poll['slots'][0]['id'] => 'yes']])[0]);
    }

    public function testRemindersGoOnlyToTickedNonResponders(): void
    {
        $poll = $this->publish();
        [$claire, $marc] = array_column($poll['invitees'], 'id');
        self::assertSame([false, false], array_column($poll['invitees'], 'remindable'), 'pas le jour même de l’envoi');
        self::assertSame(409, $this->call('POST', '/api/polls/'.$poll['id'].'/remind', $this->token, ['inviteeIds' => [$claire]])[0]);
        $this->em->createQuery('UPDATE App\Entity\PollInvitee i SET i.sentAt = :d')->setParameter('d', new \DateTimeImmutable('-2 days'), 'datetime_immutable')->execute();
        $this->em->clear();
        $this->call('POST', '/api/public/poll/respond', null, ['token' => $this->secret($poll, 'marc@x.fr'), 'answers' => [$poll['slots'][0]['id'] => 'yes']]);

        self::assertSame(422, $this->call('POST', '/api/polls/'.$poll['id'].'/remind', $this->token, ['inviteeIds' => []])[0]);
        self::assertSame(409, $this->call('POST', '/api/polls/'.$poll['id'].'/remind', $this->token, ['inviteeIds' => [$claire, $marc]])[0], 'tout ou rien');
        self::assertCount(2, $this->smtp->sent);
        [$status, $out] = $this->call('POST', '/api/polls/'.$poll['id'].'/remind', $this->token, ['inviteeIds' => [$claire], 'message' => 'Il me manque ton avis.']);
        self::assertSame(200, $status, json_encode($out));
        self::assertCount(3, $this->smtp->sent);
        self::assertStringContainsString('Il me manque ton avis.', $this->smtp->sent[2]->getTextBody());
        self::assertSame([1, 0], array_column($out['poll']['invitees'], 'reminderCount'));
        self::assertSame(409, $this->call('POST', '/api/polls/'.$poll['id'].'/remind', $this->token, ['inviteeIds' => [$claire]])[0], 'une par jour');
    }

    public function testPublicPagesAreRateLimited(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            self::assertSame(404, $this->call('POST', '/api/public/poll', null, ['token' => str_repeat('a', 64)])[0]);
        }
        self::assertSame(429, $this->call('POST', '/api/public/poll', null, ['token' => str_repeat('a', 64)])[0]);
        self::assertTrue($this->client->getResponse()->headers->has('Retry-After'));
    }

    public function testAPollFromAnotherInstanceIsFollowedAndAnsweredFromHere(): void
    {
        $slot = '0190a000-0000-7000-8000-000000000001';
        $start = new \DateTimeImmutable('+5 days 10:00');
        $remote = ['title' => 'Colloque <b>2027</b>', 'description' => '', 'location' => 'Reims', 'organizer' => 'Nadia', 'mode' => 'vote', 'status' => 'open', 'chosenSlotId' => null, 'accepting' => true,
            'me' => ['name' => 'David', 'answers' => [], 'comment' => '', 'respondedAt' => null], 'slots' => [['id' => $slot, 'start' => $start->format(\DATE_ATOM), 'end' => $start->modify('+1 hour')->format(\DATE_ATOM), 'available' => true, 'mine' => false]]];
        $calls = [];
        static::getContainer()->set(\Symfony\Contracts\HttpClient\HttpClientInterface::class, $http = new \Symfony\Component\HttpClient\MockHttpClient(
            static function (string $method, string $url, array $options) use (&$remote, &$calls) {
                $body = json_decode($options['body'], true);
                $calls[] = $url;
                if (str_ends_with($url, '/respond')) {
                    $remote['me']['answers'] = $body['answers'];
                }

                return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode($remote), ['http_code' => 200]);
            }
        ));
        $link = 'https://oscar.autre-universite.fr/repondre#t='.str_repeat('b', 64);

        self::assertSame(422, $this->call('POST', '/api/poll-subscriptions', $this->token, ['link' => 'https://ailleurs.fr/page'])[0]);
        self::assertSame([], $calls, 'rien n’est contacté pour un autre lien');
        [$status, $sub] = $this->call('POST', '/api/poll-subscriptions', $this->token, ['link' => $link]);
        self::assertSame(201, $status, json_encode($sub));
        self::assertSame(['oscar.autre-universite.fr', 'Colloque 2027'], [$sub['host'], $sub['title']]);
        self::assertSame('https://oscar.autre-universite.fr/api/public/poll', $calls[0]);

        self::assertSame(200, $this->call('POST', '/api/poll-subscriptions/'.$sub['id'].'/respond', $this->token, ['answers' => [$slot => 'yes'], 'calendarId' => $this->calendar->getId()])[0]);
        self::assertSame(['Provisoire · Colloque 2027 · Nadia'], $this->onServer());

        $remote['status'] = 'closed';
        $remote['chosenSlotId'] = $slot;
        static::getContainer()->get(\App\Poll\CheckPollsHandler::class)(new \App\Poll\CheckPollsMessage());
        self::assertSame(['Colloque 2027 · Nadia'], $this->onServer());
        self::assertSame(204, $this->call('DELETE', '/api/poll-subscriptions/'.$sub['id'], $this->token)[0]);
        self::assertSame(['Colloque 2027 · Nadia'], $this->onServer(), 'le rendez-vous confirmé reste');
        self::assertSame([], $this->call('GET', '/api/poll-subscriptions', $this->token)[1]);
    }
}
