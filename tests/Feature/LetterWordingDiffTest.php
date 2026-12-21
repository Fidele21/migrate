<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\LetterText;
use App\Services\LetterWordingDiff;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A reviewer is shown what the officer changed, not merely that they did.
 *
 * The fault this closes: a letter carrying the officer's own wording
 * reached the Director, the Senior Inspector and the Chief with nothing on
 * the review screen saying so at all - the "wording was edited" line lives
 * on letter/show, which the officer who edited it reads and the reviewer
 * need never open. A deadline cut from thirty days to fifteen was
 * therefore indistinguishable, on the screen the approval is given from,
 * from an untouched letter.
 *
 * See App\Services\LetterWordingDiff and partials/letter-wording-diff.
 */
class LetterWordingDiffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function chief(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('Chief Inspector');

        return $user->fresh();
    }

    /** An enforcement letter for a Desk Review - no approved form, so the baseline is the standard clauses. */
    private function letter(?string $letterBody = null): Document
    {
        $inspector = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $inspector->assignRole('Inspector');

        $entity = Entity::create([
            'type_code' => 'DESK_REVIEW', 'name' => 'A FILE REVIEWED', 'owner' => 'SOME OWNER',
            'district' => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'desk_review',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 60,
        ]);

        return Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
            'status' => Document::PENDING_CHIEF, 'district_id' => $inspection->district_id,
            'title' => $entity->name, 'created_by' => $inspector->id,
            'subject' => 'Ibisabwa', 'salutation' => 'company',
            'letter_body' => $letterBody,
        ]);
    }

    /** The state of each block, in order, for asserting on the shape of a diff. */
    private function states(Document $letter): array
    {
        return array_column(LetterWordingDiff::for($letter) ?? [], 'state');
    }

    /* ==============================================================
       When there is nothing to show
       ============================================================== */

    public function test_a_letter_following_the_standard_wording_has_no_diff(): void
    {
        $this->assertNull(LetterWordingDiff::for($this->letter()));
    }

    /**
     * The agreement that matters: a body identical to the starting draft is
     * one LetterController::bodyFrom() would never have stored, so the two
     * must answer "was this edited" the same way.
     */
    public function test_wording_saved_unchanged_reports_no_change(): void
    {
        $letter = $this->letter();
        $letter->update(['letter_body' => LetterText::startingDraft($letter)]);

        $this->assertFalse(LetterWordingDiff::changed($letter->fresh()));
    }

    /* ==============================================================
       What the reviewer is shown
       ============================================================== */

    public function test_a_shortened_deadline_is_marked_word_by_word(): void
    {
        $letter = $this->letter();

        $approved = LetterText::split(LetterText::startingDraft($letter));
        $this->assertNotEmpty($approved, 'the standard clauses must yield a starting draft');

        /* One word of one paragraph, which is exactly the change a reviewer
           reading the finished letter cannot see. */
        $edited = $approved;
        $edited[0] = $approved[0] . ' Mu gihe cy\'iminsi 15.';

        $letter->update(['letter_body' => LetterText::join($edited)]);

        $blocks = LetterWordingDiff::for($letter->fresh());

        $this->assertSame(LetterWordingDiff::CHANGED, $blocks[0]['state']);

        /* The added words are marked as added, and nothing of the paragraph
           that survived is marked at all. */
        $added = collect($blocks[0]['words'])
            ->where('state', LetterWordingDiff::ADDED)->pluck('text')->join(' ');

        $this->assertStringContainsString('15', $added);

        $this->assertEmpty(
            collect($blocks[0]['words'])->where('state', LetterWordingDiff::REMOVED),
            'nothing was deleted, so nothing may be shown struck'
        );
    }

    public function test_a_paragraph_added_near_the_top_does_not_report_the_rest_as_changed(): void
    {
        $letter   = $this->letter();
        $approved = LetterText::split(LetterText::startingDraft($letter));

        if (count($approved) < 2) {
            $this->markTestSkipped('the standard clauses yield too few paragraphs for this case');
        }

        $edited = $approved;
        array_splice($edited, 1, 0, ['Iyi ni interuro nshya rwose.']);

        $letter->update(['letter_body' => LetterText::join($edited)]);

        $states = $this->states($letter->fresh());

        $this->assertSame(LetterWordingDiff::ADDED, $states[1]);

        /* Everything either side is untouched. An alignment that merely
           walked the two bodies in step would report every paragraph from
           the second down as rewritten. */
        $this->assertSame(
            [LetterWordingDiff::ADDED],
            array_values(array_unique(array_diff($states, [LetterWordingDiff::SAME])))
        );
    }

    public function test_a_dropped_paragraph_is_shown_as_dropped(): void
    {
        $letter   = $this->letter();
        $approved = LetterText::split(LetterText::startingDraft($letter));

        if (count($approved) < 2) {
            $this->markTestSkipped('the standard clauses yield too few paragraphs for this case');
        }

        $edited = $approved;
        array_splice($edited, 1, 1);

        $letter->update(['letter_body' => LetterText::join($edited)]);

        $this->assertContains(LetterWordingDiff::REMOVED, $this->states($letter->fresh()));
        $this->assertSame(1, LetterWordingDiff::tally($letter->fresh())['removed']);
    }

    /**
     * A paragraph struck and an unrelated one written is two acts, not one
     * rewrite - pairing them would show the reviewer a word diff between
     * two sentences with nothing to do with each other.
     */
    public function test_an_unrelated_replacement_is_not_read_as_a_rewrite(): void
    {
        $letter = $this->letter();

        $letter->update(['letter_body' => LetterText::join([
            'Ikibanza cyanyu ntikijyanye n\'amabwiriza y\'umutekano w\'inyubako.',
        ])]);

        $states = $this->states($letter->fresh());

        $this->assertNotContains(LetterWordingDiff::CHANGED, $states);
        $this->assertContains(LetterWordingDiff::ADDED, $states);
    }

    /**
     * The largest body the form will accept does not take the screen down.
     *
     * letter_body is validated at 40,000 characters, which as one unbroken
     * paragraph is thousands of words; a word-by-word alignment table that
     * size would exhaust the request. Past LetterWordingDiff's ceiling the
     * paragraph is reported as wholly replaced instead - coarse, and still
     * an answer. See align().
     */
    public function test_the_longest_body_the_form_accepts_is_still_diffed(): void
    {
        $letter = $this->letter();

        /* 40,000 characters as a single paragraph - no blank line in it, so
           none of it can be broken up into cheaper comparisons. */
        $letter->update([
            'letter_body' => rtrim(str_repeat('ijambo ', 5700)),
        ]);

        $before = memory_get_usage();
        $blocks = LetterWordingDiff::for($letter->fresh());
        $spent  = memory_get_usage() - $before;

        $this->assertNotEmpty($blocks);

        $this->assertLessThan(64 * 1024 * 1024, $spent,
            'the alignment table grew past the ceiling that is meant to cap it');

        /* Coarse, but it must still say the officer wrote something. */
        $this->assertContains(LetterWordingDiff::ADDED, array_column($blocks, 'state'));
    }

    /* ==============================================================
       The review screen
       ============================================================== */

    public function test_the_review_screen_tells_the_reviewer_the_wording_is_the_officers_own(): void
    {
        $letter   = $this->letter();
        $approved = LetterText::split(LetterText::startingDraft($letter));

        $edited = $approved;
        $edited[0] = $approved[0] . ' Mu gihe cy\'iminsi 15.';

        $letter->update(['letter_body' => LetterText::join($edited)]);

        $this->actingAs($this->chief())
            ->get(route('letter.review', $letter))
            ->assertOk()
            ->assertSee('What Changed')
            /* Not the apostrophe: the view writes it as &rsquo; and an
               assertion spelling it ’ would fail on the entity rather than
               on anything about the letter. */
            ->assertSee('The wording is this officer', false);
    }

    public function test_the_review_screen_offers_no_diff_for_a_letter_following_the_wording(): void
    {
        $letter = $this->letter();
        $letter->update(['letter_body' => LetterText::startingDraft($letter)]);

        $this->actingAs($this->chief())
            ->get(route('letter.review', $letter))
            ->assertOk()
            ->assertDontSee('What Changed');
    }
}
