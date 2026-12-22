<?php

use App\Libraries\AnalysisStats;
use App\Libraries\RaceAnalysisService;
use App\Libraries\RaceReviewService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The analysis's reasoning trail: each pick's advantages, risks and cited references (guidelines G…, past-race case
 * notes C…, winner profiles P), why it sits at its position, the review's verdict on each reference, and the
 * Analysis page's counts per reference.
 *
 * @internal
 */
final class AnalysisReferencesTest extends CIUnitTestCase
{
    private const SOURCES = [
        'G1' => ['kind' => 'guideline', 'text' => 'Respect big firmers'],
        'G3' => ['kind' => 'guideline', 'text' => 'Box 1 at 300m'],
        'C1' => ['kind' => 'case', 'text' => '2026-12-15 Ballarat – Race 4', 'analysis_id' => 'A1'],
        'P'  => ['kind' => 'profiles', 'text' => 'Winner profiles of past races like this one'],
    ];

    public function testPointsKeepShortListsAndOnlyOfferedRefs(): void
    {
        $x = RaceAnalysisService::points([
            'advantages' => ['Firmed $5 to $3', '', 'Box 1', 'Fastest time', 'a fourth one'],
            'risks'      => 'Slow away last start',
            'refs'       => ['g1', 'G2', 'C1', 'G1', 'P'],
        ], array_keys(self::SOURCES));

        $this->assertSame(['Firmed $5 to $3', 'Box 1'], $x['advantages']); // first 3 items, blanks dropped
        $this->assertSame(['Slow away last start'], $x['risks']);
        $this->assertSame(['G1', 'C1', 'P'], $x['refs']);                   // G2 was not offered; no duplicates

        $this->assertSame(['advantages' => [], 'risks' => [], 'refs' => []], RaceAnalysisService::points(null));
    }

    public function testRankReasonNamesTheChanceAndTheNeighbours(): void
    {
        $field = ['3' => ['name' => 'Alpha'], '5' => ['name' => 'Bravo'], '7' => ['name' => 'Charlie']];
        $order = ['3', '5', '7'];
        $p     = ['3' => 0.30, '5' => 0.24, '7' => 0.18];
        $mkt   = ['3' => 0.32, '5' => 0.20, '7' => 0.18];

        $this->assertSame('Ranked 2nd: final win chance 24% (market 20%, AI +4). Behind #3 Alpha (30%), ahead of #7 Charlie (18%).',
            RaceAnalysisService::rankReason(1, $order, $p, $mkt, ['3' => -2, '5' => 4, '7' => 0], $field));
        $this->assertSame('Ranked 1st: final win chance 30% (market 32%, AI -2). Ahead of #5 Bravo (24%).',
            RaceAnalysisService::rankReason(0, $order, $p, $mkt, ['3' => -2, '5' => 4, '7' => 0], $field));
        $this->assertStringContainsString('(market 18%, not adjusted). Behind #5 Bravo (24%).',
            RaceAnalysisService::rankReason(2, $order, $p, $mkt, ['7' => 0], $field));
    }

    public function testRatePutsThePointsAndTheRankReasonOnEachPick(): void
    {
        $runners = array_map(static fn ($n, $o) => ['number' => (string) $n, 'name' => "R{$n}", 'odds' => $o], [1, 2, 3, 4], [2.0, 4.0, 6.0, 10.0]);
        $service = (new ReflectionClass(RaceAnalysisService::class))->newInstanceWithoutConstructor();
        $out     = $service->rate(['ratings' => [
            ['number' => 2, 'adjust' => 3, 'reason' => 'Firmed', 'advantages' => ['Firmed'], 'risks' => ['Wide'], 'refs' => ['G1', 'X9']],
        ]], $runners, new \Config\Ai(), ['G1']);

        $two = array_values(array_filter($out['picks'], static fn ($p) => $p['number'] === '2'))[0];
        $this->assertSame([['Firmed'], ['Wide'], ['G1']], [$two['advantages'], $two['risks'], $two['refs']]);
        $this->assertStringStartsWith('Ranked ', $two['rank_reason']);
        $this->assertSame([], $out['picks'][0]['number'] === '2' ? [] : $out['picks'][0]['refs']); // unrated runners cite nothing
    }

    public function testReferencesListWhatWasCitedAndByWhichTips(): void
    {
        $tips = [
            ['number' => '4', 'refs' => ['G1', 'C1']],
            ['number' => '2', 'refs' => ['C1']],
            null,                                   // no value bet
            ['number' => '9', 'refs' => []],
        ];
        $refs = RaceAnalysisService::references([
            ['ref' => 'c1', 'how' => 'Wide boxes won there'],
            ['ref' => 'G2', 'how' => 'not offered'],
            ['ref' => 'P', 'how' => 'On-pace types win most'],
        ], self::SOURCES, $tips);

        $this->assertSame(['G1', 'C1', 'P'], array_column($refs, 'ref'));            // in the order offered; G3 not cited
        $this->assertSame(['4'], $refs[0]['runners']);
        $this->assertSame('', $refs[0]['how']);                                        // cited by a tip, not explained
        $this->assertSame(['4', '2'], $refs[1]['runners']);
        $this->assertSame(['Wide boxes won there', 'A1'], [$refs[1]['how'], $refs[1]['analysis_id']]);
        $this->assertSame([], $refs[2]['runners']);
    }

