<?php

namespace App\Poll;

/**
 * Lit une phrase comme « propose-moi des créneaux de 15 minutes entre le 3 et le 14 décembre sauf le mercredi » sans modèle de langage (F-91).
 * Rend des critères que l'utilisateur voit et corrige : rien n'est créé d'ici. `assumed` dit ce qui a été supposé faute d'être précisé.
 */
final class SlotPhraseParser
{
    private const MONTHS = [
        'janvier' => 1, 'fevrier' => 2, 'mars' => 3, 'avril' => 4, 'mai' => 5, 'juin' => 6, 'juillet' => 7, 'aout' => 8, 'septembre' => 9, 'octobre' => 10, 'novembre' => 11, 'decembre' => 12,
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6, 'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
    ];
    private const DAYS = ['lundi' => 1, 'mardi' => 2, 'mercredi' => 3, 'jeudi' => 4, 'vendredi' => 5, 'samedi' => 6, 'dimanche' => 7, 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];
    private const TIME = '(\d{1,2})\s*(?:h|:)\s*(\d{2})?';
    private const MORNING = ['09:00', '12:00'];
    private const AFTERNOON = ['14:00', '17:00'];

    /** @return array{duration: int, from: string, to: string, ranges: list<array{string, string}>, weekdays: list<int>, excluded: list<array<string, mixed>>, assumed: list<string>} */
    public function parse(string $sentence, \DateTimeImmutable $now): array
    {
        $text = $this->normalize($sentence);
        $today = $now->setTime(0, 0);
        $parts = preg_split('/\b(?:sauf|excepte|hormis|a l\'exception d[eu]s?|mais pas|pas le|except|but not)\b/', $text, 2);
        $in = $parts[0];
        $out = $parts[1] ?? '';
        $assumed = [];

        $duration = $this->duration($in);
        if ($duration === null) {
            $duration = 30;
            $assumed[] = 'duration';
        }

        $ranges = $this->takeRanges($in);
        if ($ranges === []) {
            if (preg_match('/\b(matin|matinees?|mornings?)\b/', $in)) {
                $ranges[] = self::MORNING;
            }
            if (preg_match('/apres[- ]midi|afternoons?/', $in)) {
                $ranges[] = self::AFTERNOON;
            }
        }
        if ($ranges === []) {
            $ranges = [self::MORNING, self::AFTERNOON];
            $assumed[] = 'hours';
        }

        [$from, $to] = $this->period($in, $today) ?? [null, null];
        if ($from === null) {
            $from = $today->modify('+1 day');
            $to = $today->modify('+14 days');
            $assumed[] = 'period';
        }

        $weekdays = $this->weekdays($in);
        if ($weekdays === []) {
            $weekdays = [1, 2, 3, 4, 5];
            if (preg_match('/week[- ]?end/', $in)) {
                $weekdays = [1, 2, 3, 4, 5, 6, 7];
            }
        }

        return [
            'duration' => $duration, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'ranges' => $ranges, 'weekdays' => $weekdays,
            'excluded' => $this->exclusions($out, $from, $to), 'assumed' => $assumed,
        ];
    }

    private function normalize(string $s): string
    {
        $s = mb_strtolower(str_replace(['’', '‘'], "'", $s));
        $s = strtr($s, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'û' => 'u', 'ù' => 'u', 'ü' => 'u', 'ç' => 'c']);

