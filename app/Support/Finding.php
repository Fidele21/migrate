<?php

namespace App\Support;

/**
 * A checklist question, said back as a finding.
 *
 * The checklists are written as questions, because that is what an
 * inspector answers on the day: "Are fire extinguishers provided at
 * every 15m on each floor?" - yes or no. But a question is not a
 * finding, and a follow-up report full of questions makes its reader
 * do the work of turning each one into what was actually found.
 *
 * So each question is said two ways:
 *
 *   met()     "Fire extinguishers are provided at every 15m on each floor"
 *   pending() "To provide fire extinguishers at every 15m on each floor"
 *
 * Nothing is invented. The words are the checklist's own, re-ordered -
 * the auxiliary moved where a statement wants it, or the state the
 * question asks about turned back into the verb that would bring it
 * about. Where the wording supports neither shape the requirement is
 * given as it stands rather than forced into a sentence it does not
 * fit: a report that quietly rewrites what an inspector was asked is
 * worse than one that reads a little stiffly.
 */
final class Finding
{
    /**
     * The auxiliaries a checklist question opens with, and the word a
     * statement of it uses instead.
     *
     * Does/Do/Did carry nothing into a statement - "Does the elevator
     * stop" becomes "the elevator stops", which is a conjugation, and
     * conjugating by guesswork is how a report ends up saying
     * something nobody wrote. Those fall back to the requirement.
     */
    private const AUXILIARIES = [
        'are' => 'are', 'is' => 'is', 'was' => 'was', 'were' => 'were',
        'has' => 'has', 'have' => 'have',
        'does' => null, 'do' => null, 'did' => null,
        'can' => null, 'should' => null, 'must' => null,
    ];

    /**
     * The state a requirement asks about, and what to do about it.
     *
     * `verb` alone is an action and takes the subject straight after
     * it - "to provide fire extinguishers". A `after` beside it makes
     * the state a condition, which wraps the subject instead - "to
     * make the facility accessible" - because "to make accessible the
     * facility" is not English.
     *
     * Every entry is a word the City's own checklists use. A state not
     * listed here is not guessed at; see the class note.
     */
    private const STATES = [
        'provided'    => ['verb' => 'provide'],
        'available'   => ['verb' => 'provide'],
        'installed'   => ['verb' => 'install'],
        'displayed'   => ['verb' => 'display'],
        'equipped'    => ['verb' => 'equip'],
        'stored'      => ['verb' => 'store'],
        'fitted'      => ['verb' => 'fit'],
        'mounted'     => ['verb' => 'mount'],
        'separated'   => ['verb' => 'separate'],
        'tested'      => ['verb' => 'test'],
        'inspected'   => ['verb' => 'inspect'],
        'recorded'    => ['verb' => 'record'],
        'maintained'  => ['verb' => 'maintain'],
        'serviced'    => ['verb' => 'service'],
        'marked'      => ['verb' => 'mark'],
        'protected'   => ['verb' => 'protect'],

        'in place'    => ['verb' => 'put',  'after' => 'in place'],
        'functional'  => ['verb' => 'put',  'after' => 'into working order'],
        'operational' => ['verb' => 'put',  'after' => 'into working order'],
        'accessible'  => ['verb' => 'make', 'after' => 'accessible'],
        'adequate'    => ['verb' => 'make', 'after' => 'adequate'],
    ];

    /** The requirement as met: a plain statement of what is there. */
    public static function met(string $label): string
    {
        $parsed = self::parse($label);

        if (! $parsed || $parsed['auxiliary'] === null) {
            return self::requirement($label);
        }

        return self::sentence(implode(' ', array_filter([
            $parsed['subject'], $parsed['auxiliary'], $parsed['predicate'], $parsed['tail'],
        ])));
    }