    public function testReviewJudgesOnlyTheReferencesTheAnalysisCited(): void
    {
        $analysis = ['references' => [['ref' => 'G1', 'kind' => 'guideline', 'text' => 'Respect big firmers'], ['ref' => 'C1', 'kind' => 'case', 'text' => 'Ballarat R4']]];
        $checks   = RaceReviewService::referencesCheck([
            ['ref' => 'g1', 'verdict' => 'Hurt', 'note' => 'The firmer ran last.'],
            ['ref' => 'G1', 'verdict' => 'helped'],      // duplicate
            ['ref' => 'G7', 'verdict' => 'helped'],      // not cited
            ['ref' => 'C1', 'verdict' => 'maybe'],
        ], $analysis);

        $this->assertSame([
            ['ref' => 'G1', 'kind' => 'guideline', 'text' => 'Respect big firmers', 'verdict' => 'hurt', 'note' => 'The firmer ran last.'],
            ['ref' => 'C1', 'kind' => 'case', 'text' => 'Ballarat R4', 'verdict' => '', 'note' => ''],
        ], $checks);
        $this->assertSame([], RaceReviewService::referencesCheck([['ref' => 'G1']], []));
    }

    public function testAnalysisPageCountsEachReference(): void
    {
        $refs     = [];
        $analysis = [
            'picks'      => [['number' => '1', 'refs' => ['G1', 'C1']], ['number' => '2', 'refs' => ['C2']], ['number' => '3', 'refs' => []]],
            'references' => [
                ['ref' => 'G1', 'kind' => 'guideline', 'text' => 'Respect big firmers'],
                ['ref' => 'C1', 'kind' => 'case', 'text' => 'Ballarat R4'],
                ['ref' => 'C2', 'kind' => 'case', 'text' => 'Sale R2'],
            ],
        ];
        $review = ['references_check' => [['ref' => 'G1', 'verdict' => 'hurt'], ['ref' => 'C1', 'verdict' => 'helped'], ['ref' => 'C2', 'verdict' => 'no_effect']]];

        AnalysisStats::countReferences($refs, $analysis, $review, true, ['1' => 5, '2' => 2, '3' => 1]);
        // the same guideline wording in a later analysis adds to the same row
        AnalysisStats::countReferences($refs, ['picks' => [['number' => '4', 'refs' => ['G2']]],
            'references' => [['ref' => 'G2', 'kind' => 'guideline', 'text' => 'Respect BIG firmers']]], [], false, ['4' => 1]);

        $g = $refs['g:respect big firmers'];
        $this->assertSame([2, 1, 2, 1, 0, 1], [$g['analyses'], $g['hits'], $g['picks'], $g['picksPlaced'], $g['helped'], $g['hurt']]);

        // two case notes in one analysis count it once
        $c = $refs['case'];
        $this->assertSame([1, 1, 2, 1, 1, 0, 1], [$c['analyses'], $c['hits'], $c['picks'], $c['picksPlaced'], $c['helped'], $c['hurt'], $c['noEffect']]);
    }

    public function testEveryGuidelineGetsImportancePointsForTheRace(): void
    {
        $out = RaceAnalysisService::guidelineScores([
            ['ref' => 'g1', 'points' => '8/10', 'runners' => [4, 99], 'why' => 'Two big firmers'],
            ['ref' => 'G1', 'points' => 1], ['ref' => 'G9', 'points' => 5], ['ref' => 'C1', 'points' => 5], 'junk',
        ], self::SOURCES, ['4', '7'], ['G1']);

        $this->assertSame([
            ['ref' => 'G1', 'text' => 'Respect big firmers', 'points' => 8, 'why' => 'Two big firmers', 'runners' => ['4'], 'used' => true],
            ['ref' => 'G3', 'text' => 'Box 1 at 300m', 'points' => null, 'why' => '', 'runners' => [], 'used' => false], // skipped by the AI
        ], $out);
        $this->assertSame([10, 0], array_column(RaceAnalysisService::guidelineScores([['ref' => 'G1', 'points' => 14], ['ref' => 'G3', 'points' => -2]], self::SOURCES, [], []), 'points'));

        // The reviewer judges only scored ones, with a known verdict
        $check = RaceReviewService::scoresCheck([['ref' => 'G1', 'verdict' => 'Too_High', 'note' => 'Mattered less'], ['ref' => 'G3', 'verdict' => 'right'], ['ref' => 'G1', 'verdict' => 'right']], ['guideline_scores' => $out]);
        $this->assertSame([['ref' => 'G1', 'text' => 'Respect big firmers', 'points' => 8, 'verdict' => 'too_high', 'note' => 'Mattered less']], $check);
        $this->assertSame([], RaceReviewService::scoresCheck([['ref' => 'G1', 'verdict' => 'right']], [])); // older analyses
    }

    public function testImportanceIsAveragedPerGuideline(): void
    {
        $row = static fn (?int $points, string $verdict) => ['discipline' => 'T', 'guideline_id' => 'V', 'analysis' => json_encode(['guideline_scores' => [['ref' => 'G1', 'text' => 'Rule', 'points' => $points]]]),
            'review' => json_encode(['verdict' => 'hit', 'guideline_scores_check' => $verdict === '' ? [] : [['ref' => 'G1', 'text' => 'Rule', 'verdict' => $verdict]]])];
        $r = \App\Libraries\GuidelineUpdater::records([$row(8, 'too_high'), $row(3, 'right'), $row(null, '')], ['V' => ['list' => [['text' => 'Rule', 'applies_to' => 'all']], 'manual' => false]])['rule'];

        $this->assertSame([3, 2, 5.5, 1, 0, 0], [$r['attached'], $r['scored'], $r['importance'], $r['too_high'], $r['too_low'], $r['cited']]);
    }
}
