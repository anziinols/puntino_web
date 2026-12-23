<?php

use App\Libraries\AiFeatureService;
use App\Libraries\GuidelineUpdater;
use App\Libraries\OpenRouterService;
use App\Libraries\ReviewInsightsService;
use App\Models\AiGuidelineModel;
use App\Models\RaceAnalysisModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Guidelines are refined and added to, never rewritten, and proven ones from past versions come back.
 *
 * @internal
 */
final class GuidelineUpdaterTest extends CIUnitTestCase
{
    private const PROVEN  = ['attached' => 10, 'cited' => 8, 'hits' => 6, 'helped' => 6, 'hurt' => 1, 'no_effect' => 1, 'usual_pct' => 50, 'hit_pct' => 75];
    private const FAILING = ['attached' => 10, 'cited' => 8, 'hits' => 2, 'helped' => 1, 'hurt' => 4, 'no_effect' => 3, 'usual_pct' => 50, 'hit_pct' => 25];
    private const HURTING = ['helped' => 1, 'hurt' => 6, 'no_effect' => 1] + self::FAILING;

    private static function g(string $text, string $scope = 'all', array $more = []): array
    {
        return ['text' => $text, 'applies_to' => $scope] + $more;
    }

    /** @param list<list<array>> $lists versions, oldest first; the last one is current */
    private function update(array $lists, array $records, array $changes = [], array $additions = [], array $manual = [], array $hurtIn = []): array
    {
        $versions = [];
        foreach ($lists as $i => $list) {
            $versions["V{$i}"] = ['list' => $list, 'manual' => in_array($i, $manual, true)];
        }
        $start = GuidelineUpdater::start(end($lists), $versions, $records, config('Ai'));

        return GuidelineUpdater::apply($start, $changes, $additions, $records, config('Ai'), $hurtIn);
    }

    private static function texts(array $out): array
    {
        return array_column($out['list'], 'text');
    }

    public function testNothingProposedKeepsEveryGuidelineWordForWord(): void
    {
        $list = [self::g('Rule one', 'T', ['support' => 4]), self::g('Another matter entirely')];
        $out  = $this->update([$list], []);

        $this->assertSame($list, $out['list']);
        $this->assertSame('no changes', GuidelineUpdater::describe($out['log']));
    }

    public function testProvenPastGuidelineComesBackAndOthersDoNot(): void
    {
        $out = $this->update([
            [self::g('Back wet winners on heavy tracks', 'T'), self::g('Fade every wide barrier'), self::g('Hardly ever used idea')],
            [self::g('Current rule')],
        ], ['back wet winners on heavy tracks' => self::PROVEN, 'fade every wide barrier' => self::FAILING]);

        $this->assertSame(['Current rule', 'Back wet winners on heavy tracks'], self::texts($out));
        $this->assertSame('1 brought back', GuidelineUpdater::describe($out['log']));
    }

    public function testAGuidelineAnAdminRemovedStaysOut(): void
    {
        $records = ['wet rule' => self::PROVEN];
        $lists   = [[self::g('Wet rule'), self::g('Current rule')], [self::g('Current rule')], [self::g('Current rule')]];

        $this->assertSame(['Current rule'], self::texts($this->update($lists, $records, manual: [1])));
        $this->assertSame(['Current rule', 'Wet rule'], self::texts($this->update($lists, $records))); // dropped by the AI: back
    }

    public function testOnlyAFailingGuidelineCanBeChangedAndOnlyWithAReviewWhereItHurt(): void
    {
        $list    = [self::g('Good rule'), self::g('Untested thing'), self::g('Unclear one'), self::g('Bad advice', 'T', ['distance' => 'staying'])];
        $records = ['good rule' => self::PROVEN, 'unclear one' => ['hit_pct' => 60] + self::FAILING, 'bad advice' => self::FAILING];
        $hurtIn  = array_fill_keys(['good rule', 'untested thing', 'unclear one', 'bad advice'], ['R2']);

        foreach (['refine', 'retire'] as $action) {
            $all = array_map(static fn ($n) => ['action' => $action, 'id' => "g{$n}", 'text' => "Reworded {$n}", 'reviews' => ['R2'], 'reason' => 'Why'], [1, 2, 3, 4]);
            $out = $this->update([$list], $records, $all, [], [], $hurtIn);
            $this->assertSame(array_slice($list, 0, 3), array_slice($out['list'], 0, 3));
            $this->assertCount(3, $out['log']['refused']);
            $this->assertStringContainsString('Locked', $out['log']['refused'][0]['reason']);
            $this->assertStringContainsString('too few', $out['log']['refused'][1]['reason']);

            // Failing, but the review named is not one where it hurt: kept
            $all[3]['reviews'] = ['R9'];
            $this->assertSame($list, $this->update([$list], $records, $all, [], [], $hurtIn)['list']);
        }

        $out = $this->update([$list], $records, [['action' => 'refine', 'id' => 'G4', 'text' => 'Better advice', 'applies_to' => 'dogs', 'reviews' => ['r2']]], [], [], $hurtIn);
        $this->assertEquals(self::g('Better advice', 'T', ['distance' => 'staying', 'was' => ['Bad advice']]), $out['list'][3]);
    }

