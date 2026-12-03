<?php

namespace App\Calendar;

use App\Entity\CalendarAccount;
use App\Security\CredentialVault;
use Sabre\VObject\Reader;
use Sabre\VObject\Component\VCalendar;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Client CalDAV minimal (REPORT calendar-query, PUT) avec sabre/vobject pour iCalendar. */
final class CalDavProvider implements CalendarProvider
{
    public function __construct(private readonly HttpClientInterface $http, private readonly CredentialVault $vault, private readonly DemoCalendar $demo = new DemoCalendar())
    {
    }

    public function events(CalendarAccount $account, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        if (str_starts_with($account->getUrl(), 'demo://')) {
            return $this->demo->events($account->getUrl(), $from, $to); // agenda de démonstration, développement seulement
        }
        $body = sprintf(
            '<?xml version="1.0" encoding="utf-8"?><c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:calendar-data/></d:prop><c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"><c:time-range start="%s" end="%s"/></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>',
            $from->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'),
            $to->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'),
        );
        $res = $this->http->request('REPORT', $account->getUrl(), $this->options($account) + ['headers' => ['Depth' => '1', 'Content-Type' => 'application/xml; charset=utf-8'], 'body' => $body]);
        if ($res->getStatusCode() >= 400) {
            throw new \RuntimeException(sprintf('Le serveur d’agenda a répondu %d.', $res->getStatusCode()));
        }

        return $this->parse($res->getContent(), $from, $to);
    }

    public function create(CalendarAccount $account, CalendarEventData $e): void
    {
        $this->put($account, $e, ['If-None-Match' => '*']);
    }

    public function update(CalendarAccount $account, CalendarEventData $e): void
    {
        $this->put($account, $e, []);
    }

    public function delete(CalendarAccount $account, string $uid): void
    {
        if (str_starts_with($account->getUrl(), 'demo://')) {
            return;
        }
        $status = $this->http->request('DELETE', $this->eventUrl($account, $uid), $this->options($account))->getStatusCode();
        if ($status >= 400 && $status !== 404 && $status !== 410) {
            throw new \RuntimeException(sprintf('Le serveur d’agenda a refusé le retrait (%d).', $status));
        }
    }

    /** @param array<string, string> $headers */
    private function put(CalendarAccount $account, CalendarEventData $e, array $headers): void
    {
        if (str_starts_with($account->getUrl(), 'demo://')) {
            return; // démonstration : l'événement reste en base jusqu'à la prochaine synchronisation
        }
        $cal = new VCalendar();
        $cal->add('VEVENT', [
            'UID' => $e->uid, 'SUMMARY' => $e->title, 'DTSTART' => $e->start->setTimezone(new \DateTimeZone('UTC')), 'DTEND' => $e->end->setTimezone(new \DateTimeZone('UTC')),
            'DTSTAMP' => new \DateTimeImmutable(),
        ] + ($e->location !== null ? ['LOCATION' => $e->location] : []) + ($e->tentative ? ['STATUS' => 'TENTATIVE'] : []));
        $res = $this->http->request('PUT', $this->eventUrl($account, $e->uid), $this->options($account) + ['headers' => ['Content-Type' => 'text/calendar; charset=utf-8'] + $headers, 'body' => $cal->serialize()]);
        if ($res->getStatusCode() >= 400) {
            throw new \RuntimeException(sprintf('Le serveur d’agenda a refusé l’événement (%d).', $res->getStatusCode()));
        }
    }

    private function eventUrl(CalendarAccount $account, string $uid): string
    {
        return rtrim($account->getUrl(), '/').'/'.rawurlencode($uid).'.ics';
    }

    /** @return list<CalendarEventData> */
    public function parse(string $multistatus, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $xml = @simplexml_load_string($multistatus, options: LIBXML_NONET);
        if ($xml === false) {
            throw new \RuntimeException('Réponse du serveur d’agenda illisible.');
        }
        $out = [];
        foreach ($xml->xpath('//*[local-name()="calendar-data"]') ?: [] as $node) {
            try {
                $vcal = Reader::read((string) $node);
            } catch (\Throwable) {
                continue; // un événement illisible n'empêche pas les autres
            }
            if (!$vcal instanceof VCalendar) {
                continue;
            }
            $expanded = isset($vcal->VEVENT) && isset($vcal->VEVENT->RRULE) ? $vcal->expand(\DateTime::createFromImmutable($from), \DateTime::createFromImmutable($to)) : $vcal;
            foreach ($expanded->VEVENT ?? [] as $ev) {
                if (!isset($ev->DTSTART)) {
                    continue;
                }
                $start = \DateTimeImmutable::createFromInterface($ev->DTSTART->getDateTime());
                $end = isset($ev->DTEND) ? \DateTimeImmutable::createFromInterface($ev->DTEND->getDateTime()) : (isset($ev->DURATION) ? $start->add($ev->DURATION->getDateInterval()) : $start->modify('+1 hour'));
                $uid = (string) ($ev->UID ?? '').(isset($ev->{'RECURRENCE-ID'}) ? '#'.$start->format('c') : '');
                if ($uid === '' || $end <= $from || $start >= $to) {
                    continue;
                }
                $out[] = new CalendarEventData($uid, trim((string) ($ev->SUMMARY ?? '')) ?: '(sans titre)', $start, $end, isset($ev->LOCATION) && trim((string) $ev->LOCATION) !== '' ? trim((string) $ev->LOCATION) : null, $this->people($ev));
            }
        }

        return $out;
    }

    /** @return list<array{name: string, address: string}> */
    private function people(\Sabre\VObject\Component $ev): array
    {
        $out = [];
        foreach (['ORGANIZER', 'ATTENDEE'] as $prop) {
            foreach ($ev->select($prop) as $p) {
                $address = strtolower(trim(preg_replace('/^mailto:/i', '', (string) $p)));
                if (!filter_var($address, \FILTER_VALIDATE_EMAIL) || isset($out[$address])) {
                    continue;
                }
                $name = isset($p['CN']) ? trim((string) $p['CN']) : '';
                $out[$address] = ['name' => mb_substr($name !== '' ? $name : $address, 0, 120), 'address' => $address];
            }
        }

        return \array_slice(array_values($out), 0, 30);
    }

    private function options(CalendarAccount $a): array
    {
        return $a->getUsername() === '' ? [] : ['auth_basic' => [$a->getUsername(), $this->vault->decrypt($a->getPasswordEncrypted())]];
    }
}
