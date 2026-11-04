<?php

namespace App\Support;

/**
 * A checklist question, said back as a finding.
 *
 * The checklists are written as questions, because that is what an
 * inspector answers on the day: "Are fire extinguishers provided at
 * every 15m on each floor?" - yes or no. But a question is not a
 * finding, and a follow-up report full of questions makes a reader do
 * the work of turning each one into what was actually found.
 *
 * So each question is said two ways:
 *
 *   met()     "Fire extinguishers are provided at every 15m on each floor"
 *   pending() "To provide fire extinguishers at every 15m on each floor"
 *
 * Nothing is invented. The words are the checklist's own, re-ordered -
 * the auxiliary moved where a statement wants it, or the state word
 * turned back into the verb that would bring it about. Where the
 * wording does not fit either shape, the requirement is given as it
 * stands rather than mangled into a sentence it does not support: a
 * report that quietly rewrites what an inspector was asked is worse
 * than one that reads a little stiffly.
 */
final class Finding
{
    /**
     * The auxiliaries a checklist question opens with, and the word a
     * statement of it uses instead.
     */
    private const AUXILIARIES = [
        'are' => 'are', 'is' => 'is', 'was' => 'was', 'were' => 'were',
        'has' => 'has', 'have' => 'have', 'does' => null, 'do' => null,
        'did' => null, 'can' => null, 'should' => null,
    ];

    /**
     * The state a requirement asks about, and the verb that brings it
     * about.
     *
     * Every one of these is a word the City's own checklists use. A
     * state not listed here is not guessed at - see the class note.
     */
    private const STATES = [
        'provided'    => 'provide',
        'available'   => 'provide',
        'installed'   => 'install',
        'displayed'   => 'display',
        'equipped'    => 'equip',
        'stored'      => 'store',
        'fitted'      => 'fit',
        'mounted'     => 'mount',
        'separated'   => 'separate',
        'tested'      => 'test',
        'inspected'   => 'inspect',
        'recorded'    => 'record',
        'maintained'  => 'maintain',
        'serviced'    => 'service',
        'marked'      => 'mark',
        'protected'   => 'protect',
        'functional'  => 'put into working order',
        'operational' => 'put into working order',
        'accessible'  => 'make accessible',
        'adequate'    => 'make adequate',
    ];

    /**
     * States written as more than one word, longest first so the
     * longer of two overlapping phrases wins.
     */
    private const PHRASES = [
        'in place' => 'put in place',
    ];

    /** The requirement as met: a plain statement of what is there. */
    public static function met(string $label): string
    {
        $parsed = self::parse($label);

        if (! $parsed) {
            return self::requirement($label);
        }

        [$aux, $subject, $adverb, $predicate, $tail] = $parsed;

        /* Does/Do carry no word into a statement, and the verb after
           them would have to be conjugated to follow one. Left as the
           requirement rather than conjugated by guesswork. */
        if ($aux === null) {
            return self::requirement($label);
        }

        return self::sentence(implode(' ', array_filter(
            [$subject, $aux, $adverb, $predicate, $tail]
        )));
    }

    /** The requirement as outstanding: what has to be done about it. */
    public static function pending(string $label): string
    {
        $parsed = self::parse($label);

        if (! $parsed) {
            return 'To ensure ' . self::lower(self::requirement($label));
        }

        [$aux, $subject, $adverb, $predicate, $tail, $verb] = $parsed;

        if ($aux === null || $verb === null) {
            return 'To ensure ' . self::lower(self::requirement($label));
        }

        return self::sentence(implode(' ', array_filter(
            ['To', $adverb, $verb, $subject, $tail]
        )));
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
        $text = trim(rtrim(trim($label), '?'));
        $text = preg_replace('/\s+/', ' ', $text);

        $words = explode(' ', $text);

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
     * Pull the question apart into the pieces a statement needs.
     *
     * @return array{0: ?string, 1: string, 2: ?string, 3: string, 4: string, 5: ?string}|null
     *         [auxiliary, subject, adverb, predicate, tail, verb]
     */
    private static function parse(string $label): ?array
    {
        $text = trim(rtrim(trim($label), '?'));
        $text = preg_replace('/\s+/', ' ', $text);

        if ($text === '') {
            return null;
        }

        $words = explode(' ', $text);
        $first = mb_strtolower($words[0]);

        if (! array_key_exists($first, self::AUXILIARIES)) {
            return null;
        }

        $aux = self::AUXILIARIES[$first];
        array_shift($words);

        if ($words && mb_strtolower($words[0]) === 'there') {
            array_shift($words);
        }

        /* Where the predicate begins. Searched from the right: in "a
           fire water pump operating at 8-15 bar available" the pump's
           own description carries a state word of its own, and the
           requirement is the last one. */
        $at = self::predicateStart($words);

        if ($at === null || $at < 1) {
            return null;
        }

        /* An adverb belongs with the predicate, not the subject:
           "emergency exit routes and signs clearly provided" is
           "... are clearly provided", never "... clearly are
           provided". */
        $adverb = null;

        if ($at >= 2 && str_ends_with(mb_strtolower($words[$at - 1]), 'ly')) {
            $adverb = $words[$at - 1];
            --$at;
        }

        if ($at < 1) {
            return null;
        }

        $subject    = implode(' ', array_slice($words, 0, $at));
        $predicate  = implode(' ', array_slice($words, $at + ($adverb ? 1 : 0)));
        $head       = self::state($words[$at + ($adverb ? 1 : 0)] ?? '');

        /* Everything after the predicate run - "at every 15m on each
           floor", which a statement keeps where it is and an action
           carries along behind its object. */
        [$predicate, $tail] = self::splitTail(
            array_slice($words, $at + ($adverb ? 1 : 0))
        );

        return [$aux, $subject, $adverb, $predicate, $tail, $head ? self::STATES[$head] ?? null : null];
    }

    /**
     * Index of the word the predicate starts at, searching from the
     * right and then stepping back over any "installed and tested"
     * run of states joined to it.
     */
    private static function predicateStart(array $words): ?int
    {
        for ($i = count($words) - 1; $i >= 1; --$i) {
            if (! self::state($words[$i])) {
                continue;
            }

            /* "installed and functional", "available and displayed" -
               one requirement in two words, so the predicate starts at
               the first of them. */
            while ($i >= 3
                   && in_array(mb_strtolower(trim($words[$i - 1], ',')), ['and', 'or'], true)
                   && self::state($words[$i - 2])) {
                $i -= 2;
            }

            return $i;
        }

        return null;
    }

    /**
     * The predicate, and whatever follows it.
     *
     * The predicate is the run of state words and the conjunctions
     * between them; everything past it qualifies the requirement -
     * where, how many, to what standard - and travels with it.
     */
    private static function splitTail(array $words): array
    {
        $end = 0;

        foreach ($words as $i => $word) {
            $plain = mb_strtolower(trim($word, ','));

            if (self::state($word) || in_array($plain, ['and', 'or'], true)
                || str_ends_with($plain, 'ly')) {
                $end = $i + 1;
                continue;
            }

            break;
        }

        return [
            implode(' ', array_slice($words, 0, $end ?: 1)),
            implode(' ', array_slice($words, $end ?: 1)),
        ];
    }

    /** The state this word names, if it names one. */
    private static function state(string $word): ?string
    {
        $plain = mb_strtolower(trim($word, " \t\n\r\0\x0B,.;:()"));

        return isset(self::STATES[$plain]) ? $plain : null;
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
