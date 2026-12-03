<?php

namespace App\Poll;

/**
 * Critères de créneaux validés champ par champ : qu'ils viennent du formulaire, des règles locales ou d'un modèle, une valeur invalide est
 * ignorée au profit de la valeur de repli, jamais appliquée.
 */
final class SlotCriteria
{
    /**
     * @param array<string, mixed> $in
     * @param array<string, mixed> $fallback critères sûrs
     *
     * @return array{duration: int, from: string, to: string, ranges: list<array{string, string}>, weekdays: list<int>, excluded: list<array<string, mixed>>}
     */
    public static function clean(array $in, array $fallback): array
    {
        $date = static fn (mixed $v): ?string => \is_string($v) && ($d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v)) !== false && $d->format('Y-m-d') === $v ? $v : null;
        $time = static fn (mixed $v): ?string => \is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : null;
        $weekday = static fn (mixed $v): ?int => \is_int($v) && $v >= 1 && $v <= 7 ? $v : null;

        $duration = $in['duration'] ?? null;
        $ranges = [];
        foreach (\is_array($in['ranges'] ?? null) ? \array_slice($in['ranges'], 0, 6) : [] as $r) {
            if (\is_array($r) && ($a = $time($r[0] ?? null)) !== null && ($b = $time($r[1] ?? null)) !== null && $a < $b) {
                $ranges[] = [$a, $b];
            }
        }
        $weekdays = array_values(array_unique(array_filter(array_map($weekday, \is_array($in['weekdays'] ?? null) ? $in['weekdays'] : []))));
        sort($weekdays);
        $from = $date($in['from'] ?? null) ?? $fallback['from'];
        $to = $date($in['to'] ?? null) ?? $fallback['to'];
        $excluded = $fallback['excluded'] ?? [];
        if (\is_array($in['excluded'] ?? null)) {
            $excluded = [];
            foreach (\array_slice($in['excluded'], 0, 40) as $e) {
                if (!\is_array($e)) {
                    continue;
                }
                $x = ['date' => $date($e['date'] ?? null), 'dateTo' => $date($e['dateTo'] ?? null), 'weekday' => $weekday($e['weekday'] ?? null), 'from' => $time($e['from'] ?? null), 'to' => $time($e['to'] ?? null)];
                if ($x['date'] !== null || $x['weekday'] !== null || ($x['from'] !== null && $x['to'] !== null)) {
                    $excluded[] = $x;
                }
            }
        }

        return [
            'duration' => \is_int($duration) && $duration >= 5 && $duration <= 720 ? $duration : $fallback['duration'],
            'from' => $from, 'to' => max($from, $to),
            'ranges' => $ranges !== [] ? $ranges : $fallback['ranges'],
            'weekdays' => $weekdays !== [] ? $weekdays : $fallback['weekdays'],
            'excluded' => $excluded,
        ];
    }
}
