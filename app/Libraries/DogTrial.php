<?php

namespace App\Libraries;

use App\Models\DogRunModel;
use App\Models\DogTrialModel;

/**
 * Judges our own 3 (DogScore) on every UK greyhound race since the trial began, also on those that ran while the computer was off
 * and no tickets were saved: once the results of a day are in the history of the dogs (DogHistory), it works out what the first 3
 * by the odds and our own 3 would have been in each race, and how many of them came in.
 *
 * It stays a fair test: only the days before the race count, and the weights are fixed. The odds are the starting prices, where
 * a saved ticket has those of the last two minutes, so the analysis page keeps the two apart.
 */
class DogTrial
{
    /** The first day of the trial. The weights were learned on the races before it. */
    private const FROM = '2026-12-31';

    public function __construct(
        private ?DogRunModel $runs = null,
        private ?DogTrialModel $trial = null,
    ) {
        $this->runs  ??= new DogRunModel();
        $this->trial ??= new DogTrialModel();
    }

    /**
     * For the background check: judges the next day that is in the history and was not judged yet.
     *
     * @return array{day: string, races: int}|null null = there is none
     */
    public function catchUp(): ?array
    {
        if ($this->runs->lastDay() === null || ! $this->trial->ready()) {
            return null;
        }
        $day = $this->trial->lastDay() ?? date('Y-m-d', strtotime(self::FROM) - DAY);

        while (($day = $this->runs->dayAfter($day)) !== null) {
            $races = $this->judge($day);
            if ($races !== []) { // none = no race of that day has all its prices and a clear result
                $this->trial->add($races);

                return ['day' => $day, 'races' => count($races)];
            }
        }

        return null;
    }

    /**
     * The totals of a period, as TicketStats::build() gives them for the saved races ('own').
     *
     * @return array{all: array, changed: array, surer: float, spread: float}
     */
    public function totals(string $from = '', string $to = ''): array
    {
        $totals = TicketStats::noOwn();
        foreach ($this->trial->ready() ? $this->trial->sums($from, $to) : [] as $r) {
            foreach ((int) $r['changed'] === 1 ? ['all', 'changed'] : ['all'] as $in) {
                $totals[$in]['races'] += (int) $r['races'];
                foreach (['odds', 'own'] as $whose) {
                    $totals[$in][$whose]['hits']   += (int) $r["{$whose}_hits"];
                    $totals[$in][$whose]['placed'] += (int) $r["{$whose}_placed"];
                }
            }
            $totals['surer']  += (float) $r['surer'];
            $totals['spread'] += (float) $r['spread'];
        }

        return $totals;
    }

    /**
     * What both threes did in the races of a day that have all their starting prices and a clear first three.
     *
     * @return list<array> rows of dog_trial
     */
    public function judge(string $day): array
    {
        $tracks = [];
        foreach ($this->runs->ofDay($day) as $run) {
            $tracks[$run['track']][$run['race_id']][] = $run;
        }

        $judged = [];
        foreach ($tracks as $track => $races) { // one track at a time: little memory
            $before = $this->runs->before(array_values(array_unique(array_column(array_merge(...$races), 'dog'))), $day);
            $traps  = [];
            foreach ($races as $id => $dogs) {
                if (in_array(null, array_column($dogs, 'said'), true)) {
                    continue;
                }
                $distance = (int) $dogs[0]['distance'];
                $traps[$distance] ??= $this->runs->traps($track, $distance, $day);

                $race = ['discipline' => 'G', 'runners' => array_map(static fn ($d) => ['number' => (int) $d['trap'], 'odds' => (float) $d['odds']], $dogs)];
                $runs = array_map(static fn ($dog) => $before[$dog] ?? [], array_column($dogs, 'dog', 'trap'));
                $own  = DogScore::of($race, ExoticChances::chances($race)['runners'], $runs, $traps[$distance], $day);
                $did  = TicketStats::ownResult($race, $own, array_map('intval', array_column($dogs, 'position', 'trap')));

                $judged[] = ['race_id' => $id, 'race_date' => $day, 'odds_placed' => $did['odds'], 'own_placed' => $did['own'], 'changed' => (int) $did['changed'], 'surer' => round($did['surer'], 5)];
            }
        }

        return $judged;
    }
}
