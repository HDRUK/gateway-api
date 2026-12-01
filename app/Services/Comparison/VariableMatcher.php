<?php

namespace App\Services\Comparison;

use App\Services\TypesenseService;

/**
 * Links the variables (structural metadata columns) of several datasets into
 * groups of variables that are alike, within each dataset and across them. A
 * variable is an array with `name` and, optionally, `table`, `description` and
 * `dataType` (the shape VariableIndex::documentsFor() produces).
 *
 * Two variables are scored with FieldComparator's word cosine, as dataset
 * descriptions are compared:
 *
 *  - name: read as words ("SystolicBP" and "systolic_bp" are alike), with a
 *    series number set aside. Names are the primary evidence.
 *  - description: counted only when both are descriptive enough; it can link
 *    names that differ, at less than a full score.
 *  - series number: "phq9_3" and "PHQ9_Q3" are the same item, "phq9_3" and
 *    "phq9_4" are not, however many words they share.
 *
 * Touches no database or search index, so it is unit tested on its own. It
 * reads words; an optional VariableAffinity can veto links on meaning.
 */
class VariableMatcher
{
    /** A description shorter than this (in words) is too generic to match on. */
    private const MIN_DESCRIPTION_WORDS = 4;

    /** The most a link on description alone can score: never "the same words". */
    private const DESCRIPTION_ONLY_CAP = 0.95;

    /** Factor when only one of two otherwise-alike names carries a series number. */
    private const SERIES_MISMATCH_FACTOR = 0.9;

    /**
     * A description word in at least this share of all the variables (and at
     * least MIN_VARIABLES_FOR_HABITS of them) is boilerplate: a standard line
     * every description ends with says nothing about any one variable.
     */
    private const BOILERPLATE_SHARE = 0.25;

    /** Below this many variables, nothing is common enough to be a habit. */
    private const MIN_VARIABLES_FOR_HABITS = 5;

    /**
     * A name word in at least this share of one dataset's variables is that
     * dataset's prefix ("w1_" on every wave 1 variable), not part of what a
     * variable measures. Stricter than for descriptions: names are short, so
     * a word in a third of them can still be the subject ("blood").
     */
    private const NAME_PREFIX_SHARE = 0.5;

    /** A word in more variables than this per dataset is too common to link on. */
    private const MAX_BLOCK_SIZE = 200;

    /** A token after the first that numbers an item or wave: "3", "w2", "wave2", "q7". */
    /** This might need changing as we may be assuming way too much from the underlying data */
    private const SERIES_TOKEN = '/^(?:(?:w|wave|t|time|q|item|visit|v|sweep|s|round|r)\d+|\d+)$/';

    /**
     * @param  float  $matchFrom  config comparison.variables.match_from
     * @param  VariableAffinity|null  $affinity  a second opinion on weak links; none means words alone decide
     * @param  float  $affinityMin  config comparison.variables.embedding_min; only used with an affinity
     */
    public function __construct(
        private readonly FieldComparator $comparator,
        private readonly float $matchFrom,
        private readonly ?VariableAffinity $affinity = null,
        private readonly float $affinityMin = 0.0,
    ) {
    }

    /**
     * Every variable is scored against every other, within a dataset as well as
     * across them, and linked from `matchFrom`. No dataset is the reference:
     * wave 2 links to wave 3 as readily as to wave 1, and the order the datasets
     * are given in changes nothing but the order of ties.
     *
     * A group is a star: a centre (the variable with the most links, then the
     * strongest) and every unclaimed variable linked directly to it. Not the
     * connected set: A~B~C~D would chain into one meaningless group, where a
     * star says only that each member is alike the centre, and how much. A
     * variable is in at most one group; one with no unclaimed link is in none.
     *
     * - groups: those spanning most datasets first, then the largest, then the
     *   strongest. A member is {variable, score (against the centre), centre,
     *   exact (its name is the centre's), ignored (name words set aside to link
     *   it, its own or the centre's, such as a "w1" prefix), set (which
     *   dataset), position (in it)}. A score of 1 is not "the same variable":
     *   it can be reached by ignoring a prefix or a series spelling; `exact`
     *   says whether the name is the same.
     * - coverage, per dataset: variables whose group reaches another dataset.
     *   Related variables within one dataset are linked, but not matched.
     * - unlinked, per dataset: variables in no group at all.
     *
     * With a VariableAffinity, a link resting on words alone (names that
     * differ, scoring below 1) is dropped when the affinity puts the two below
     * `affinityMin`, judged on the mean over every link between the same two
     * names. One that cannot be judged stands.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $sets  one list of variables per dataset
     * @return array{groups: array, coverage: array, unlinked: array}
     */
    public function link(array $sets): array
    {
        $sets = $this->prepareSets(array_values($sets));
        $groups = $this->groups($sets);

        $linked = array_fill(0, count($sets), []);
        $matched = array_fill(0, count($sets), []);
        foreach ($groups as $group) {
            $spanning = count(array_unique(array_column($group['members'], 'set'))) > 1;
            foreach ($group['members'] as $member) {
                $linked[$member['set']][$member['position']] = true;
                if ($spanning) {
                    $matched[$member['set']][$member['position']] = true;
                }
            }
        }

        return [
            'groups' => array_map(fn ($group) => array_diff_key($group, ['first' => 1]), $groups),
            'coverage' => array_map(fn (int $s) => $this->coverage(count($matched[$s]), count($sets[$s])), array_keys($sets)),
            'unlinked' => array_map(
                fn (int $s) => array_values(array_map(
                    fn (int $i) => $sets[$s][$i]['variable'],
                    array_diff(array_keys($sets[$s]), array_keys($linked[$s])),
                )),
                array_keys($sets),
            ),
        ];
    }