    /** The requirement as outstanding: what has to be done about it. */
    public static function pending(string $label): string
    {
        $parsed = self::parse($label);

        if (! $parsed || $parsed['auxiliary'] === null || ! $parsed['states']) {
            /* Named rather than rephrased. "To ensure the elevator
               stop accurately" is not English, and "to ensure
               adequate ventilation to ensure indoor air quality"
               says ensure twice - so where the wording will not
               carry an action, the requirement is simply marked as
               outstanding and given as it stands. */
            return 'Still required - ' . self::lower(self::requirement($label));
        }

        /* Several states in one requirement - "available and
           displayed" - are several things to do, and naming only the
           first of them would hand somebody half the job. */
        $actions = array_values(array_filter(
            $parsed['states'], fn ($s) => ! isset(self::STATES[$s]['after'])
        ));

        $chosen = $actions ?: [$parsed['states'][0]];

        $verbs = array_values(array_unique(array_map(
            fn ($s) => self::STATES[$s]['verb'], $chosen
        )));

        /* A condition wraps its subject rather than following the
           verb; an action does not. Where both are in play the
           actions have been taken above, so only one shape applies. */
        $after = $actions ? null : (self::STATES[$chosen[0]]['after'] ?? null);

        return self::sentence(implode(' ', array_filter([
            'To', $parsed['adverb'], self::join($verbs),
            $parsed['subject'], $after, $parsed['tail'],
        ])));
    }

    /**
     * The question with its question mark and its opening auxiliary
     * taken off - the requirement, as the checklist words it.
     *
     * The fallback for everything the two shapes above cannot carry,
     * and correct on its own terms: it is what was asked, minus the
     * asking.
     */
    public static function requirement(string $label): string
    {
        $words = self::words($label);

        if ($words && array_key_exists(mb_strtolower($words[0]), self::AUXILIARIES)) {
            array_shift($words);

            /* "Is there adequate ventilation ..." - the "there" goes
               with the auxiliary, not with the requirement. */
            if ($words && mb_strtolower($words[0]) === 'there') {
                array_shift($words);
            }
        }

        return self::sentence(implode(' ', $words));
    }

    /**
     * The question, as words, with every question mark taken out.
     *
     * Not only the one at the end: the City's own checklists carry
     * them mid-line - "...installed? (Dry sprinkler powder Aerosol)" -
     * and a statement with a question mark in the middle of it reads
     * as a mistake.
     *
     * @return list<string>
     */
    private static function words(string $label): array
    {
        $text = preg_replace('/\s+/', ' ', trim(str_replace('?', '', $label)));

        return $text === '' ? [] : explode(' ', $text);
    }

    /**
     * Pull the question into the pieces a statement needs.
     *
     * @return array{auxiliary: ?string, subject: string, adverb: ?string,
     *               predicate: string, tail: string, states: list<string>}|null
     */
    private static function parse(string $label): ?array
    {
        $words = self::words($label);

        if (! $words) {
            return null;
        }

        $first = mb_strtolower($words[0]);

        if (! array_key_exists($first, self::AUXILIARIES)) {
            return null;
        }

        $auxiliary = self::AUXILIARIES[$first];
        array_shift($words);

        if ($words && mb_strtolower($words[0]) === 'there') {
            array_shift($words);
        }

        $before = count($words);

        /* A state word can turn up inside the tail as easily as in the
           requirement - "mounted in an accessible location" - and
           splitting there leaves a subject ending in "an", which is
           not a subject. So a split is checked before it is used, and
           where it will not stand the search carries on leftwards for
           the next one. The last candidate having been rejected, the
           requirement is given as it stands. */
        while (($run = self::predicate($words, $before)) !== null) {
            $before = $run['to'];

            if ($run['from'] < 1) {
                return null;
            }

            /* An adverb belongs with the predicate, not the subject:
               "emergency exit routes and signs clearly provided" is
               "... are clearly provided", never "... clearly are
               provided". */
            $adverb = null;
            $from   = $run['from'];

            if ($from >= 2 && self::isAdverb($words[$from - 1])) {
                $adverb = $words[$from - 1];
                --$from;
            }

            if ($from < 1) {
                return null;
            }

            $subject = array_slice($words, 0, $from);

            /* A subject ending in "and", "the" or "with" is the middle
               of a phrase, not the thing being asked about. */
            if (self::isFunctionWord(end($subject))) {
                continue;
            }

            /* A tail ending on a state of its own is a second
               requirement the run did not reach - "inspected every six
               months and properly recorded". An action built from the
               first half alone would trail the second half behind it
               ungrammatically, so the whole is left to the fallback.
               A state in the middle of a tail is only describing
               something there - "in an accessible location" - and is
               no reason to give up a good split. */
            $tail = array_slice($words, $run['to'] + 1);

            if ($tail && self::stateAt($tail, count($tail) - 1)) {
                continue;
            }

            return self::pieces($auxiliary, $subject, $adverb, $words, $from, $run);
        }

        return null;
    }

