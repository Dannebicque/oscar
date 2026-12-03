<?php

namespace App\Tests\Ai;

use App\Poll\SlotPhraseParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** F-91 : lecture locale d'une demande de créneaux. */
final class SlotPhraseParserTest extends TestCase
{
    private static function none(?string $date = null, ?string $dateTo = null, ?int $weekday = null, ?string $from = null, ?string $to = null): array
    {
        return ['date' => $date, 'dateTo' => $dateTo, 'weekday' => $weekday, 'from' => $from, 'to' => $to];
    }

    public static function sentences(): iterable
    {
        yield 'la phrase type' => ['propose moi des créneaux de 15 minutes entre le 3 et le 14 décembre sauf le mercredi', ['duration' => 15, 'from' => '2026-12-03', 'to' => '2026-12-14', 'excluded' => [self::none(weekday: 3)]]];
        yield 'dates en chiffres, exclusions groupées' => ['des rdv de 30 min du 07/12 au 18/12 sauf le 8 et le 9 décembre', ['duration' => 30, 'from' => '2026-12-07', 'to' => '2026-12-18', 'excluded' => [self::none('2026-12-08'), self::none('2026-12-09')]]];
        yield 'horaires et demi-journée exclue' => ['créneaux d’1h la semaine prochaine de 9h à 12h et de 14h à 18h, sauf le vendredi après-midi', ['duration' => 60, 'from' => '2026-11-30', 'to' => '2026-12-06', 'ranges' => [['09:00', '12:00'], ['14:00', '18:00']], 'excluded' => [self::none(weekday: 5, from: '14:00', to: '17:00')]]];
        yield 'après le nouvel an, jours choisis, le matin' => ['un quart d’heure les mardis et jeudis matin entre le 5 et le 20 janvier', ['duration' => 15, 'from' => '2027-01-05', 'to' => '2027-01-20', 'weekdays' => [2, 4], 'ranges' => [['09:00', '12:00']]]];
        yield 'intervalle exclu' => ['20 minutes entre le 1er et le 20 décembre sauf du 8 au 10 et sauf entre 11h et 12h', ['duration' => 20, 'from' => '2026-12-01', 'to' => '2026-12-20']];
        yield 'rien de précisé' => ['trouve des créneaux', ['duration' => 30, 'from' => '2026-11-29', 'to' => '2026-12-12', 'assumed' => ['duration', 'hours', 'period']]];
        yield 'en anglais' => ['15 minute slots between 3 December and 14 December except wednesday', ['duration' => 15, 'from' => '2026-12-03', 'to' => '2026-12-14', 'excluded' => [self::none(weekday: 3)]]];
    }

    #[DataProvider('sentences')]
    public function testReadsTheSentence(string $sentence, array $expected): void
    {
        $out = (new SlotPhraseParser())->parse($sentence, new \DateTimeImmutable('2026-11-28 10:00', new \DateTimeZone('Europe/Paris')));
        foreach ($expected as $key => $value) {
            self::assertSame($value, $out[$key], "$key : ".json_encode($out));
        }
    }
}
