<?php

namespace App\Libraries;

use Throwable;

/**
 * Case notes for the race analysis: the post-race reviews of the past races most like the one being analysed
 * (same race type; then the same distance band, course, track, start and class), each cut to what was tipped,
 * how it went, what won and the review's lessons.
 *
 * Guidelines keep only patterns seen in several reviews; these notes carry the single-race lessons that would
 * otherwise be lost, so they are shown as weaker evidence (see PROMPT). The ids shown are saved with the analysis
 * (race_analyses.case_ids) so the Analysis page can compare analyses made with and without them.
 */
class PastCases
{
    /** Most notes in one prompt. */
    public const MAX = 4;

    /** Reviewed races of the same type looked at to find the closest ones (newest first). */
    private const CANDIDATES = 300;

    /** Longest a note's free-text parts may be, in characters. */
    private const TEXT_MAX = 260;

    /** How the analysis must use the notes: weaker evidence than the guidelines and the race data. */
    public const PROMPT = 'These are single past cases, weaker evidence than the house guidelines and the winner-profile counts. '
        . 'Use a lesson only when this race clearly matches that case (same kind of race and the same situation, e.g. the same '
        . 'pace set-up, barrier or market move). Never let a case override clear evidence in the form, the market or the speed map. '
        . 'When cases disagree, weigh them against this race\'s data instead of following one. Cite a case by its id (C1, C2…) only '
        . 'where it changed a rating.';

    /**
     * Closest reviewed races to $race, best first.
     *
     * @return array{ids: list<string>, refs: array<string, array{id: string, label: string}>, text: string} ids of the
     *         race_analyses rows shown, and by reference (C1, C2…) with a label; text '' when there are none
     */
    public function forRace(array $race, string $raceId = '', int $max = self::MAX): array
    {
        $none = ['ids' => [], 'refs' => [], 'text' => ''];
        $key  = RaceProfiler::preRaceKey($race);

        if ($key['discipline'] === '' || $max <= 0) {
            return $none;
        }

        try {
            $rows = db_connect()->table('race_profiles p')
                ->select('p.race_analysis_id, p.race_id, p.meeting, p.distance_band, p.track, p.race_class, p.field_size, p.profile,'
                    . ' a.race_date, a.race_title, a.analysis, a.review')
                ->join('race_analyses a', 'a.id = p.race_analysis_id')
                ->where('p.discipline', $key['discipline'])
                ->where('p.race_id !=', $raceId)
                ->where('a.reviewed_at IS NOT NULL')
                ->where('a.variant !=', 'merger') // its lessons are about merging, not about reading a race
                ->orderBy('a.race_date', 'DESC')->orderBy('a.reviewed_at', 'DESC')
                ->limit(self::CANDIDATES)
                ->get()->getResultArray();
        } catch (Throwable $e) {
            // e.g. the race_profiles migration has not been run: analyse without case notes
            log_message('error', 'Past cases could not be read: {msg}', ['msg' => $e->getMessage()]);

            return $none;
        }

        $now = [
            'band'    => $key['distance_band'],
            'meeting' => mb_strtolower(trim((string) ($race['meeting'] ?? ''))),
            'track'   => $key['track'],
            'start'   => self::start($race['info'] ?? []),
            'class'   => RaceProfiler::raceClass((string) ($race['title'] ?? '')),
            'size'    => count(array_filter($race['runners'] ?? [], static fn ($r) => empty($r['scratched']))),
        ];

        $picked = [];
        foreach ($rows as $i => $row) {
            if (isset($picked[$row['race_id']])) {
                continue; // the same race analysed by two users: the newest review is enough
            }
            [$score, $why] = self::similarity($now, $row);
            if ($score > 0) {
                $picked[$row['race_id']] = ['score' => $score, 'order' => $i, 'why' => $why, 'row' => $row];
            }
        }

        uasort($picked, static fn ($a, $b) => [$b['score'], $a['order']] <=> [$a['score'], $b['order']]);
        $picked = array_slice(array_values($picked), 0, $max);

        if ($picked === []) {
            return $none;
        }

        $notes = $refs = [];
        foreach ($picked as $i => $p) {
            $notes[] = self::note($i + 1, $p['row'], $p['why']);
            $refs['C' . ($i + 1)] = ['id' => (string) $p['row']['race_analysis_id'], 'label' => self::label($p['row'])];
        }

        return [
            'ids'  => array_map(static fn ($p) => (string) $p['row']['race_analysis_id'], $picked),
            'refs' => $refs,
            'text' => 'Case notes: post-race reviews of the ' . count($notes) . ' past race' . (count($notes) === 1 ? '' : 's')
                . " most like this one, best match first.\n" . implode("\n\n", $notes),
        ];
    }

    /**
     * How alike a reviewed race is to the one analysed: [score, reasons]. A case must share the distance band or
     * the course (same race type is a given); score 0 means it is not shown.
     *
     * @param array{band: string, meeting: string, track: string, start: string, class: string, size: int} $now
     *
     * @return array{0: int, 1: list<string>}
     */
    public static function similarity(array $now, array $row): array
    {
        $profile = json_decode((string) ($row['profile'] ?? ''), true) ?: [];
        $then    = $profile['race'] ?? [];
        $same    = static fn (string $a, $b) => $a !== '' && mb_strtolower($a) === mb_strtolower((string) $b);

        $band    = $same($now['band'], $row['distance_band'] ?? '');
        $meeting = $same($now['meeting'], $row['meeting'] ?? '');

        if (! $band && ! $meeting) {
            return [0, []];
        }

        $score = 0;
        $why   = [];
        if ($band) {
            $score += 4;
            $why[] = 'same distance band';
        }
        if ($meeting) {
            $score += 3;
            $why[] = 'same course';
        }
        if ($same($now['track'], $row['track'] ?? '')) {
            $score += 2;
            $why[] = 'same track rating';
        }
        if ($same($now['start'], $then['start'] ?? '')) {
            $score++;
            $why[] = 'same start';
        }
        if ($same($now['class'], $row['race_class'] ?? '')) {
            $score++;
            $why[] = 'same class';
        }
        if ($now['size'] > 0 && (int) ($row['field_size'] ?? 0) > 0 && abs($now['size'] - (int) $row['field_size']) <= 2) {
            $score++;
            $why[] = 'similar field size';
        }

        return [$score, $why];
    }