        return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
    }

    /** Retire la durée du texte : « d'1h » ne doit pas être relu comme une heure de la journée. */
    private function duration(string &$text): ?int
    {
        $patterns = [
            '/\b(\d{1,3})\s*(?:minutes?|mins?|mn)\b/' => static fn (array $m): int => (int) $m[1],
            '/\bquarts? d\'heure\b/' => static fn (): int => 15,
            '/\b(?:une |1 )?demi[- ]heures?\b|\bhalf[- ]hour\b/' => static fn (): int => 30,
            '/(?:creneaux?|rendez[- ]vous|rdv|entretiens?|slots?|duree) (?:de |d\'|of )?(\d{1,2})\s*(?:h|heures?|hours?)\s*(\d{2})?\b/' => static fn (array $m): int => (int) $m[1] * 60 + (int) ($m[2] ?? 0),
            '/\b(?:d\'|de )une heure( et demie)?\b|\bone[- ]hour\b/' => static fn (array $m): int => isset($m[1]) ? 90 : 60,
        ];
        foreach ($patterns as $re => $minutes) {
            if (preg_match($re, $text, $m)) {
                $text = str_replace($m[0], ' ', $text);
                $v = $minutes($m);

                return $v >= 5 && $v <= 720 ? $v : null;
            }
        }

        return null;
    }

    /** @return list<array{string, string}> plages horaires trouvées, retirées du texte */
    private function takeRanges(string &$text): array
    {
        $ranges = [];
        $text = preg_replace_callback('/'.self::TIME.'\s*(?:a|et|-|jusqu\'a|to|and)\s*'.self::TIME.'/', function (array $m) use (&$ranges): string {
            $a = $this->clock($m[1], $m[2] ?? '');
            $b = $this->clock($m[3], $m[4] ?? '');
            if ($a !== null && $b !== null && $a < $b) {
                $ranges[] = [$a, $b];

                return ' ';
            }

            return $m[0];
        }, $text) ?? $text;
        if ($ranges === [] && preg_match('/(?:a partir de|apres|after|from) '.self::TIME.'/', $text, $m) && ($a = $this->clock($m[1], $m[2] ?? '')) !== null && $a < '18:00') {
            $ranges[] = [$a, '18:00'];
            $text = str_replace($m[0], ' ', $text);
        }
        if ($ranges === [] && preg_match('/(?:avant|before) '.self::TIME.'/', $text, $m) && ($b = $this->clock($m[1], $m[2] ?? '')) !== null && $b > '08:00') {
            $ranges[] = ['08:00', $b];
            $text = str_replace($m[0], ' ', $text);
        }

        return $ranges;
    }

    private function clock(string $h, string $m): ?string
    {
        $h = (int) $h;
        $m = (int) $m;

        return $h <= 23 && $m <= 59 ? sprintf('%02d:%02d', $h, $m) : null;
    }

    /** @return ?array{\DateTimeImmutable, \DateTimeImmutable} */
    private function period(string $text, \DateTimeImmutable $today): ?array
    {
        $date = $this->datePattern();
        if (preg_match('/(?:entre|du|from|between) (?:le |the )?'.$date.' (?:et|au|jusqu\'au|to|and) (?:le |the )?'.$date.'/', $text, $m, \PREG_UNMATCHED_AS_NULL)) {
            $second = \array_slice($m, 8, 7);
            $to = $this->date($second, $today, null);
            // « du 3 au 14 décembre » : le mois du second vaut pour le premier.
            $from = $to === null ? null : $this->date(\array_slice($m, 1, 7), $today, $to);
            if ($from !== null) {
                return [$from, $to < $from ? $to->modify('+1 year') : $to];
            }
        }
        $monday = $today->modify('monday next week');
        if (preg_match('/\b(\d) (?:prochaines semaines|next weeks)\b/', $text, $m)) {
            return [$today->modify('+1 day'), $today->modify('+'.((int) $m[1] * 7).' days')];
        }
        if (preg_match('/semaine prochaine|next week/', $text)) {
            return [$monday, $monday->modify('+6 days')];
        }
        if (preg_match('/cette semaine|this week/', $text)) {
            return [$today->modify('+1 day'), $today->modify('sunday this week')];
        }
        if (preg_match('/\b(?:demain|tomorrow)\b/', $text)) {
            return [$today->modify('+1 day'), $today->modify('+1 day')];
        }
        if (preg_match('/(?:le|on|the) '.$date.'/', $text, $m, \PREG_UNMATCHED_AS_NULL) && ($d = $this->date(\array_slice($m, 1, 7), $today, null)) !== null) {
            return [$d, $d];
        }

        return null;
    }

    /** Sept groupes : aaaa-mm-jj (3), jour (1), mois en chiffres (1), mois en lettres (1), année (1). */
    private function datePattern(): string
    {
        $days = implode('|', array_keys(self::DAYS));
        $months = implode('|', array_keys(self::MONTHS));

        return '(?:(?:'.$days.') )?(?:(\d{4})-(\d{2})-(\d{2})|(\d{1,2})(?:er|st|nd|rd|th)?(?:\s*\/\s*(\d{1,2})| ('.$months.'))?(?:(?:\s*\/\s*| )(\d{4}))?)';
    }

    /** @param array<int, ?string> $g */
    private function date(array $g, \DateTimeImmutable $today, ?\DateTimeImmutable $reference): ?\DateTimeImmutable
    {
        [$y, $mo, $d, $day, $numMonth, $wordMonth, $year] = array_values($g) + [null, null, null, null, null, null, null];
        if ($y !== null) {
            return checkdate((int) $mo, (int) $d, (int) $y) ? $today->setDate((int) $y, (int) $mo, (int) $d) : null;
        }
        if ($day === null) {
            return null;
        }
        $month = $numMonth !== null ? (int) $numMonth : ($wordMonth !== null ? self::MONTHS[$wordMonth] : null);
        $monthGiven = $month !== null;
        $month ??= (int) ($reference ?? $today)->format('n');
        $yr = $year !== null ? (int) $year : (int) ($reference ?? $today)->format('Y');
        if (!checkdate($month, (int) $day, $yr)) {
            return null;
        }
        $result = $today->setDate($yr, $month, (int) $day);
        if ($reference !== null) {
            if ($result > $reference) {
                $result = $result->modify($monthGiven ? '-1 year' : '-1 month');
            }

            return $result;
        }
        if ($year === null && $result < $today) {
            $result = $result->modify($monthGiven ? '+1 year' : '+1 month');
        }

        return $result;
    }

    /** @return list<int> */
    private function weekdays(string $text): array
    {
        $found = [];
        foreach (self::DAYS as $name => $n) {
            // Un jour suivi d'un nombre est une date (« mardi 3 »), pas une règle pour tous les mardis.
            if (preg_match('/\b'.$name.'s?\b(?! \d)/', $text)) {
                $found[$n] = true;
            }
        }
        $found = array_keys($found);
        sort($found);

        return $found;
    }

    /** @return list<array{date: ?string, dateTo: ?string, weekday: ?int, from: ?string, to: ?string}> */
    private function exclusions(string $text, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        if (trim($text) === '') {
            return [];
        }
        $out = [];
        $add = static function (?\DateTimeImmutable $date = null, ?\DateTimeImmutable $dateTo = null, ?int $weekday = null, ?string $a = null, ?string $b = null) use (&$out): void {
            $out[] = ['date' => $date?->format('Y-m-d'), 'dateTo' => $dateTo?->format('Y-m-d'), 'weekday' => $weekday, 'from' => $a, 'to' => $b];
        };
        // Une date d'exclusion se place dans la période demandée.
        $within = function (array $g) use ($from, $to): ?\DateTimeImmutable {
            $d = $this->date($g, $from, null);
            if ($d !== null && $d > $to && ($g[4] ?? null) === null && ($g[5] ?? null) === null) {
                $earlier = $d->modify('-1 month');
                $d = $earlier >= $from ? $earlier : $d;
            }

            return $d;
        };
        foreach ($this->takeRanges($text) as [$a, $b]) {
            $add(a: $a, b: $b);
        }
        $date = $this->datePattern();
        $text = preg_replace_callback('/(?:du|from) '.$date.' (?:au|to) '.$date.'/', function (array $m) use ($add, $within): string {
            $end = $within(\array_slice($m, 8, 7));
            $start = $end === null ? null : $this->date(\array_slice($m, 1, 7), $end, $end);
            if ($start !== null) {
                $add($start, $end);
            }

            return ' ';
        }, $text, -1, $count, \PREG_UNMATCHED_AS_NULL) ?? $text;

        // « le mercredi après-midi » : la demi-journée vaut pour ce jour seulement.
        $days = implode('|', array_keys(self::DAYS));
        $half = '(matins?|matinees?|mornings?|apres[- ]midis?|afternoons?)';
        $halfRange = static fn (string $w): array => preg_match('/matin|morning/', $w) ? self::MORNING : self::AFTERNOON;
        $text = preg_replace_callback('/\b('.$days.')s?\b(?! \d)(?: '.$half.')?/', function (array $m) use ($add, $halfRange): string {
            [$a, $b] = isset($m[2]) ? $halfRange($m[2]) : [null, null];
            $add(weekday: self::DAYS[$m[1]], a: $a, b: $b);

            return ' ';
        }, $text) ?? $text;

        // Les dates restantes, de droite à gauche : « le 8 et le 9 décembre » partage le mois.
        preg_match_all('/'.$date.'/', $text, $matches, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL);
        $month = null;
        $dates = [];
        foreach (array_reverse($matches) as $m) {
            $g = \array_slice($m, 1, 7);
            if ($g[5] !== null || $g[4] !== null) {
                $month = [$g[4], $g[5]];
            } elseif ($month !== null && $g[0] === null) {
                [$g[4], $g[5]] = $month;
            }
            if (($d = $within($g)) !== null) {
                array_unshift($dates, $d);
            }
        }
        foreach ($dates as $d) {
            $add($d);
        }
        if (preg_match('/\b'.$half.'\b/', $text, $m)) {
            [$a, $b] = $halfRange($m[1]);
            $add(a: $a, b: $b);
        }

        return $out;
    }
}
