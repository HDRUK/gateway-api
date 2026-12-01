<?php

namespace Tests\Unit\Services\Comparison;

use App\Services\Comparison\FieldComparator;
use App\Services\Comparison\FieldType;
use App\Services\Comparison\VariableAffinity;
use App\Services\Comparison\VariableMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Links the variables of two to four datasets into groups: variables alike one
 * another, within a dataset and across all of them, with none a "reference".
 * Pure: no database, no Typesense.
 */
class VariableLinkTest extends TestCase
{
    /** Fixed here, not read from config: tuning the boundary mustn't break these tests. */
    private function matcher(float $matchFrom = 0.6): VariableMatcher
    {
        $thresholds = array_fill_keys(array_column(FieldType::cases(), 'value'), 0.5);

        return new VariableMatcher(new FieldComparator($thresholds), $matchFrom);
    }

    private function var(string $name, string $description = '', string $table = 't', string $dataType = 'string'): array
    {
        return ['table' => $table, 'name' => $name, 'description' => $description, 'dataType' => $dataType];
    }

    /**
     * A second opinion that answers every pair it is asked about with
     * $answer(setA, posA, setB, posB), and records what it was asked.
     */
    private function affinity(callable $answer): object
    {
        return new class($answer) implements VariableAffinity {
            /** @var array<int, array<int, array{0: int, 1: int, 2: int, 3: int}>> */
            public array $calls = [];

            public function __construct(private $answer)
            {
            }

            public function between(array $pairs): array
            {
                $this->calls[] = $pairs;

                return array_map(fn ($p) => ($this->answer)(...$p), $pairs);
            }

            /** @return array<int, array{0: int, 1: int, 2: int, 3: int}> every pair asked about, over all calls */
            public function asked(): array
            {
                return array_merge(...$this->calls ?: [[]]);
            }
        };
    }

    private function withAffinity(VariableAffinity $affinity, float $min = 0.8): VariableMatcher
    {
        $thresholds = array_fill_keys(array_column(FieldType::cases(), 'value'), 0.5);

        return new VariableMatcher(new FieldComparator($thresholds), 0.6, $affinity, $min);
    }

    /** @param  string[]  $names */
    private function set(array $names): array
    {
        return array_map(fn ($n) => $this->var($n), $names);
    }

    /** @return array<int, string[]> a group's member names by dataset, centre first */
    private function byDataset(array $group): array
    {
        $by = [];
        foreach ($group['members'] as $member) {
            $by[$member['set']][] = $member['variable']['name'];
        }
        ksort($by);

        return $by;
    }

    /** @return int[] the datasets a group's members come from */
    private function spans(array $group): array
    {
        return array_keys($this->byDataset($group));
    }

    // --- Regressions: what must not be linked, or must not blow up ---

    public function test_variables_with_no_link_are_in_no_group_and_are_listed_as_unlinked(): void
    {
        $result = $this->matcher()->link([$this->set(['smoking_status']), $this->set(['hospital_admissions'])]);

        $this->assertSame([], $result['groups']);
        $this->assertSame(['smoking_status'], array_column($result['unlinked'][0], 'name'));
        $this->assertSame(['hospital_admissions'], array_column($result['unlinked'][1], 'name'));
    }

    public function test_empty_datasets_give_empty_results_and_no_division_by_zero(): void
    {
        $result = $this->matcher()->link([[], [], []]);

        $this->assertSame([], $result['groups']);
        $this->assertCount(3, $result['coverage']);
        foreach ($result['coverage'] as $coverage) {
            $this->assertEquals(0.0, $coverage['share']);
        }
        $this->assertSame([[], [], []], $result['unlinked']);
    }

    public function test_a_chain_of_loosely_linked_variables_does_not_become_one_big_group(): void
    {
        // Each name shares two of three words with its neighbour and one with
        // the next but one: A~B~C~D must not collapse into a single group.
        $chain = ['alpha beta gamma', 'beta gamma delta', 'gamma delta epsilon', 'delta epsilon zeta'];

        $result = $this->matcher()->link([$this->set($chain), []]);

        $this->assertNotEmpty($result['groups']);
        foreach ($result['groups'] as $group) {
            $this->assertLessThan(4, count($group['members']));
        }
    }