    public function testStatusAndScore(): void
    {
        $config = config('Ai');
        $this->assertSame([5, -5, 0], [GuidelineUpdater::score(self::PROVEN), GuidelineUpdater::score(self::HURTING), GuidelineUpdater::score(null)]);
        $this->assertSame('failing', GuidelineUpdater::status(self::FAILING, $config));
        $this->assertSame('retiring', GuidelineUpdater::status(self::HURTING, $config));
        $this->assertSame('mixed', GuidelineUpdater::status(['hit_pct' => 60] + self::HURTING, $config)); // its tips hit more than usual
        $this->assertSame('mixed', GuidelineUpdater::status(['helped' => 4, 'hurt' => 6, 'hit_pct' => 60] + self::HURTING, $config)); // helps nearly as often
        $this->assertSame('no_effect', GuidelineUpdater::status(['helped' => 1, 'hurt' => 1, 'no_effect' => 6] + self::FAILING, $config));
        $this->assertSame('new', GuidelineUpdater::status(['cited' => 4] + self::HURTING, $config));
    }

    public function testAGuidelineThatKeepsHurtingIsRetiredUnlessItIsRefined(): void
    {
        $list = [self::g('Hurtful advice'), self::g('Unjudged')];
        $out  = $this->update([$list], ['hurtful advice' => self::HURTING], [], [self::g('Hurtful advice!')]);
        $this->assertSame(['Unjudged'], self::texts($out)); // and it does not come straight back as a new one
        $this->assertStringContainsString('hurt 6 times and helped 1', $out['log']['retired'][0]['reason']);

        $refine = [['action' => 'refine', 'id' => 'G1', 'text' => 'Mended', 'reviews' => ['R1']]];
        $out    = $this->update([$list], ['hurtful advice' => self::HURTING], $refine, [], [], ['hurtful advice' => ['R1']]);
        $this->assertSame(['Mended', 'Unjudged'], self::texts($out));

        // A third failed version ends it: no more refining
        $lists   = [[self::g('One')], [self::g('Two', 'all', ['was' => ['One']])], [self::g('Three', 'all', ['was' => ['Two', 'One']])]];
        $records = array_fill_keys(['one', 'two', 'three'], self::FAILING);
        $out     = $this->update($lists, $records, $refine, [], [], ['three' => ['R1']]);
        $this->assertSame([], $out['list']);
        $this->assertStringContainsString('3 versions', $out['log']['retired'][0]['reason']);
        $this->assertCount(1, $this->update(array_slice($lists, 0, 2), $records)['list']); // two failed: still a chance
    }

    public function testOnlyTheBestVersionOfAGuidelineIsInUse(): void
    {
        $v1      = self::g('First wording');
        $v2      = self::g('Second wording entirely', 'all', ['was' => ['First wording']]);
        $better  = ['helped' => 7] + self::PROVEN;
        $records = ['first wording' => $better, 'second wording entirely' => self::PROVEN];

        // Both proven and out of use: only the better one comes back
        $out = $this->update([[$v1], [$v2], [self::g('Current rule')]], $records);
        $this->assertSame(['Current rule', 'First wording'], self::texts($out));

        // Both in use: the better one stays, the other is logged
        $out = $this->update([[$v1], [$v2], [$v2, self::g('Current rule'), $v1]], $records);
        $this->assertSame(['Current rule', 'First wording'], self::texts($out));
        $this->assertSame('Second wording entirely', $out['log']['merged'][0]['from']);
    }