    /**
     * @param  array<int, array<int, array<string, mixed>>>  $sets  prepared variables, one list per dataset
     * @return array<int, array{label: string, score: float, members: array, first: int}>
     */
    private function groups(array $sets): array
    {
        $nodes = [];
        foreach ($sets as $set => $prepared) {
            foreach ($prepared as $position => $variable) {
                $nodes[] = ['set' => $set, 'position' => $position] + $variable;
            }
        }

        $links = $this->links($nodes, count($sets));

        $order = array_keys($nodes);
        $weight = fn (int $i) => [count($links[$i] ?? []), array_sum($links[$i] ?? [])];
        usort($order, fn ($x, $y) => [...$weight($y), $x] <=> [...$weight($x), $y]);

        $claimed = [];
        $groups = [];
        foreach ($order as $centre) {
            if (isset($claimed[$centre])) {
                continue;
            }
            $linked = array_diff_key($links[$centre] ?? [], $claimed);
            if ($linked === []) {
                continue;
            }
            arsort($linked);

            $claimed[$centre] = true;
            $claimed += array_fill_keys(array_keys($linked), true);
            $groups[] = $this->group($nodes, $centre, $linked);
        }

        $key = function (array $group) {
            $spans = count(array_unique(array_column($group['members'], 'set')));

            return [$spans > 1 ? 0 : 1, -$spans, -count($group['members']), -$group['score'], $group['first']];
        };
        usort($groups, fn ($x, $y) => $key($x) <=> $key($y));

        return $groups;
    }

    /**
     * @param  array<int, float>  $linked  member node => its score against the centre
     */
    private function group(array $nodes, int $centre, array $linked): array
    {
        $scores = [$centre => 1.0] + $linked;

        $members = [];
        foreach ($scores as $i => $score) {
            $members[] = [
                'variable' => $nodes[$i]['variable'],
                'score' => round($score, 6),
                'centre' => $i === $centre,
                'exact' => $nodes[$i]['nameKey'] === $nodes[$centre]['nameKey'],
                'ignored' => $i === $centre
                    ? []
                    : array_values(array_unique([...$nodes[$i]['ignored'], ...$nodes[$centre]['ignored']])),
                'set' => $nodes[$i]['set'],
                'position' => $nodes[$i]['position'],
                'node' => $i,
            ];
        }
        // The centre first, then the most alike to it.
        usort($members, fn ($x, $y) => [$y['centre'], $y['score'], $x['node']] <=> [$x['centre'], $x['score'], $y['node']]);

        $common = null;
        foreach (array_keys($scores) as $i) {
            $common = $common === null ? $nodes[$i]['words'] : array_intersect($common, $nodes[$i]['words']);
        }

        return [
            'label' => $this->label($nodes[$centre], $common ?? []),
            'score' => round(array_sum($linked) / count($linked), 6),
            'members' => array_map(fn ($m) => array_diff_key($m, ['node' => 1]), $members),
            'first' => min(array_keys($scores)),
        ];
    }

    /**
     * The words every member shares, in the order the centre's name has them,
     * with the connecting words between them kept ("age at interview"). The
     * centre's own name when they share none.
     *
     * @param  string[]  $common
     */
    private function label(array $centre, array $common): string
    {
        $isStopword = fn (string $token) => in_array($token, TypesenseService::DEFAULT_STOPWORDS, true);

        $kept = array_values(array_filter(
            $centre['tokens'],
            fn (string $token) => in_array($token, $common, true) || $isStopword($token),
        ));
        while ($kept !== [] && $isStopword($kept[0])) {
            array_shift($kept);
        }
        while ($kept !== [] && $isStopword(end($kept))) {
            array_pop($kept);
        }

        return $kept === [] ? (string) $centre['variable']['name'] : implode(' ', $kept);
    }

