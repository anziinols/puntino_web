<?php

use App\Libraries\ResearchPullService;
use App\Models\ResearchRaceModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class ResearchTest extends CIUnitTestCase
{
    public function testPullDatesAreLimitedToTheFeedsTwoWeeks(): void
    {
        $now = strtotime('2026-12-21 10:00:00 UTC');
        $this->assertSame(['2026-12-08', '2026-12-21', ['T', 'G']], ResearchPullService::validate('2026-12-08', '2026-12-21', ['G', 'T', 'X'], $now));

        foreach ([['2025-12-21', '2025-12-22', ['G']], ['2026-12-20', '2026-12-19', ['G']], ['2026-12-20', '2026-12-22', ['G']], ['2026-12-20', '2026-12-21', []], ['', '2026-12-21', ['G']]] as [$from, $to, $types]) {
            try {
                ResearchPullService::validate($from, $to, $types, $now);
                $this->fail("{$from} to {$to} should be refused");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRowKeepsEveryStarterWithItsFacts(): void
    {
        $runner = static fn ($n, $odds, $pos, $extra = []) => $extra + ['id' => "e{$n}", 'number' => $n, 'name' => "Dog {$n}", 'barrier' => $n, 'odds' => $odds,
            'open_odds' => $odds + 1, 'settling' => 9 - $n, 'margin' => 1.5, 'trainer' => ' T Smith ', 'jockey' => '', 'form' => '1234', 'details' => [], 'position' => $pos, 'note' => '', 'scratched' => false];
        $race = ['discipline' => 'G', 'meeting' => 'Sale', 'title' => 'R1 Maiden', 'distance' => 300, 'start' => '2026-12-14T08:00:00+00:00',
            'info' => ['Track: Good'], 'runners' => [$runner(1, 2.0, 2), $runner(2, 4.0, 1), $runner(3, 9.0, null, ['scratched' => true])]];

        $row = ResearchRaceModel::rowFor('abc', $race, '2026-12-14', 'GBR');
        $this->assertSame(['G', 'Sale', 'GBR', 2, '2', 4.0], [$row['discipline'], $row['meeting'], $row['country'], $row['field_size'], $row['winner_number'], $row['winner_odds']]);

        $runners = json_decode($row['runners'], true);
        $this->assertCount(2, $runners);               // scratched runner left out
        $this->assertSame(['n' => '1', 'name' => 'Dog 1', 'pos' => 2, 'odds' => 2, 'open' => 3, 'rank' => 1, 'bar' => 1, 'place' => 'inside'],
            array_intersect_key($runners[0], array_flip(['n', 'name', 'pos', 'odds', 'open', 'rank', 'bar', 'place'])));
        $this->assertContains('favourite', $runners[0]['traits']);
        $this->assertSame([1.5, 'T Smith', false], [$runners[0]['mar'], $runners[0]['train'], isset($runners[0]['jock'])]);
        $this->assertSame([[8, 'leader'], [7, 'pace']], array_map(static fn ($r) => [$r['settle'], $r['style']], $runners));

        $race['runners'] = [$runner(1, 2.0, null), $runner(2, 4.0, null)];
        $this->assertNull(ResearchRaceModel::rowFor('abc', $race, '2026-12-14', 'GBR')); // no result: not saved
    }

    public function testPullsTheNewestRacesNotSavedYetUpToTheLimit(): void
    {
        $feeds = new class () extends \App\Libraries\RacingFeeds {
            public array $days = [];

            public function ladbrokesMeetings(string $date, string $category): array
            {
                $this->days[] = $date;
                $race = static fn ($h, $status = 'Final') => ['id' => "{$date}-{$h}", 'status' => $status, 'start' => "{$date}T{$h}:00:00Z"];

                return ['meetings' => [['date' => $date, 'country' => 'AUS', 'races' => [$race('10'), $race('12'), $race('11'), $race('13', 'Open')]]]];
            }
        };
        $model = $this->createStub(ResearchRaceModel::class);
        $model->method('storedIds')->willReturnCallback(static fn (array $ids) => array_values(array_intersect($ids, ['2026-12-20-12'])));

        [$missing, $stored] = (new ReflectionMethod(ResearchPullService::class, 'missing'))->invoke(new ResearchPullService($feeds, $model), '2026-12-20', 'T');
        $this->assertSame(['2026-12-20-11' => ['2026-12-20', 'AUS'], '2026-12-20-10' => ['2026-12-20', 'AUS']], $missing);
        $this->assertSame(1, $stored);

        foreach ([-1, ResearchPullService::MAX_LIMIT + 1] as $limit) {
            try {
                ResearchPullService::start('T', $limit, '');
                $this->fail("{$limit} should be refused");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