    public function testVersionsAreWorkedOutFromTheSavedLists(): void
    {
        $long  = 'Do not move runners above their market baseline on recent wins alone';
        $lists = [
            [self::g($long, 'T'), self::g('Greyhounds drawn wide lose ground', 'G')],
            [self::g($long . ' or a class drop', 'T'), self::g('Something wholly different about jockeys', 'G')], // reworded before 'was' existed; the other replaced
            [self::g('Short and new', 'T', ['was' => [$long . ' or a class drop']])],                            // reworded with 'was'
        ];
        $versions = array_map(static fn ($l, $i) => ['list' => $l, 'manual' => $i === 3, 'at' => "2026-12-0{$i}"], $lists, [1, 2, 3]);
        $f        = GuidelineUpdater::lineages($versions, [mb_strtolower($long) => self::PROVEN, mb_strtolower($long) . ' or a class drop' => self::HURTING], config('Ai'));

        $this->assertCount(3, $f);
        $this->assertSame([5, -5, 0], array_column($f[0]['versions'], 'score'));
        $this->assertSame(['proven', 'retiring', 'new'], array_column($f[0]['versions'], 'status'));
        $this->assertSame([null, 'worse', null], array_column($f[0]['versions'], 'change'));
        $this->assertSame([['short and new'], '', 1], [$f[0]['active'], $f[0]['end'], $f[0]['failed']]);
        $this->assertSame([[], 'dropped', '2026-12-02'], [$f[1]['active'], $f[1]['end'], $f[1]['last']]);
        $this->assertSame('hand', $f[2]['end']);

        // The best proven version comes back, also when only the saved lists link them
        $out = $this->update(array_slice($lists, 0, 2), [mb_strtolower($long) => self::PROVEN, mb_strtolower($long) . ' or a class drop' => self::HURTING]);
        $this->assertSame([$long, 'Something wholly different about jockeys'], self::texts($out));
    }

    public function testARefinedGuidelineThatFailsGetsItsProvenWordingBack(): void
    {
        $new = self::g('Reworded badly', 'T', ['was' => ['Original wording']]);
        $out = $this->update([[self::g('Original wording', 'T')], [$new]], ['original wording' => self::PROVEN, 'reworded badly' => self::FAILING]);
        $this->assertSame(['Original wording'], self::texts($out));
        $this->assertSame(['Reworded badly'], $out['list'][0]['was']);

        // While the new wording is not failing, the old one is not brought back beside it
        $out = $this->update([[self::g('Original wording', 'T')], [$new]], ['original wording' => self::PROVEN]);
        $this->assertSame(['Reworded badly'], self::texts($out));
    }

    public function testMergingNeverDropsAGoodOrUnjudgedGuideline(): void
    {
        $lists = [[self::g('Proven wording here')], [self::g('Same idea said differently')]];
        $merge = [['action' => 'merge', 'id' => 'P1', 'into' => 'G1', 'text' => 'Combined']];

        // The proven past one is not given up for one without a record, and that one is left alone
        $out = $this->update($lists, ['proven wording here' => self::PROVEN], $merge);
        $this->assertSame(['Same idea said differently', 'Proven wording here'], self::texts($out));

        // Both proven: one is enough, and its wording stays
        $out = $this->update($lists, ['proven wording here' => self::PROVEN, 'same idea said differently' => self::PROVEN], $merge);
        $this->assertSame(['Same idea said differently'], self::texts($out));
        $this->assertSame(['Proven wording here'], $out['list'][0]['was']);
    }

    public function testPastResultsAreListedAndFailedOrRemovedOnesStayOut(): void
    {
        $lists   = [[self::g('Failed idea'), self::g('Removed idea'), self::g('Never cited')], [self::g('Failed idea'), self::g('Never cited')], [self::g('Current rule')]];
        $records = ['failed idea' => self::FAILING];
        $start   = GuidelineUpdater::start(end($lists), array_map(static fn ($l, $i) => ['list' => $l, 'manual' => $i === 1], $lists, [0, 1, 2]), $records, config('Ai'));

        $this->assertSame(['Failed idea', 'failing'], [$start['past'][0]['text'], $start['past'][0]['status']]);
        $this->assertCount(3, $start['past']);
        $out = $this->update($lists, $records, [], [self::g('Failed idea!'), self::g('Removed idea'), self::g('Fresh thought')], [1]);
        $this->assertSame(['Current rule', 'Fresh thought'], self::texts($out));
        $this->assertCount(2, $out['log']['refused']);
    }