    /** @return array{auxiliary: ?string, subject: string, adverb: ?string,
     *                predicate: string, tail: string, states: list<string>} */
    private static function pieces(?string $auxiliary, array $subject, ?string $adverb,
                                   array $words, int $from, array $run): array
    {
        return [
            'auxiliary' => $auxiliary,
            'subject'   => implode(' ', $subject),
            'adverb'    => $adverb,
            'predicate' => implode(' ', array_slice($words, $from, $run['to'] - $from + 1)),
            'tail'      => implode(' ', array_slice($words, $run['to'] + 1)),
            'states'    => $run['states'],
        ];
    }

    /**
     * Where the predicate runs from and to, and the states in it.
     *
     * Searched from the right, because a subject can carry a state
     * word of its own: in "a fire water pump operating at 8-15 bar
     * available" the pump's description is not the requirement, the
     * last word is. From there it steps back over any "available and
     * adequately equipped" run joined to it, so the whole of what is
     * being asked travels together.
     *
     * @param  int  $before  search only to the left of this index
     * @return array{from: int, to: int, states: list<string>}|null
     */
    private static function predicate(array $words, int $before): ?array
    {
        for ($to = min(count($words), $before) - 1; $to >= 1; --$to) {
            $state = self::stateAt($words, $to);

            if (! $state) {
                continue;
            }

            $from   = $state['from'];
            $states = [$state['key']];

            /* Left over adverbs and conjunctions, picking up any
               further state joined on. */
            $at = $from - 1;

            while ($at >= 1) {
                if (self::isAdverb($words[$at]) || self::isJoin($words[$at])) {
                    --$at;
                    continue;
                }

                $earlier = self::stateAt($words, $at);

                if (! $earlier || $earlier['from'] < 1) {
                    break;
                }

                array_unshift($states, $earlier['key']);
                $from = $earlier['from'];
                $at   = $from - 1;
            }

            return ['from' => $from, 'to' => $to, 'states' => $states];
        }

        return null;
    }

    /**
     * The state ending at this word, if there is one.
     *
     * Two words wide where the state is written as two - "in place" -
     * so the pair is recognised before its last word is taken for a
     * state on its own.
     *
     * @return array{key: string, from: int}|null
     */
    private static function stateAt(array $words, int $at): ?array
    {
        if ($at >= 1) {
            $pair = self::plain($words[$at - 1]) . ' ' . self::plain($words[$at]);

            if (isset(self::STATES[$pair])) {
                return ['key' => $pair, 'from' => $at - 1];
            }
        }

        $word = self::plain($words[$at]);

        return isset(self::STATES[$word]) ? ['key' => $word, 'from' => $at] : null;
    }

    private static function isAdverb(string $word): bool
    {
        $plain = self::plain($word);

        return str_ends_with($plain, 'ly') && ! isset(self::STATES[$plain]);
    }

    /**
     * A word a subject cannot end on.
     *
     * Articles, prepositions and conjunctions all join one part of a
     * phrase to the next, so a "subject" ending in one is a phrase cut
     * in half rather than the thing being asked about.
     */
    private static function isFunctionWord(string $word): bool
    {
        return in_array(self::plain($word), [
            'a', 'an', 'the', 'and', 'or', 'of', 'in', 'on', 'at', 'to', 'for',
            'with', 'from', 'within', 'by', 'into', 'is', 'are', 'be', 'that',
            'this', 'these', 'those', 'its', 'their', 'every', 'each', 'per', '&',
        ], true);
    }

    private static function isJoin(string $word): bool
    {
        return in_array(self::plain($word), ['and', 'or'], true);
    }

    /** A word with its punctuation off, for looking up. */
    private static function plain(string $word): string
    {
        return mb_strtolower(trim($word, " \t\n\r\0\x0B,.;:()"));
    }

    /** "provide", "provide and display", "install, test and record". */
    private static function join(array $words): string
    {
        if (count($words) <= 1) {
            return (string) ($words[0] ?? '');
        }

        $last = array_pop($words);

        return implode(', ', $words) . ' and ' . $last;
    }

    /** First letter up, the rest as written - these carry acronyms. */
    private static function sentence(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));

        return $text === '' ? '' : mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    /** First letter down, so a phrase can follow "To ensure". */
    private static function lower(string $text): string
    {
        return $text === '' ? '' : mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }
}