    public function test_different_items_of_a_series_are_never_grouped_together(): void
    {
        $result = $this->matcher()->link([$this->set(['ghq12_item_3', 'ghq12_item_4']), []]);

        $this->assertSame([], $result['groups']);
    }

    public function test_a_variable_is_in_at_most_one_group(): void
    {
        $result = $this->matcher()->link([
            $this->set(['bp_systolic', 'bp_diastolic', 'bp_pulse']),
            $this->set(['bp_systolic', 'bp_diastolic']),
            $this->set(['bp_systolic']),
        ]);

        $seen = [];
        foreach ($result['groups'] as $group) {
            foreach ($group['members'] as $member) {
                $this->assertArrayNotHasKey($member['set'].'/'.$member['position'], $seen, 'a variable is in two groups');
                $seen[$member['set'].'/'.$member['position']] = true;
            }
        }
    }

    public function test_a_shared_generic_word_alone_is_not_a_link(): void
    {
        // "date" is in both names but says nothing about the same thing being measured.
        $result = $this->matcher()->link([$this->set(['date_of_birth']), $this->set(['date_of_death'])]);

        $this->assertSame([], $result['groups']);
    }

    public function test_a_name_of_only_stop_words_or_symbols_links_nothing(): void
    {
        $result = $this->matcher()->link([$this->set(['the_of']), $this->set(['the_of'])]);

        $this->assertSame([], $result['groups']);
    }

    public function test_a_sentence_every_description_ends_with_does_not_link_unrelated_variables(): void
    {
        // Data dictionaries repeat a standard line ("Collected at wave 1 ...").
        // Words in most descriptions say nothing about any one variable.
        $boilerplate = 'collected wave one linked record complete follow';
        $names = ['aardvark', 'badger', 'camel', 'dingo', 'eagle', 'ferret', 'gecko', 'heron'];
        $variables = array_map(fn ($n) => $this->var($n, "{$n} reading {$boilerplate}"), $names);

        $this->assertSame([], $this->matcher()->link([$variables, []])['groups']);
    }

    public function test_a_word_in_few_descriptions_still_links_variables_whose_names_differ(): void
    {
        // The same fix mustn't blind it: with so few variables nothing is boilerplate.
        $result = $this->matcher()->link([
            [$this->var('sbp', 'Systolic blood pressure measured at clinic in mmHg')],
            [$this->var('bp_sys', 'Systolic blood pressure measured at clinic in mmHg')],
        ]);

        $this->assertCount(1, $result['groups']);
    }

    public function test_a_prefix_every_variable_of_a_dataset_carries_is_not_part_of_what_is_measured(): void
    {
        // Every wave 1 variable starts "w1_", so w1_sex_at_birth and
        // w1_country_of_birth would share two of three words by prefix alone.
        $stems = ['sex_at_birth', 'country_of_birth', 'height_cm', 'weight_kg', 'smoking_status'];

        $result = $this->matcher()->link([
            $this->set($stems),
            $this->set(array_map(fn ($n) => "w1_{$n}", $stems)),
        ]);

        // Five pairs of two, not one tangle held together by "w1".
        $this->assertCount(5, $result['groups']);
        foreach ($result['groups'] as $group) {
            $this->assertSame([0, 1], $this->spans($group));
            $this->assertCount(2, $group['members']);
            $this->assertEquals(1.0, $group['score']);
        }
    }

    public function test_a_word_that_is_a_whole_name_is_kept_even_when_every_variable_has_it(): void
    {
        // Nothing would be left to compare, so the name stands.
        $result = $this->matcher()->link([$this->set(array_fill(0, 6, 'age')), $this->set(['age'])]);

        $this->assertNotEmpty($result['groups']);
    }

    // --- A second opinion on weak links (the search index's embeddings) ---