    /** One case as a few short lines. */
    public static function note(int $n, array $row, array $why = []): string
    {
        $profile  = json_decode((string) ($row['profile'] ?? ''), true) ?: [];
        $review   = json_decode((string) ($row['review'] ?? ''), true) ?: [];
        $analysis = json_decode((string) ($row['analysis'] ?? ''), true) ?: [];
        $race     = $profile['race'] ?? [];
        $winner   = $profile['winner'] ?? [];
        $pos      = is_array($review['positions'] ?? null) ? $review['positions'] : [];

        $facts = array_filter([
            isset($race['distance_m']) ? $race['distance_m'] . 'm' : null,
            $race['track'] ?? null,
            ! empty($race['start']) ? $race['start'] . ' start' : null,
            ! empty($race['class']) ? $race['class'] : null,
            isset($race['field_size']) ? $race['field_size'] . ' runners' : null,
            ! empty($race['pace']) ? $race['pace'] . ' pace' : null,
        ]);

        $lines = ["Case C{$n}: " . self::label($row)
            . ($facts !== [] ? ' (' . implode(', ', $facts) . ')' : '') . ($why !== [] ? '. Match: ' . implode(', ', $why) : '') . '.'];

        // The tips and where they finished
        $tips = [];
        foreach (array_slice(array_values((array) ($analysis['picks'] ?? [])), 0, 4) as $i => $p) {
            if (is_array($p) && ($p['number'] ?? '') !== '') {
                $tips[] = 'pick ' . ($i + 1) . ' #' . $p['number'] . ' ' . ($p['name'] ?? '') . ' → ' . self::place($pos[(string) $p['number']] ?? null);
            }
        }
        foreach (['value', 'roughie'] as $role) {
            if (! empty($analysis[$role]['number'])) {
                $tips[] = $role . ' #' . $analysis[$role]['number'] . ' → ' . self::place($pos[(string) $analysis[$role]['number']] ?? null);
            }
        }
        $score = $review['score'] ?? (($picks = HitRule::picks($analysis)) !== [] && $pos !== [] ? HitRule::score($picks, $pos) : null);
        if ($tips !== []) {
            $lines[] = 'Tips: ' . implode('; ', $tips) . '.' . (is_array($score) ? ' ' . ($score['hit'] ? 'HIT' : 'MISS') . ': ' . HitRule::describe($score) . '.' : '');
        }

        // The winner
        $w = $winner + (is_array($review['winner'] ?? null) ? $review['winner'] : []);
        if (! empty($w['number'])) {
            $lines[] = 'Winner: #' . $w['number'] . ' ' . ($w['name'] ?? '')
                . (isset($w['odds']) ? ' ($' . $w['odds'] . ')' : '')
                . (! empty($winner['type_label']) ? ', ' . $winner['type_label'] : '')
                . (! empty($winner['barrier']) ? ', barrier ' . $winner['barrier'] : '') . '.';
        }

        foreach (['went_wrong' => 'What went wrong', 'winner_missed' => 'Why the winner was missed', 'lessons' => 'Lessons'] as $k => $label) {
            $text = self::text($review[$k] ?? null);
            if ($text !== '') {
                $lines[] = $label . ': ' . $text;
            }
        }

        return implode("\n", $lines);
    }

    /** "2026-12-15 Ballarat – Race 4": how a case is named to people. */
    public static function label(array $row): string
    {
        return trim(($row['race_date'] ?? '') . ' ' . trim(($row['meeting'] ?? '') . ' – ' . ($row['race_title'] ?? ''), ' –'));
    }

    /** "Start: Mobile" from the race info lines, lower-cased; '' when not given. */
    private static function start(array $info): string
    {
        foreach ($info as $line) {
            if (is_string($line) && preg_match('/^Start:\s*(.+)$/i', trim($line), $m)) {
                return mb_strtolower(trim($m[1]));
            }
        }

        return '';
    }

    private static function place(mixed $pos): string
    {
        $p = (int) $pos;

        return match (true) {
            $p === 1 => 'won',
            $p === 2 => '2nd',
            $p === 3 => '3rd',
            $p >= 4  => $p . 'th',
            default  => 'unplaced',
        };
    }

    /** A review field (string or list) as one line, cut to TEXT_MAX characters. */
    private static function text(mixed $v): string
    {
        $parts = array_filter(array_map(static fn ($x) => is_scalar($x) ? trim((string) $x) : '', is_array($v) ? $v : [$v]), static fn ($x) => $x !== '');
        // one sentence per item: "A. B." rather than "A.; B."
        $parts = array_map(static fn ($x) => preg_match('/[.!?…]$/u', $x) ? $x : $x . '.', $parts);
        $text  = preg_replace('/\s+/u', ' ', implode(' ', $parts)) ?? '';

        return mb_strlen($text) > self::TEXT_MAX ? rtrim(mb_substr($text, 0, self::TEXT_MAX - 1)) . '…' : $text;
    }
}
