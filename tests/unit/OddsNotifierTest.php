<?php

use App\Libraries\OddsNotifier;
use App\Libraries\RacingFeeds;
use App\Models\NotificationModel;
use App\Models\RaceAnalysisModel;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class OddsNotifierTest extends CIUnitTestCase
{
    private static function row(string $id = 'A', string $start = '+2 hours'): array
    {
        return ['id' => $id, 'user_id' => 'U', 'source' => 'ladbrokes', 'race_id' => 'race-' . $id, 'race_date' => '2026-12-25', 'race_title' => 'R5 Cup',
            'discipline' => 'G', 'meeting' => 'Sandown', 'generated_at' => '2026-12-25 01:00:00', 'pre_race' => json_encode(['start' => date('c', strtotime($start))])];
    }

    private static function race(array $odds, string $start = '+2 hours', bool $resulted = false): array
    {
        return ['start' => date('c', strtotime($start)), 'resulted' => $resulted,
            'runners' => array_map(static fn ($o, $i) => ['number' => $i + 1, 'odds' => $o], $odds, array_keys($odds))];
    }

    public function testNotifiesOnlyOnceTheRaceHasUsableOddsAndHasNotStarted(): void
    {
        $this->assertNull(OddsNotifier::notification(self::row(), self::race([0, 0, 0, 0])));
        $this->assertNull(OddsNotifier::notification(self::row(), self::race([2.5, 3.0, 0, 0]))); // under 75% priced
        $this->assertNull(OddsNotifier::notification(self::row(), self::race([2.5, 3.0, 4.0, 5.0], '-1 minute')));
        $this->assertNull(OddsNotifier::notification(self::row(), self::race([2.5, 3.0, 4.0, 5.0], resulted: true)));

        $note = OddsNotifier::notification(self::row(), self::race([2.5, 3.0, 4.0, 0]));
        $this->assertSame('Odds are in: Sandown R5 Cup', $note['title']);
        $this->assertSame('form-guide?source=ladbrokes&date=2026-12-25&category=G&race=race-A', $note['url']);
        $this->assertSame('A', $note['race_analysis_id']);
    }

    public function testCheckSkipsRunRacesSurvivesFeedErrorsAndRunsOncePerMinute(): void
    {
        $analyses = $this->createStub(RaceAnalysisModel::class);
        $analyses->method('waitingForOdds')->willReturn([self::row('A'), self::row('B'), self::row('OLD', '-3 hours')]);
        $feeds = $this->createMock(RacingFeeds::class);
        $feeds->expects($this->exactly(2))->method('ladbrokesRace')->willReturnCallback(static fn ($id) => $id === 'race-A'
            ? throw new RuntimeException('feed down') : ['race' => self::race([2.5, 3.0])]);
        $notes = $this->createMock(NotificationModel::class);
        $notes->expects($this->once())->method('addOnce')->willReturn(true);

        $notifier = new OddsNotifier($analyses, $notes, $feeds);
        $user     = 'U' . uniqid();
        $this->assertCount(1, $notifier->check($user));
        $this->assertSame([], $notifier->check($user)); // a second tab within the minute
    }
}