    public function test_a_weak_link_the_second_opinion_finds_too_different_in_meaning_is_dropped(): void
    {
        // pgs_bmi (a polygenic score) and bmi share a word; their meanings do not.
        $sets = [$this->set(['bmi']), $this->set(['pgs_bmi'])];
        $this->assertCount(1, $this->matcher()->link($sets)['groups'], 'linked by its words alone');

        $result = $this->withAffinity($this->affinity(fn () => 0.7))->link($sets);

        $this->assertSame([], $result['groups']);
        $this->assertSame(['bmi'], array_column($result['unlinked'][0], 'name'));
        $this->assertSame(['pgs_bmi'], array_column($result['unlinked'][1], 'name'));
    }

    public function test_the_boundary_itself_keeps_the_link(): void
    {
        $result = $this->withAffinity($this->affinity(fn () => 0.8), 0.8)
            ->link([$this->set(['bmi']), $this->set(['pgs_bmi'])]);

        $this->assertCount(1, $result['groups']);
    }

    public function test_a_second_opinion_that_cannot_say_leaves_the_link_alone(): void
    {
        // Typesense down, or the variable not indexed.
        $result = $this->withAffinity($this->affinity(fn () => null))
            ->link([$this->set(['bmi']), $this->set(['pgs_bmi'])]);

        $this->assertCount(1, $result['groups']);
    }

    public function test_links_between_identical_names_are_never_second_guessed(): void
    {
        $affinity = $this->affinity(fn () => 0.0);

        $result = $this->withAffinity($affinity)->link([$this->set(['bmi', 'Age_At_Interview']), $this->set(['bmi', 'age-at-interview'])]);

        $this->assertSame([], $affinity->asked());
        $this->assertCount(2, $result['groups']);
    }

    public function test_links_that_are_the_same_words_once_a_prefix_is_set_aside_are_not_second_guessed_either(): void
    {
        $stems = ['sex_at_birth', 'country_of_birth', 'height_cm', 'weight_kg', 'smoking_status'];
        $affinity = $this->affinity(fn () => 0.0);

        $result = $this->withAffinity($affinity)->link([
            $this->set($stems),
            $this->set(array_map(fn ($n) => "w1_{$n}", $stems)),
        ]);

        // w1_height_cm against height_cm scores 1: it is the same name, not a weak link.
        $this->assertSame([], $affinity->asked());
        $this->assertCount(5, $result['groups']);
    }

    public function test_only_links_that_would_otherwise_stand_are_asked_about_and_in_one_batch(): void
    {
        $affinity = $this->affinity(fn () => 0.9);

        $this->withAffinity($affinity)->link([$this->set(['bmi', 'postcode']), $this->set(['pgs_bmi', 'hospital_admissions'])]);

        // One call, one pair: postcode and hospital_admissions share no word.
        $this->assertCount(1, $affinity->calls);
        $this->assertCount(1, $affinity->calls[0]);
    }

    public function test_the_pair_is_named_by_dataset_and_position(): void
    {
        $affinity = $this->affinity(fn () => 0.9);

        $this->withAffinity($affinity)->link([$this->set(['postcode', 'bmi']), $this->set(['hospital_admissions', 'pgs_bmi'])]);

        $this->assertSame([[0, 1, 1, 1]], $affinity->asked());
    }

    public function test_a_dropped_link_frees_both_variables_to_link_elsewhere(): void
    {
        // pgs_bmi is vetoed from bmi but still belongs with the other polygenic scores.
        $result = $this->withAffinity($this->affinity(fn ($sa, $pa, $sb, $pb) => 0.5))
            ->link([$this->set(['bmi']), $this->set(['pgs_bmi']), $this->set(['pgs_bmi'])]);

        $this->assertCount(1, $result['groups']);
        $names = array_column(array_column($result['groups'][0]['members'], 'variable'), 'name');
        $this->assertSame(['pgs_bmi', 'pgs_bmi'], $names);
        $this->assertSame(['bmi'], array_column($result['unlinked'][0], 'name'));
    }

