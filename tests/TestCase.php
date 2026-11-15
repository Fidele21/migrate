<?php

namespace Tests;

use App\Models\Assignment;
use App\Models\District;
use App\Models\User;
use App\Services\AssignedActivities;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Dispatch work to a field officer, in every live category.
     *
     * A field officer may only start the categories assigned to them -
     * see App\Services\AssignedActivities. A test about the inspection
     * form, or about faults, or about what a fine comes to, is not also
     * a test of who was given what, so it says the work was theirs and
     * gets on with its own subject. Tests that are about the dispatch
     * itself assign deliberately instead; see AssignedActivitiesTest.
     *
     * One assignment per category, over a window wide enough that no
     * caller has to think about dates.
     */
    protected function dispatchEveryActivityTo(User $officer): void
    {
        /* A rank that hands work down is not held to what it was given,
           so there is nothing to dispatch and nothing to pay for. */
        if (! AssignedActivities::binds($officer)) {
            return;
        }

        $dispatcher = User::factory()->create([
            'name' => 'WORK DISPATCHER', 'is_active' => true,
            'district_id' => $officer->district_id
                ?: District::query()->value('id'),
        ]);

        foreach (config('inspection_types.groups') as $group) {
            foreach ($group['types'] as $code => $type) {
                if (empty($type['live'])) {
                    continue;
                }

                $assignment = Assignment::create([
                    'type_code'   => $code,
                    'quantity'    => 50,
                    'sharing'     => Assignment::INDIVIDUAL,
                    'starts_on'   => '2020-01-01',
                    'due_on'      => '2039-12-31',
                    'assigned_by' => $dispatcher->id,
                    'district_id' => $officer->district_id,
                    'status'      => Assignment::ACTIVE,
                ]);

                $assignment->members()->attach($officer->id);
            }
        }
    }
}
