<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A fault an inspector may record against a premises.
 *
 * Faults are not checklist items. A checklist asks whether a requirement
 * is met and scores the answer; a fault is a specific contravention with
 * a sanction attached, drawn from the schedule in the Urban Planning
 * Code.
 *
 * A premises can score well and still carry a fault — a site with good
 * safety practice built without a permit is compliant on the checklist
 * and unlawful nonetheless.
 */
class Fault extends Model
{
    use HasFactory;

    protected $fillable = ['type_code', 'code', 'title', 'title_rw', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function sanctions(): HasMany
    {
        return $this->hasMany(FaultSanction::class)->orderBy('id');
    }

    public function scopeForType($q, string $code)
    {
        return $q->where('type_code', $code)->where('is_active', true)->orderBy('sort_order');
    }

    /**
     * The schedule of faults an inspection type draws on, or null where it
     * records none.
     *
     * Asked here so the form and the save agree. The panel was shown for
     * construction and saveFaults() returned early for everything else, so
     * either could have been widened without the other and the faults an
     * officer selected would have been silently dropped.
     */
    public static function scheduleFor(?string $typeCode): ?string
    {
        if ($typeCode === null) {
            return null;
        }

        return config('construction.fault_schedules.' . $typeCode);
    }

    /** May an inspection of this type record a fault at all? */
    public static function recordableFor(?string $typeCode): bool
    {
        return self::scheduleFor($typeCode) !== null;
    }

    /** The name to print, in Kinyarwanda where the unit has given one. */
    public function nameInKinyarwanda(): string
    {
        return filled($this->title_rw) ? $this->title_rw : $this->title;
    }

    /**
     * A scope reduced to a key, so case and spacing cannot divide a match.
     *
     * Two rows of the schedule were stored as "Public use buildings Category
     * 4 and 5" and "Public use buildings category 4 and 5" - the same rule,
     * spelled two ways.
     */
    private static function scopeKey(?string $scope): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $scope) ?? ''));
    }

    /** The sanction that applies whatever the category, where there is one. */
    public function unscopedSanction(): ?FaultSanction
    {
        return $this->sanctions->firstWhere('scope_kind', 'all');
    }

    /** Every sanction this fault carries, keyed by the scope it applies to. */
    public function sanctionsByScope(): array
    {
        $map = [];

        foreach ($this->sanctions as $s) {
            $map[self::scopeKey($s->scope)] = $s;
        }

        return $map;
    }

    /**
     * The sanction that applies to a premises of a given category.
     *
     * A sanction scoped to "all" applies whatever the category. Where a
     * fault is scoped by road class or protected area instead, the caller
     * supplies that value rather than a building category.
     *
     * Matched by name. It used to ask whether the chosen category appeared
     * anywhere inside the scope text, which found "Category 4" inside
     * "Category 4 and 5" and never found "Category 5" there at all - so
     * five faults quietly carried no sanction for a Category 5 premises.
     * The schedule now holds one row per category and this looks the row up.
     *
     * And no fallback to "the only row": where a fault had exactly one
     * category-scoped sanction, leaving the category blank returned it
     * regardless, which would have charged a Category 1 house fault 8's
     * Category 3 penalty. Blank resolves nothing.
     */
    public function sanctionFor(?string $scope): ?FaultSanction
    {
        if ($all = $this->unscopedSanction()) {
            return $all;
        }

        if (blank($scope)) {
            return null;
        }

        return $this->sanctionsByScope()[self::scopeKey($scope)] ?? null;
    }

    /**
     * The schedule for this fault as the drafting panel reads it.
     *
     * Resolved here, so the figure an officer is shown and the figure the
     * record keeps cannot differ. The panel used to re-implement the
     * matching in JavaScript, and the two disagreed on a blank category:
     * the screen said no sanction while the save kept FRW 2,000,000.
     *
     * @return array{kind: string, any: ?array, by: array<string, array>}
     */
    public function scheduleForPanel(): array
    {
        $row = fn (FaultSanction $s) => [
            'scope'  => $s->scope,
            'amount' => $s->amount === null ? null : (float) $s->amount,
            'action' => $s->action,
            'liable' => $s->liable,
        ];

        $all = $this->unscopedSanction();

        return [
            'kind' => $this->scopeKind(),
            'any'  => $all ? $row($all) : null,
            'by'   => array_map($row, $this->sanctionsByScope()),
        ];
    }

    /** Whether this fault's sanction depends on something the officer must choose. */
    public function needsScope(): bool
    {
        return $this->sanctions->count() > 1
            && ! $this->sanctions->contains('scope_kind', 'all');
    }

    /** What kind of thing the scope is, for labelling the chooser. */
    public function scopeKind(): string
    {
        return $this->sanctions->first()?->scope_kind ?? 'all';
    }
}
