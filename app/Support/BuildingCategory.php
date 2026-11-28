<?php

namespace App\Support;

/**
 * The category a building falls in, and which inspections owe one.
 *
 * Thirty-nine of the fifty-two sanctions in the fault schedule are
 * priced by building category, so an inspection that does not state it
 * can record a fault carrying no amount. Until now only construction
 * and a desk review asked for it on the form, and the faults panel
 * asked on behalf of the others - but only where a fault schedule had
 * been seeded. Every other type offered the officer no way to give it
 * at all.
 *
 * Every type asks for it now, and every type but the hygiene ones has
 * to answer. One place decides that, read by the form, by the
 * validation rules and by the faults panel alike - two fields with the
 * same id would be worse than none, and three rules disagreeing about
 * whether a field is required would be worse still.
 */
class BuildingCategory
{
    /** The five categories of the Urban Planning Code. */
    public static function all(): array
    {
        return config('construction.categories', [
            'Category 1',
            'Category 2',
            'Category 3',
            'Category 4',
            'Category 5',
        ]);
    }

    /**
     * Must this inspection state the building category?
     *
     * Everything but a hygiene inspection, which judges how a premises
     * is kept rather than what was built. See
     * config('construction.category_not_required_by').
     */
    public static function requiredFor(?string $code): bool
    {
        return ! in_array(
            (string) $code,
            config('construction.category_not_required_by', []),
            true
        );
    }

    /**
     * Does this type's own fields partial already carry the select?
     *
     * Construction and a desk review each ask for it among their own
     * particulars, where it reads naturally beside the permit. Those
     * two keep their field; every other type is served the shared one.
     */
    public static function askedInOwnPartial(?string $code): bool
    {
        return in_array(
            (string) $code,
            config('construction.category_asked_by', []),
            true
        );
    }

    /**
     * Should the shared field be rendered for this type?
     *
     * Exactly where the type's own partial does not carry one, which
     * keeps one select on the page and no more. The faults panel no
     * longer renders its own: it did so only where a fault schedule
     * existed, which is why most types had no field at all.
     */
    public static function sharedFieldShownFor(?string $code): bool
    {
        return ! self::askedInOwnPartial($code);
    }

    /**
     * The validation rule for the building_category field.
     *
     * Required to complete, optional to save a draft - the same line
     * every other judgement on the form is held to. An officer part way
     * through has not established it yet, and a draft that cannot be
     * saved is a draft that gets abandoned.
     */
    public static function rule(?string $code): array
    {
        $rule = ['nullable', 'string', 'max:80'];

        if (self::requiredFor($code)) {
            $rule[] = 'required_if:action,complete';
        }

        return $rule;
    }
}