    /**
     * Every pair of variables, in any dataset, alike enough to link. Only
     * variables sharing a word (of their name, or of a descriptive
     * description) are scored, so wide datasets don't cost every pair.
     *
     * @return array<int, array<int, float>> node => [node => score]
     */
    private function links(array $nodes, int $datasets): array
    {
        $blocks = [];
        foreach ($nodes as $i => $node) {
            foreach ($this->blockKeys($node) as $key) {
                $blocks[$key][] = $i;
            }
        }

        $links = [];
        $scored = [];
        foreach ($blocks as $members) {
            if (count($members) > self::MAX_BLOCK_SIZE * $datasets) {
                continue;
            }
            foreach ($members as $position => $i) {
                foreach (array_slice($members, $position + 1) as $j) {
                    if (isset($scored["{$i}-{$j}"])) {
                        continue;
                    }
                    $scored["{$i}-{$j}"] = true;

                    $score = $this->score($nodes[$i], $nodes[$j]);
                    if ($score !== null && $score >= $this->matchFrom) {
                        $links[$i][$j] = $links[$j][$i] = $score;
                    }
                }
            }
        }

        if ($this->affinity !== null) {
            $links = $this->vetted($nodes, $links);
        }

        foreach ($links as &$linked) {
            ksort($linked);
        }

        return $links;
    }

    /**
     * The links with those a second opinion disagrees with taken out. Only
     * weak links are asked about, all in one batch: names that differ and a
     * score below 1.
     *
     * A kind of link is judged as a whole: every link between the same two
     * names ("word recall immediate" and "word recall delayed", in whichever
     * datasets) stands or falls on the mean of what is said about all of them.
     * Pair by pair, a kind near the boundary was dropped in some datasets and
     * kept in others, orphaning variables from what they are plainly the same as.
     *
     * @param  array<int, array<int, float>>  $links
     * @return array<int, array<int, float>>
     */
    private function vetted(array $nodes, array $links): array
    {
        $asked = [];
        foreach ($links as $i => $linked) {
            foreach ($linked as $j => $score) {
                if ($j > $i && $score < 1.0 && $nodes[$i]['nameKey'] !== $nodes[$j]['nameKey']) {
                    $asked[] = [$i, $j];
                }
            }
        }
        if ($asked === []) {
            return $links;
        }

        $answers = $this->affinity->between(array_map(
            fn (array $pair) => [$nodes[$pair[0]]['set'], $nodes[$pair[0]]['position'], $nodes[$pair[1]]['set'], $nodes[$pair[1]]['position']],
            $asked,
        ));

        $kind = function (array $pair) use ($nodes) {
            $names = [implode(' ', $nodes[$pair[0]]['words']), implode(' ', $nodes[$pair[1]]['words'])];
            sort($names);

            return implode("\0", $names);
        };
        $said = [];
        foreach ($asked as $key => $pair) {
            if (($answers[$key] ?? null) !== null) {
                $said[$kind($pair)][] = $answers[$key];
            }
        }

        foreach ($asked as $pair) {
            $alike = $said[$kind($pair)] ?? null;
            if ($alike !== null && array_sum($alike) / count($alike) < $this->affinityMin) {
                unset($links[$pair[0]][$pair[1]], $links[$pair[1]][$pair[0]]);
            }
        }

        return array_filter($links, fn (array $linked) => $linked !== []);
    }

    /**
     * Prepares each dataset's variables, then takes out what is a dataset's
     * habit and not a variable's meaning: a name prefix most of one dataset's
     * variables carry, and description words most of all the variables share.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $sets
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function prepareSets(array $sets): array
    {
        $sets = array_map(
            fn (array $variables) => $this->withoutDatasetPrefix(array_map($this->prepare(...), array_values($variables))),
            $sets,
        );

        return $this->withoutBoilerplate($sets);
    }

    /**
     * One dataset's variables with any name word most of them carry taken out
     * (a name that is only such words keeps them: nothing would be left to
     * compare).
     */
    private function withoutDatasetPrefix(array $side): array
    {
        if (count($side) < self::MIN_VARIABLES_FOR_HABITS) {
            return $side;
        }

        $frequency = [];
        foreach ($side as $prepared) {
            foreach ($prepared['words'] as $word) {
                $frequency[$word] = ($frequency[$word] ?? 0) + 1;
            }
        }
        $prefix = array_keys(array_filter($frequency, fn (int $n) => $n >= count($side) * self::NAME_PREFIX_SHARE));
        if ($prefix === []) {
            return $side;
        }

        return array_map(function (array $prepared) use ($prefix) {
            $words = array_values(array_diff($prepared['words'], $prefix));

            return $words === [] ? $prepared : [
                'words' => $words,
                'text' => implode(' ', $words),
                'tokens' => array_values(array_diff($prepared['tokens'], $prefix)),
                'ignored' => array_values(array_intersect($prepared['tokens'], $prefix)),
            ] + $prepared;
        }, $side);
    }

