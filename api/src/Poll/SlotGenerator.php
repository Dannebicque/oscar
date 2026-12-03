<?php

namespace App\Poll;

/** Découpe la période en créneaux et écarte ceux qui sont pris. Ne reçoit que libre/occupé : ni titre, ni lieu, ni participant. */
final class SlotGenerator
{
    public const MAX_SLOTS = 200;
    private const MAX_DAYS = 180;

    /**
     * @param array{duration: int, from: string, to: string, ranges: list<array{string, string}>, weekdays: list<int>, excluded: list<array<string, mixed>>} $c
     * @param list<array{start: \DateTimeImmutable, end: \DateTimeImmutable}> $busy
     *
     * @return array{slots: list<array{start: string, end: string}>, busy: int, truncated: bool}
     */
    public function generate(array $c, array $busy, \DateTimeImmutable $now): array
    {
        $tz = $now->getTimezone();
        $day = max(new \DateTimeImmutable($c['from'].' 00:00', $tz), $now->setTime(0, 0));
        $last = new \DateTimeImmutable($c['to'].' 00:00', $tz);
        $slots = [];
        $taken = 0;
        $length = new \DateInterval('PT'.$c['duration'].'M');
        for ($n = 0; $day <= $last && $n < self::MAX_DAYS; ++$n, $day = $day->modify('+1 day')) {
            if (!\in_array((int) $day->format('N'), $c['weekdays'], true)) {
                continue;
            }
            foreach ($c['ranges'] as [$a, $b]) {
                $end = $this->at($day, $b);
                for ($start = $this->at($day, $a); $start->add($length) <= $end; $start = $start->add($length)) {
                    $stop = $start->add($length);
                    if ($start <= $now || $this->excluded($c['excluded'], $day, $start, $stop)) {
                        continue;
                    }
                    if ($this->overlaps($busy, $start, $stop)) {
                        ++$taken;
                        continue;
                    }
                    if (\count($slots) >= self::MAX_SLOTS) {
                        return ['slots' => $slots, 'busy' => $taken, 'truncated' => true];
                    }
                    $slots[] = ['start' => $start->format(\DATE_ATOM), 'end' => $stop->format(\DATE_ATOM)];
                }
            }
        }

        return ['slots' => $slots, 'busy' => $taken, 'truncated' => false];
    }

    private function at(\DateTimeImmutable $day, string $clock): \DateTimeImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $clock));

        return $day->setTime($h, $m);
    }

    /** @param list<array<string, mixed>> $rules */
    private function excluded(array $rules, \DateTimeImmutable $day, \DateTimeImmutable $start, \DateTimeImmutable $end): bool
    {
        $ymd = $day->format('Y-m-d');
        foreach ($rules as $r) {
            if ($r['date'] !== null && ($ymd < $r['date'] || $ymd > ($r['dateTo'] ?? $r['date']))) {
                continue;
            }
            if ($r['weekday'] !== null && (int) $day->format('N') !== $r['weekday']) {
                continue;
            }
            if ($r['from'] === null || $r['to'] === null) {
                return true;
            }
            if ($start < $this->at($day, $r['to']) && $end > $this->at($day, $r['from'])) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{start: \DateTimeImmutable, end: \DateTimeImmutable}> $busy */
    private function overlaps(array $busy, \DateTimeImmutable $s, \DateTimeImmutable $e): bool
    {
        foreach ($busy as $b) {
            if ($b['start'] < $e && $b['end'] > $s) {
                return true;
            }
        }

        return false;
    }
}