    public function testAdditionsAreCountedFromTheReviewsNamed(): void
    {
        $rows = [self::row('T', true), self::row('T', false), self::row('T', false), self::row('G', false)];
        [$ok, $refused] = GuidelineUpdater::backed([
            self::g('Backed', 'T', ['reviews' => ['R1', 'R2', 'R3', 'R4'], 'support' => 9]),
            self::g('Repeats and made-up ids', 'T', ['reviews' => ['R1', 'R1', 'R2', 'R77', 'x']]),
            self::g('Only a claim', 'T', ['support' => 9]),
        ], $rows, config('Ai'));

        $this->assertSame([['Backed'], [3]], [array_column($ok, 'text'), array_column($ok, 'support')]);
        $this->assertCount(2, $refused);
    }

    public function testNewGuidelinesAreLimitedAndNearCopiesSkipped(): void
    {
        $out = $this->update([[self::g('Known bad idea')], [self::g('Move up runners dropping in class at this distance')]], ['known bad idea' => self::FAILING], [], [
            self::g('Move up runners dropping in class at the distance'), self::g('Known bad idea'),
            self::g('Alpha'), self::g('Bravo'), self::g('Charlie'), self::g('Delta'),
        ]);

        $this->assertSame(['Move up runners dropping in class at this distance', 'Alpha', 'Bravo', 'Charlie'], self::texts($out));
    }

    public function testAFullListOnlyMakesRoomByDroppingOneThatWasNoHelp(): void
    {
        $words = ['wet', 'class', 'pace', 'draw', 'gear', 'weight', 'trainer', 'jockey', 'rail', 'spell', 'odds', 'sprint', 'stay', 'box', 'form', 'margin', 'speed', 'barrier', 'track', 'drift'];
        $list  = array_map(static fn ($w) => self::g(strrev($w) . ' ' . $w . ' ' . md5($w)), $words);
        $this->assertCount(config('Ai')->insightsMaxGuidelines, $list);

        $this->assertSame(array_column($list, 'text'), self::texts($this->update([$list], [], [], [self::g('Newcomer')])));

        $unused = ['attached' => 30, 'cited' => 0, 'hits' => 0, 'helped' => 0, 'hurt' => 0, 'no_effect' => 0, 'usual_pct' => 0, 'hit_pct' => 0];
        $out    = $this->update([$list], [GuidelineUpdater::key($list[4]['text']) => $unused], [], [self::g('Newcomer')]);
        $this->assertCount(20, $out['list']);
        $this->assertContains('Newcomer', self::texts($out));
        $this->assertNotContains($list[4]['text'], self::texts($out));
    }

    /** One reviewed analysis citing (or not) a guideline. */
    private static function row(string $type, bool $hit, ?string $cites = null, string $verdict = 'helped', string $version = 'V0'): array
    {
        return [
            'race_title' => 'R1', 'race_date' => '2026-12-20', 'model' => 'm', 'reviewed_at' => '2026-12-20 01:00:00', 'pre_race' => null,
            'discipline' => $type, 'guideline_id' => $version,
            'analysis'   => json_encode(['references' => $cites === null ? [] : [['ref' => 'G1', 'kind' => 'guideline', 'text' => $cites]]]),
            'review'     => json_encode(['verdict' => $hit ? 'hit' : 'miss', 'references_check' => $cites === null ? [] : [['ref' => 'G1', 'kind' => 'guideline', 'text' => $cites, 'verdict' => $verdict, 'note' => '']]]),
        ];
    }

    public function testRecordsCompareWithTheUsualRateOfTheSameRaceType(): void
    {
        $rows = [
            ...array_fill(0, 4, self::row('T', true, 'Wet rule')), self::row('T', false, 'Wet rule', 'hurt'),
            ...array_fill(0, 5, self::row('T', false)),
            ...array_fill(0, 10, self::row('G', true)), // greyhound hits do not raise the bar for a thoroughbred rule
        ];
        $r = GuidelineUpdater::records($rows, ['V0' => ['list' => [self::g('Wet rule', 'T')], 'manual' => false]])['wet rule'];

        $this->assertSame([10, 5, 80, 40, 4, 1], [$r['attached'], $r['cited'], $r['hit_pct'], $r['usual_pct'], $r['helped'], $r['hurt']]);
        $this->assertSame('proven', GuidelineUpdater::status($r, config('Ai')));
        $this->assertSame('new', GuidelineUpdater::status(['cited' => 4] + $r, config('Ai')));
    }

