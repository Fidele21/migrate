<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Who may sign a notice that shuts a business.
 *
 * Both Mayors used to hold one permission covering both closures, so either
 * could sign either letter and each saw the other's in their box. Shutting a
 * premises for a season and shutting it for good are not the same decision:
 * a permanent closure is the Lord Mayor's signature, a temporary one the
 * Vice Mayor's.
 */
class ClosureApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function officer(string $role): User
    {
        $user = User::factory()->create([
            'name'        => $role,
            'is_active'   => true,
            'district_id' => null,
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function closure(string $type): Document
    {
        return Document::create([
            'type'        => 'letter',
            'letter_type' => $type,
            'title'       => 'Closure notice',
            'status'      => Document::PENDING_CHIEF,
            'created_by'  => $this->officer('Inspector')->id,
        ]);
    }

    /* ==============================================================
       The signature each Mayor holds
       ============================================================== */

    public function test_the_lord_mayor_approves_a_permanent_closure(): void
    {
        $this->assertTrue(
            $this->officer('Lord Mayor')->can('approve', $this->closure('closure_permanent'))
        );
    }

    public function test_the_vice_mayor_approves_a_temporary_closure(): void
    {
        $this->assertTrue(
            $this->officer('Vice Mayor')->can('approve', $this->closure('closure_temporary'))
        );
    }

    /* ==============================================================
       And the one they do not
       ============================================================== */

    public function test_the_vice_mayor_does_not_approve_a_permanent_closure(): void
    {
        $this->assertFalse(
            $this->officer('Vice Mayor')->can('approve', $this->closure('closure_permanent')),
            'Shutting a business for good is the Lord Mayor\'s decision.'
        );
    }

    public function test_the_lord_mayor_does_not_approve_a_temporary_closure(): void
    {
        $this->assertFalse(
            $this->officer('Lord Mayor')->can('approve', $this->closure('closure_temporary'))
        );
    }

    /* ==============================================================
       Everyone else
       ============================================================== */

    public function test_the_chief_inspector_approves_ordinary_letters_not_closures(): void
    {
        $chief = $this->officer('Chief Inspector');

        $ordinary = Document::create([
            'type'        => 'letter',
            'letter_type' => 'enforcement',
            'title'       => 'Enforcement notice',
            'status'      => Document::PENDING_CHIEF,
            'created_by'  => $chief->id,
        ]);

        $this->assertTrue($chief->can('approve', $ordinary));
    }

    public function test_an_inspector_approves_no_closure(): void
    {
        $inspector = $this->officer('Inspector');

        $this->assertFalse($inspector->can('approve', $this->closure('closure_permanent')));
        $this->assertFalse($inspector->can('approve', $this->closure('closure_temporary')));
    }

    /* ==============================================================
       And each Mayor's box shows only theirs
       ============================================================== */

    public function test_each_mayor_sees_only_the_closure_they_sign(): void
    {
        $this->closure('closure_permanent')->update(['title' => 'PERMANENT NOTICE']);
        $this->closure('closure_temporary')->update(['title' => 'TEMPORARY NOTICE']);

        $this->actingAs($this->officer('Lord Mayor'))->get(route('mybox'))
            ->assertOk()
            ->assertSee('PERMANENT NOTICE')
            ->assertDontSee('TEMPORARY NOTICE');

        $this->actingAs($this->officer('Vice Mayor'))->get(route('mybox'))
            ->assertOk()
            ->assertSee('TEMPORARY NOTICE')
            ->assertDontSee('PERMANENT NOTICE');
    }
}