    public function test_the_same_pair_of_names_is_judged_alike_in_every_dataset(): void
    {
        // Immediate and delayed recall sit right at the boundary: the second
        // opinion says 0.9 in one dataset and 0.7 in the others. Dropping the
        // link in some datasets and not others would leave a muddle (and
        // orphan a variable); the mean, 0.77, decides for all of them.
        $sets = [
            $this->set(['word_recall_immediate', 'word_recall_delayed']),
            $this->set(['word_recall_immediate', 'word_recall_delayed']),
            $this->set(['word_recall_immediate', 'word_recall_delayed']),
        ];
        $answer = fn (int $sa, int $pa, int $sb, int $pb) => $sa === 0 && $sb === 0 ? 0.9 : 0.7;

        $result = $this->withAffinity($this->affinity($answer))->link($sets);

        foreach ($result['groups'] as $group) {
            $names = array_unique(array_column(array_column($group['members'], 'variable'), 'name'));
            $this->assertCount(1, $names, 'immediate and delayed are kept apart everywhere');
        }
        $this->assertCount(2, $result['groups']);
        $this->assertSame([[], [], []], $result['unlinked']);
    }

    public function test_when_the_mean_agrees_every_link_of_that_pair_stands(): void
    {
        $sets = [$this->set(['bmi']), $this->set(['pgs_bmi']), $this->set(['pgs_bmi'])];
        // 0.95 for one, 0.7 for the other: mean 0.825.
        $answer = fn (int $sa, int $pa, int $sb, int $pb) => $sb === 1 ? 0.95 : 0.7;

        $result = $this->withAffinity($this->affinity($answer))->link($sets);

        $this->assertCount(1, $result['groups']);
        $this->assertCount(3, $result['groups'][0]['members']);
    }

    public function test_the_mean_is_taken_over_the_pairs_it_can_judge(): void
    {
        $sets = [$this->set(['bmi']), $this->set(['pgs_bmi']), $this->set(['pgs_bmi'])];
        // Nothing known about one dataset; the other says 0.7.
        $answer = fn (int $sa, int $pa, int $sb, int $pb) => $sb === 1 ? 0.7 : null;

        $result = $this->withAffinity($this->affinity($answer))->link($sets);

        $this->assertCount(1, $result['groups'], 'only the two pgs_bmi link; bmi is kept apart from both');
        $this->assertCount(2, $result['groups'][0]['members']);
    }

    // --- Happy path: one dataset against another ---

    public function test_names_link_across_case_and_separator_conventions(): void
    {
        $result = $this->matcher()->link([$this->set(['SystolicBloodPressure']), $this->set(['systolic-blood-pressure'])]);

        $this->assertCount(1, $result['groups']);
        $this->assertTrue($result['groups'][0]['members'][1]['exact']);
    }

    public function test_a_wave_written_as_w1_wave1_or_t1_is_the_same_wave_and_w2_is_not(): void
    {
        $same = $this->matcher()->link([$this->set(['bmi_w1']), $this->set(['BMI_wave1']), $this->set(['bmi_t1'])]);
        $this->assertCount(1, $same['groups']);
        $this->assertCount(3, $same['groups'][0]['members']);

        $different = $this->matcher()->link([$this->set(['bmi_w1']), $this->set(['bmi_w2'])]);
        $this->assertSame([], $different['groups']);
    }

    public function test_several_variables_linked_to_one_in_another_dataset_form_one_group(): void
    {
        $result = $this->matcher()->link([
            $this->set(['weight_kg', 'weight_lb', 'height_cm']),
            $this->set(['weight']),
        ]);

        $this->assertCount(1, $result['groups']);
        $by = $this->byDataset($result['groups'][0]);
        $this->assertSame(['weight'], $by[1]);
        $this->assertEqualsCanonicalizing(['weight_kg', 'weight_lb'], $by[0]);
        $this->assertSame('weight', $result['groups'][0]['label']);
    }

