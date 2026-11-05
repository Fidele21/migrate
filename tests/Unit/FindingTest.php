<?php

namespace Tests\Unit;

use App\Support\Finding;
use PHPUnit\Framework\TestCase;

/**
 * A checklist question, said back as a finding.
 *
 * The questions here are the City's own, copied from the occupied
 * building checklist, because that is the only corpus this has to be
 * right about. A rule that reads well on invented examples and mangles
 * "Are trained Security managers & staff available?" is no use.
 */
class FindingTest extends TestCase
{
    /**
     * The plain case, and the one the whole thing was asked for: a
     * question becomes a statement of what is there, or of what has to
     * be done about what is not.
     */
    public function test_a_question_becomes_a_statement_or_an_action(): void
    {
        $label = 'Are fire extinguishers provided at every 15m on each floor? (DCP, Co2, Foam)';

        $this->assertSame(
            'Fire extinguishers are provided at every 15m on each floor (DCP, Co2, Foam)',
            Finding::met($label)
        );

        $this->assertSame(
            'To provide fire extinguishers at every 15m on each floor (DCP, Co2, Foam)',
            Finding::pending($label)
        );
    }

    /**
     * A question mark in the middle of a line, which these checklists
     * carry - "...installed? (Dry sprinkler powder Aerosol)". A
     * statement with one in the middle of it reads as a mistake.
     */
    public function test_question_marks_are_taken_out_wherever_they_fall(): void
    {
        $met = Finding::met('Is a sprinkler system installed? (water Sprinkler, foam Sprinkler)');

        $this->assertSame('A sprinkler system is installed (water Sprinkler, foam Sprinkler)', $met);
        $this->assertStringNotContainsString('?', $met);
    }

    /** An adverb belongs with the predicate, never between subject and verb. */
    public function test_an_adverb_stays_with_what_it_describes(): void
    {
        $label = 'Are emergency exit routes and signs clearly provided?';

        $this->assertSame('Emergency exit routes and signs are clearly provided', Finding::met($label));
        $this->assertSame('To clearly provide emergency exit routes and signs', Finding::pending($label));
    }

    /**
     * Two states in one requirement are two things to do, and naming
     * only the first would hand somebody half the job.
     */
    public function test_two_states_give_two_verbs(): void
    {
        $this->assertSame(
            'To provide and display emergency evacuation and floor plans',
            Finding::pending('Are emergency evacuation and floor plans available and displayed?')
        );

        $this->assertSame(
            'To install and test lightning protection systems within the last six months',
            Finding::pending('Are lightning protection systems installed and tested within the last six months?')
        );
    }

    /**
     * A state that describes a condition wraps its subject rather than
     * following the verb: "to make the facility accessible", never "to
     * make accessible the facility".
     */
    public function test_a_condition_wraps_its_subject(): void
    {
        $this->assertSame(
            'To make the facility accessible to fire and rescue services',
            Finding::pending('Is the facility accessible to fire and rescue services?')
        );

        $this->assertSame(
            'To put valid building insurance in place',
            Finding::pending('Is valid building insurance in place?')
        );
    }

    /**
     * A state word can turn up inside the tail as easily as in the
     * requirement. Splitting at "accessible" here would leave a
     * subject ending in "an", so the search carries on leftwards and
     * finds the pair that actually is the requirement.
     */
    public function test_a_state_word_inside_the_tail_does_not_take_the_split(): void
    {
        $label = 'Is a fire blanket provided and mounted in an accessible location within the kitchen?';

        $this->assertSame(
            'A fire blanket is provided and mounted in an accessible location within the kitchen',
            Finding::met($label)
        );

        $this->assertSame(
            'To provide and mount a fire blanket in an accessible location within the kitchen',
            Finding::pending($label)
        );
    }

    /**
     * A subject's own description can carry a state word - "a fire
     * water pump operating at 8-15 bar" - and the requirement is still
     * the last one.
     */
    public function test_the_requirement_is_the_last_state_not_the_first(): void
    {
        $this->assertSame(
            'A fire water pump operating at 8–15 bar is available',
            Finding::met('Is a fire water pump operating at 8–15 bar available?')
        );
    }

    /**
     * Where the wording supports neither shape, the requirement is
     * given as it stands rather than forced into a sentence it does
     * not fit.
     *
     * "Does the elevator stop" would have to be conjugated to follow a
     * statement, and conjugating by guesswork is how a report ends up
     * saying something nobody wrote.
     */
    public function test_wording_that_will_not_restate_is_left_alone(): void
    {
        $label = 'Does the elevator stop accurately at each landing level?';

        $this->assertSame('The elevator stop accurately at each landing level', Finding::met($label));
        $this->assertSame(
            'Still required - the elevator stop accurately at each landing level',
            Finding::pending($label)
        );
    }

    /**
     * A second requirement joined on the end that the run did not
     * reach - "inspected every six months and properly recorded" -
     * would trail behind an action ungrammatically.
     */
    public function test_a_trailing_second_requirement_falls_back(): void
    {
        $this->assertSame(
            'Still required - the elevator inspected every six months and properly recorded',
            Finding::pending('Is the elevator inspected every six months and properly recorded?')
        );
    }

    /** "Is there adequate ventilation..." - the "there" is not part of it. */
    public function test_there_belongs_with_the_auxiliary(): void
    {
        $this->assertStringStartsWith(
            'Adequate ventilation',
            Finding::requirement('Is there adequate ventilation to ensure indoor air quality?')
        );
    }

    /** Nothing in, nothing out - and no notices on the way. */
    public function test_an_empty_label_is_handled(): void
    {
        $this->assertSame('', Finding::met(''));
        $this->assertSame('', Finding::requirement('   '));
        $this->assertSame('Still required - ', Finding::pending(''));
    }
}
