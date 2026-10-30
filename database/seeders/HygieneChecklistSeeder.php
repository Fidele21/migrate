<?php

namespace Database\Seeders;

use App\Models\ChecklistItem;
use App\Models\ChecklistSection;
use App\Models\ChecklistTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Hygiene inspection — what every chapter's seeder has in common.
 *
 * The City of Kigali hygiene instructions (No 01/09 of 15/09/2016) are
 * organised into chapters, and each chapter gives a separate list of
 * questions for each kind of premises it covers: Chapter III asks one set
 * of a restaurant and quite another of a prison. One chapter is one
 * inspection type, and each kind of premises within it is a stage
 * carrying its own published checklist — the same arrangement
 * construction uses for substructure and superstructure, and a desk
 * review for its kind of application.
 *
 * A chapter that gives a single list has no kinds and publishes one
 * checklist against a null stage. config/hygiene.php holds which is
 * which; a subclass here holds only the questions.
 *
 * Every question in the source carries one mark and the instructions set
 * no weights, so a subclass lists labels and nothing else and MARK is
 * applied to all of them. A score is therefore the proportion of a
 * chapter's questions answered compliantly. Weights are not invented
 * here: if the unit decides a blocked fire exit should outweigh an
 * unpainted wall, that is a decision for the unit, and giving items
 * differing weights means giving this a per-item structure like
 * construction's.
 *
 * None of these items is a prohibition. Each is written as something the
 * premises must have or must do, so Yes is compliant throughout.
 */
abstract class HygieneChecklistSeeder extends Seeder
{
    /** The mark the source gives every question in every chapter. */
    private const MARK = 1;

    /** The chapter's inspection type code, a key of config('hygiene.chapters'). */
    abstract protected function typeCode(): string;

    /**
     * The chapter's questions, keyed by the stage that serves them.
     *
     * Each entry is [section number, section title, [question, ...]].
     * The key is a kind from config('hygiene.chapters.*.kinds'), or an
     * empty string for a chapter with one checklist and no kinds.
     */
    abstract protected function checklists(): array;

    public function run(): void
    {
        $code    = $this->typeCode();
        $chapter = config('hygiene.chapters.' . $code);

        if (! $chapter) {
            $this->command->warn("  no chapter configured for [{$code}], skipped.");

            return;
        }

        DB::transaction(function () use ($code, $chapter) {
            foreach ($this->checklists() as $stage => $sheet) {
                $kind = $chapter['kinds'][$stage] ?? null;

                /* A kind names the checklist, because that is what the
                   officer chose on the form. A chapter with one checklist
                   is named by the chapter alone. */
                $this->publish(
                    $code,
                    $stage === '' ? null : (string) $stage,
                    $kind ? $chapter['name'] . ' — ' . $kind : $chapter['name'],
                    $sheet
                );
            }
        });
    }

    /** One checklist: a new version of this type and stage, published now. */
    private function publish(string $code, ?string $stage, string $name, array $sheet): void
    {
        $next = (int) ChecklistTemplate::where('type_code', $code)
            ->when($stage, fn ($q) => $q->where('stage', $stage))
            ->when(! $stage, fn ($q) => $q->whereNull('stage'))
            ->max('version') + 1;

        $template = ChecklistTemplate::create([
            'type_code'    => $code,
            'stage'        => $stage,
            'name'         => $name,
            'version'      => $next,
            'published_at' => now(),
        ]);

        [$number, $title, $questions] = $sheet;

        $section = ChecklistSection::create([
            'template_id'    => $template->id,
            'section_number' => $number,
            'title'          => $title,
            'sort_order'     => 1,
        ]);

        foreach ($questions as $i => $question) {
            ChecklistItem::create([
                'section_id'     => $section->id,
                'item_code'      => $number . '.' . ($i + 1),
                'label'          => $question,
                'max_score'      => self::MARK,
                'allows_na'      => true,
                'is_prohibition' => false,
                'sort_order'     => $i + 1,
            ]);
        }

        $this->command->info("  {$name} v{$next} — " . count($questions) . ' items.');
    }
}