    public function test_related_variables_within_one_dataset_group_even_with_no_counterpart(): void
    {
        $result = $this->matcher()->link([
            $this->set(['systolic_bp_mmhg', 'diastolic_bp_mmhg', 'postcode']),
            $this->set(['hospital_admissions']),
        ]);

        $this->assertCount(1, $result['groups']);
        $this->assertSame([0], $this->spans($result['groups'][0]));
        $this->assertSame('bp mmhg', $result['groups'][0]['label']);
    }

    public function test_every_member_is_linked_directly_to_the_centre_and_says_how_closely(): void
    {
        $result = $this->matcher()->link([$this->set(['weight_kg', 'weight_lb']), $this->set(['weight'])]);

        $members = $result['groups'][0]['members'];
        $centres = array_values(array_filter($members, fn ($m) => $m['centre']));

        $this->assertCount(1, $centres);
        $this->assertSame(1.0, $centres[0]['score']);
        $this->assertSame($centres[0], $members[0], 'the centre is listed first');
        foreach ($members as $member) {
            $this->assertGreaterThanOrEqual(0.6, $member['score']);
            $this->assertLessThanOrEqual(1.0, $member['score']);
        }
    }

    public function test_a_group_is_named_in_the_words_a_reader_would_use_connecting_words_included(): void
    {
        $result = $this->matcher()->link([
            $this->set(['age_at_interview', 'sex_at_birth', 'country_of_birth']),
            $this->set(['w1_age_at_interview']),
        ]);

        $this->assertContains('age at interview', array_column($result['groups'], 'label'));
    }

    public function test_a_group_name_never_starts_or_ends_on_a_connecting_word(): void
    {
        $result = $this->matcher()->link([$this->set(['at_baseline_age_years', 'at_baseline_age_months']), []]);

        $this->assertSame(['baseline age'], array_column($result['groups'], 'label'));
    }

    // --- What a member says about how it matches: never "100%" for what was only ignored ---

    public function test_a_member_with_the_same_name_ignoring_case_and_separators_is_exact(): void
    {
        $result = $this->matcher()->link([$this->set(['Age_At_Interview']), $this->set(['age-at-interview'])]);

        foreach ($result['groups'][0]['members'] as $member) {
            $this->assertTrue($member['exact']);
            $this->assertSame([], $member['ignored']);
        }
    }

    public function test_a_member_whose_prefix_was_ignored_is_not_exact_and_says_what_was_ignored(): void
    {
        $stems = ['sex_at_birth', 'country_of_birth', 'height_cm', 'weight_kg', 'smoking_status'];

        $result = $this->matcher()->link([
            $this->set($stems),
            $this->set(array_map(fn ($n) => "w1_{$n}", $stems)),
        ]);

        foreach ($result['groups'] as $group) {
            foreach ($group['members'] as $member) {
                if ($member['set'] === 1) {
                    // Linked at 100% by its words, but it is not the same name.
                    $this->assertFalse($member['exact']);
                    $this->assertSame(['w1'], $member['ignored']);
                } else {
                    $this->assertTrue($member['exact'], 'the centre is exactly itself');
                    $this->assertSame([], $member['ignored']);
                }
            }
        }
    }

    public function test_a_member_says_what_was_ignored_on_the_centres_side_too(): void
    {
        // The prefixed dataset is first, so its variable is the centre: the
        // unprefixed members differ from it by the centre's "w1", not by spelling.
        $stems = ['sex_at_birth', 'country_of_birth', 'height_cm', 'weight_kg', 'smoking_status'];

        $result = $this->matcher()->link([
            $this->set(array_map(fn ($n) => "w1_{$n}", $stems)),
            $this->set($stems),
        ]);

        foreach ($result['groups'] as $group) {
            foreach ($group['members'] as $member) {
                if ($member['centre']) {
                    $this->assertSame([], $member['ignored']);
                } else {
                    $this->assertFalse($member['exact']);
                    $this->assertSame(['w1'], $member['ignored']);
                }
            }
        }
    }

    public function test_a_series_spelled_differently_is_not_exact(): void
    {
        $result = $this->matcher()->link([$this->set(['phq9_1']), $this->set(['PHQ9_Q1'])]);

        $members = $result['groups'][0]['members'];
        $this->assertTrue($members[0]['exact']);
        $this->assertFalse($members[1]['exact']);
        $this->assertSame([], $members[1]['ignored']);
    }