    /** @return array{0: ReviewInsightsService, 1: object} the service and what it sent and saved */
    private function service(array $answer): array
    {
        $seen = (object) ['sent' => '', 'saved' => null, 'updated' => null];
        $ai   = $this->createStub(OpenRouterService::class);
        $ai->method('chat')->willReturnCallback(static function ($feature, $messages) use ($answer, $seen) {
            $seen->sent = json_encode($messages, JSON_UNESCAPED_UNICODE);

            return ['content' => json_encode($answer), 'finish' => 'stop', 'reasoning' => '', 'model' => 'fake', 'usage' => []];
        });
        $features = $this->createStub(AiFeatureService::class);
        $features->method('settings')->willReturn(['enabled' => true, 'prompt' => 'P', 'context' => '']);
        $features->method('contextParts')->willReturn([]);

        $old   = ['id' => 'V0', 'guidelines' => json_encode([self::g('Wet rule', 'T')]), 'model' => 'm'];
        $now   = ['id' => 'V1', 'guidelines' => json_encode([self::g('Current rule', 'T')]), 'model' => 'm', 'report' => null];
        $model = $this->createStub(AiGuidelineModel::class);
        $model->method('lists')->willReturn([$old, $now]);
        $model->method('current')->willReturnCallback(static fn () => ($seen->saved ?? []) + $now);
        $model->method('insert')->willReturnCallback(static function ($row) use ($seen) {
            $seen->saved = $row;

            return true;
        });
        $model->method('update')->willReturnCallback(static function ($id, $row) use ($seen) {
            $seen->updated = [$id, $row];

            return true;
        });
        $analyses = $this->createStub(RaceAnalysisModel::class);
        $analyses->method('reviewed')->willReturn([...array_fill(0, 5, self::row('T', true, 'Wet rule')), ...array_fill(0, 3, self::row('T', false, null, '', 'V1'))]);

        return [new ReviewInsightsService($ai, $features, $model, $analyses), $seen];
    }

    public function testAnUpdateBringsBackAndAddsButLeavesAnUnjudgedGuidelineAlone(): void
    {
        [$service, $seen] = $this->service(['changes' => [
            ['action' => 'refine', 'id' => 'G1', 'text' => 'Sharper current rule', 'reviews' => ['R1'], 'reason' => 'Vague'],
            ['action' => 'add', 'text' => 'Supported idea', 'applies_to' => 'T', 'reviews' => ['R6', 'R7', 'R8']],
            ['action' => 'add', 'text' => 'One-off idea', 'applies_to' => 'T', 'reviews' => ['R6']],
        ], 'summary' => 'S']);
        $saved = $service->generate('U');

        $this->assertSame(['Current rule', 'Wet rule', 'Supported idea'], array_column($saved['list'], 'text'));
        $this->assertSame('1 brought back, 1 added', GuidelineUpdater::describe($saved['reportData']['changes']));
        $this->assertCount(2, $saved['reportData']['changes']['refused']);
        foreach (['P1', 'proven', 'R8'] as $expected) {
            $this->assertStringContainsString($expected, $seen->sent);
        }
    }

    public function testNoNewVersionWhenNothingChanges(): void
    {
        [$service, $seen] = $this->service(['changes' => [['action' => 'retire', 'id' => 'P1', 'reason' => 'Outdated']]]);
        $saved = $service->generate('U');

        $this->assertTrue($saved['unchanged']);
        $this->assertSame(['Current rule'], array_column($saved['list'], 'text'));
        $this->assertNull($seen->saved);                                   // no version saved
        $this->assertSame('V1', $seen->updated[0]);                        // only the report of the current one
        $this->assertSame(['report'], array_keys($seen->updated[1]));
        $this->assertSame(8, json_decode($seen->updated[1]['report'], true)['checked']['reviews']);
        $this->assertStringNotContainsString('analysis_assessment', $seen->sent); // guidelines only: the report is another feature
    }

    public function testAnAnswerWithoutChangesSavesNothing(): void
    {
        [$service, $seen] = $this->service(['guidelines' => [self::g('A whole new list')]]);

        try {
            $service->generate('U');
            $this->fail('No exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('left as they are', $e->getMessage());
        }
        $this->assertNull($seen->saved);
    }
}