    /**
     * The variables of every dataset with description words most of them share
     * taken out, and a description left too short to match on counted as none.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $sets
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function withoutBoilerplate(array $sets): array
    {
        $all = array_merge(...array_values($sets) ?: [[]]);
        $from = max(self::MIN_VARIABLES_FOR_HABITS, (int) ceil(count($all) * self::BOILERPLATE_SHARE));

        $frequency = [];
        foreach ($all as $prepared) {
            foreach ($prepared['descriptionWords'] as $word) {
                $frequency[$word] = ($frequency[$word] ?? 0) + 1;
            }
        }
        $boilerplate = array_keys(array_filter($frequency, fn (int $n) => $n >= $from));
        if ($boilerplate === []) {
            return $sets;
        }

        $strip = function (array $prepared) use ($boilerplate) {
            if ($prepared['description'] === null) {
                return $prepared;
            }
            $words = array_values(array_diff($prepared['descriptionWords'], $boilerplate));

            return [
                'description' => count($words) >= self::MIN_DESCRIPTION_WORDS ? implode(' ', $words) : null,
                'descriptionWords' => $words,
            ] + $prepared;
        };

        return array_map(fn (array $variables) => array_map($strip, $variables), $sets);
    }

    /** What the matcher needs to know about one variable, worked out once. */
    private function prepare(array $variable): array
    {
        $tokens = $this->tokens((string) ($variable['name'] ?? ''));

        $kept = [];
        $series = [];
        foreach ($tokens as $position => $token) {
            if ($position > 0 && preg_match(self::SERIES_TOKEN, $token)) {
                $series[] = preg_replace('/\D/', '', $token);
            } else {
                $kept[] = $token;
            }
        }

        $description = trim((string) ($variable['description'] ?? ''));
        $descriptionWords = $this->comparator->words($description);

        return [
            'variable' => $variable,
            // The name as it is, case and separators aside: what "the same name" means.
            'nameKey' => implode(' ', $tokens),
            'ignored' => [],
            'tokens' => $kept,
            'text' => implode(' ', $kept),
            'words' => $this->comparator->words(implode(' ', $kept)),
            'series' => $series,
            'description' => count($descriptionWords) >= self::MIN_DESCRIPTION_WORDS ? $description : null,
            'descriptionWords' => $descriptionWords,
        ];
    }

    /**
     * A name read as lower case words: camelCase, separators and acronyms
     * ("BPSystolic") split. Letters and digits stay together ("ghq12").
     *
     * @return string[]
     */
    private function tokens(string $name): array
    {
        $name = preg_replace(['/(?<=[a-z])(?=[A-Z])/', '/(?<=[A-Z])(?=[A-Z][a-z])/'], ' ', $name);

        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY);
    }

    /** @return string[] */
    private function blockKeys(array $prepared): array
    {
        return array_merge(
            array_map(fn ($w) => "n:{$w}", $prepared['words']),
            $prepared['description'] === null ? [] : array_map(fn ($w) => "d:{$w}", $prepared['descriptionWords']),
        );
    }

    /** Null when they cannot be the same variable. */
    private function score(array $a, array $b): ?float
    {
        // Item 3 is not item 4, whatever else they share.
        if ($a['series'] !== [] && $b['series'] !== [] && $a['series'] !== $b['series']) {
            return null;
        }

        $name = $a['words'] === [] || $b['words'] === []
            ? 0.0
            : (float) ($this->comparator->compare(FieldType::Text, $a['text'], $b['text'])['score'] ?? 0.0);

        $description = $a['description'] === null || $b['description'] === null
            ? 0.0
            : (float) ($this->comparator->compare(FieldType::Text, $a['description'], $b['description'])['score'] ?? 0.0);

        $score = max($name, min($description, self::DESCRIPTION_ONLY_CAP));
        if (($a['series'] === []) !== ($b['series'] === [])) {
            $score *= self::SERIES_MISMATCH_FACTOR;
        }

        return round($score, 6);
    }

    /** @return array{matched: int, total: int, share: float} */
    private function coverage(int $matched, int $total): array
    {
        return ['matched' => $matched, 'total' => $total, 'share' => $total === 0 ? 0.0 : round($matched / $total, 4)];
    }
}