    // --- Happy path: several datasets, none the reference ---

    public function test_the_same_variable_in_four_datasets_is_one_group_of_four(): void
    {
        $result = $this->matcher()->link([
            $this->set(['systolic_bp_mmhg']),
            $this->set(['w1_systolic_bp_mmhg']),
            $this->set(['w2_systolic_bp_mmhg']),
            $this->set(['w3_systolic_bp_mmhg']),
        ]);

        $this->assertCount(1, $result['groups']);
        $this->assertSame([0, 1, 2, 3], $this->spans($result['groups'][0]));
    }

    public function test_a_variable_in_only_two_later_datasets_links_them_though_the_first_lacks_it(): void
    {
        // The datasets match each other: there is no reference whose variables
        // everything else must be found among.
        $result = $this->matcher()->link([
            $this->set(['age']),
            $this->set(['age', 'resting_pulse_rate']),
            $this->set(['age', 'resting_pulse_rate']),
            $this->set(['age']),
        ]);

        $spans = array_map($this->spans(...), $result['groups']);
        $this->assertEqualsCanonicalizing([[0, 1, 2, 3], [1, 2]], $spans);
    }

    public function test_the_order_of_the_datasets_does_not_change_what_is_grouped(): void
    {
        $sets = [
            $this->set(['weight_kg', 'weight_lb', 'height_cm']),
            $this->set(['weight', 'height']),
            $this->set(['w2_weight', 'w2_height_cm']),
        ];
        $membership = fn (array $result) => array_map(
            function ($group) {
                $names = array_column(array_column($group['members'], 'variable'), 'name');
                sort($names);

                return $names;
            },
            $result['groups'],
        );

        $forward = $membership($this->matcher()->link($sets));
        $reverse = $membership($this->matcher()->link(array_reverse($sets)));
        sort($forward);
        sort($reverse);

        $this->assertSame($forward, $reverse);
    }

    public function test_groups_spanning_more_datasets_come_first_then_the_largest(): void
    {
        $result = $this->matcher()->link([
            $this->set(['age_at_interview', 'systolic_bp_mmhg', 'diastolic_bp_mmhg']),
            $this->set(['w1_age_at_interview']),
            $this->set(['w2_age_at_interview']),
        ]);

        $spans = array_map(fn ($g) => count($this->spans($g)), $result['groups']);
        $this->assertSame([3, 1], $spans);
    }

    public function test_coverage_counts_a_variable_as_matched_when_its_group_reaches_another_dataset(): void
    {
        $result = $this->matcher()->link([
            $this->set(['weight_kg', 'weight_lb', 'height_cm']),
            $this->set(['weight']),
            $this->set(['postcode']),
        ]);

        $this->assertSame(['matched' => 2, 'total' => 3, 'share' => 0.6667], $result['coverage'][0]);
        $this->assertSame(['matched' => 1, 'total' => 1, 'share' => 1.0], $result['coverage'][1]);
        $this->assertSame(['matched' => 0, 'total' => 1, 'share' => 0.0], $result['coverage'][2]);
    }

    public function test_related_variables_within_one_dataset_are_not_counted_as_matched(): void
    {
        $result = $this->matcher()->link([$this->set(['systolic_bp_mmhg', 'diastolic_bp_mmhg']), $this->set(['postcode'])]);

        $this->assertNotEmpty($result['groups']);
        $this->assertSame(0, $result['coverage'][0]['matched']);
        // Linked to each other, so not "unlinked" either.
        $this->assertSame([], $result['unlinked'][0]);
    }

    public function test_the_same_inputs_always_give_the_same_groups_in_the_same_order(): void
    {
        $sets = [$this->set(['weight_kg', 'weight_lb']), $this->set(['weight']), $this->set(['w2_weight_kg'])];

        $this->assertSame($this->matcher()->link($sets), $this->matcher()->link($sets));
    }
}
