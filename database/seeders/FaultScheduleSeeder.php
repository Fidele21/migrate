<?php

namespace Database\Seeders;

use App\Models\Fault;
use App\Models\FaultSanction;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The administrative sanctions schedule for construction faults.
 *
 * Taken from the Urban Planning Code. Twenty-two faults, fifty-two
 * sanctions, because most vary by building category: the same
 * development started without a permit costs 300,000 in Category 2 and
 * 7,000,000 in Category 5.
 *
 * Three faults carry no fine. Unauthorised development that does not
 * comply is removed at the defaulter's cost; a permit issued against the
 * planning documents is removed at the issuing authority's cost; and
 * construction threatening stability is suspended pending an audit.
 * Those are not omissions — the sanction is the action, not a payment.
 *
 * Re-running replaces the schedule. Sanctions already recorded against an
 * inspection keep their own copy of the amount and the action, so an
 * amendment here does not alter what was owed on the day.
 */
class FaultScheduleSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $n = 0;
            $removed = 0;
            $released = 0;

            foreach ($this->schedule() as $order => $f) {
                $fault = Fault::updateOrCreate(
                    ['type_code' => 'construction', 'code' => $f['code']],
                    [
                        'title'      => $f['title'],
                        /* The letters that impose these fines are written in
                           Kinyarwanda, and the unit's schedule carries both
                           names. The fault reached those letters in English
                           because English was the only name held. */
                        'title_rw'   => $f['title_rw'] ?? null,
                        'sort_order' => $order + 1,
                        'is_active'  => true,
                    ]
                );

                /* Matched on the scope, so a row that is still in the
                   schedule keeps its id. Deleting and rewriting them all
                   broke outright once an inspection referenced one:
                   inspection_faults.fault_sanction_id is a foreign key. */
                $keep = [];

                foreach ($f['sanctions'] as $s) {
                    $sanction = $fault->sanctions()->updateOrCreate(
                        ['scope_kind' => $s['kind'], 'scope' => $s['scope']],
                        [
                            'liable' => $s['liable'],
                            'amount' => $s['amount'],
                            'action' => $s['action'],
                        ]
                    );

                    $keep[] = $sanction->id;
                    $n++;
                }

                /* Rows the schedule no longer has - the compound "Category 4
                   and 5" ones, now one row per category. A recorded fault
                   keeps its own copy of the amount and the action, so the
                   reference is released and the record left alone: what was
                   owed on the day stands, whatever the schedule says since. */
                $gone = $fault->sanctions()->whereNotIn('id', $keep)->pluck('id');

                if ($gone->isNotEmpty()) {
                    $released += DB::table('inspection_faults')
                        ->whereIn('fault_sanction_id', $gone)
                        ->update(['fault_sanction_id' => null]);

                    $fault->sanctions()->whereIn('id', $gone)->delete();
                    $removed += $gone->count();
                }
            }

            $this->command->info(Fault::where('type_code', 'construction')->count()
                . " faults, {$n} sanctions."
                . ($removed ? " {$removed} superseded sanctions removed." : '')
                . ($released ? " {$released} recorded faults released from a sanction that no"
                    . ' longer exists; their recorded amounts are unchanged.' : ''));
        });
    }

    /**
     * The schedule as the Inspection Unit publishes it.
     *
     * Generated from the unit's own document — "LIST OF FAULTS AND FINE",
     * which lists twenty-two faults with the categories and amounts for
     * each — rather than transcribed. It was transcribed once and two
     * faults came out wrong: fault 8 lost its Category 4 and Category 5
     * rows entirely, so neither attracted a fine, and fault 9's two
     * different amounts were collapsed into one row carrying the higher,
     * which charged a Category 4 premises FRW 5,000,000 where the schedule
     * sets FRW 2,000,000.
     *
     * One row per category, never "Category 4 and 5". A compound label
     * cannot be matched against a single category without guessing, and the
     * guess that was there — does the chosen category appear inside the
     * label? — found Category 4 and never Category 5.
     *
     * The action wording and the liable party are not in the document and
     * are the unit's earlier text, carried forward.
     */
    private function schedule(): array
    {
        return [
            [
                'code'     => '1',
                'title'    => 'New development started without permit but complying with regulations',
                'title_rw' => 'Gutangira inyubako nshya nta ruhushya, ariko yubahiriza amabwiriza',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 2',
                        'liable' => 'Defaulter',
                        'amount' => 300000,
                        'action' => 'FRW 300,000 and request for permit; suspension until authorization granted',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 3',
                        'liable' => 'Defaulter',
                        'amount' => 1000000,
                        'action' => 'FRW 1,000,000 and request for permit; suspension until authorization granted',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => 'Defaulter',
                        'amount' => 3000000,
                        'action' => 'FRW 3,000,000 and request for permit; suspension until authorization granted',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => 'Defaulter',
                        'amount' => 7000000,
                        'action' => 'FRW 7,000,000 and request for permit; suspension until authorization granted',
                    ],
                ],
            ],
            [
                'code'     => '2',
                'title'    => 'New development started without permit and not complying with regulations',
                'title_rw' => 'Gutangira inyubako nshya nta ruhushya kandi itubahiriza amabwiriza',
                'sanctions' => [
                    [
                        'kind'   => 'all',
                        'scope'  => 'All categories',
                        'liable' => 'Defaulter',
                        'amount' => null,
                        'action' => 'Removal at cost of defaulter',
                    ],
                ],
            ],
            [
                'code'     => '3',
                'title'    => 'Rehabilitation development started without permit',
                'title_rw' => 'Gutangira kuvugurura inyubako nta ruhushya',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 2',
                        'liable' => 'Defaulter',
                        'amount' => 300000,
                        'action' => 'FRW 300,000 and request for permit; suspension until authorization granted',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 3',
                        'liable' => 'Defaulter',
                        'amount' => 1000000,
                        'action' => 'FRW 1,000,000 and request for permit; suspension until authorization granted',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => 'Defaulter',
                        'amount' => 3000000,
                        'action' => 'FRW 3,000,000 and request for permit; suspension until authorization granted',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => 'Defaulter',
                        'amount' => 7000000,
                        'action' => 'FRW 7,000,000 and request for permit; suspension until Permit issued',
                    ],
                ],
            ],
            [
                'code'     => '4',
                'title'    => 'Development without requesting mandatory foundation inspection',
                'title_rw' => 'Kubaka nta gusaba igenzura ry’Umusingi ritegetswe',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 3',
                        'liable' => 'Permittee',
                        'amount' => 300000,
                        'action' => 'FRW 300,000 and suspension until payment',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => 'Permittee',
                        'amount' => 1000000,
                        'action' => 'FRW 1,000,000 and suspension until payment',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => 'Permittee',
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and suspension until payment',
                    ],
                ],
            ],
            [
                'code'     => '5',
                'title'    => 'Occupation without occupation permit',
                'title_rw' => 'Gukoresha inyubako nta ruhushya rwo kuyikoresha',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 3',
                        'liable' => 'Defaulter',
                        'amount' => 500000,
                        'action' => 'FRW 500,000 and request for permit; suspension of new activities until permit issued',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => 'Defaulter',
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and request for permit; suspension until permit issued',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => 'Defaulter',
                        'amount' => 2500000,
                        'action' => 'FRW 2,500,000 and request for permit; suspension until permit issued',
                    ],
                ],
            ],
            [
                'code'     => '6',
                'title'    => 'Change of building use without permit',
                'title_rw' => 'Guhindura imikoreshereze y’inyubako nta ruhushya',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 2',
                        'liable' => null,
                        'amount' => 50000,
                        'action' => 'FRW 50,000 and suspension of new activities until permit issued',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 3',
                        'liable' => null,
                        'amount' => 500000,
                        'action' => 'FRW 500,000 and suspension of new activities until permit issued',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => null,
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and request for permit; suspension of new activities until permit issued',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => null,
                        'amount' => 2500000,
                        'action' => 'FRW 2,500,000 and request for permit; suspension of new activities until permit issued',
                    ],
                ],
            ],
            [
                'code'     => '7',
                'title'    => 'Demolition without permit',
                'title_rw' => 'Gusenya inyubako nta ruhushya',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => null,
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and request for permit; suspension until permit issued',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => null,
                        'amount' => 5000000,
                        'action' => 'FRW 5,000,000 and request for permit; suspension until permit issued',
                    ],
                ],
            ],
            [
                'code'     => '8',
                'title'    => 'Construction without certified architect/engineer',
                'title_rw' => 'Kubaka nta muhanga wemewe mu by’ubwubatsi',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 3',
                        'liable' => 'Permittee',
                        'amount' => 300000,
                        'action' => 'FRW 300,000, suspension of building activities until compliance',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => 'Permittee',
                        'amount' => 1000000,
                        'action' => 'FRW 1,000,000, suspension of building activities until compliance',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => 'Permittee',
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000, suspension of building activities until compliance',
                    ],
                ],
            ],
            [
                'code'     => '9',
                'title'    => 'Construction without contractor and supervisor',
                'title_rw' => 'Kubaka nta rwiyemezamirimo n’umugenzuzi w’imirimo',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => 'Permittee',
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and request for permit; suspension until compliance',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => 'Permittee',
                        'amount' => 5000000,
                        'action' => 'FRW 5,000,000 and request for permit; suspension until compliance',
                    ],
                ],
            ],
            [
                'code'     => '10',
                'title'    => 'Continuing construction after building permit expiry',
                'title_rw' => 'Gukomeza imirimo nyuma y’uko uruhushya rwo kubaka rurangiye',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 2',
                        'liable' => 'Permittee',
                        'amount' => 50000,
                        'action' => 'FRW 50,000 and request for permit renewal; suspension until authorization granted',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 3',
                        'liable' => 'Permittee',
                        'amount' => 500000,
                        'action' => 'FRW 500,000 and request for permit renewal; suspension until authorization granted',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => 'Permittee',
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and request for permit renewal; suspension until authorization granted',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => 'Permittee',
                        'amount' => 2500000,
                        'action' => 'FRW 2,500,000 and request for permit renewal; suspension until authorization granted',
                    ],
                ],
            ],
            [
                'code'     => '11',
                'title'    => 'Building permit violating land-use and planning documents',
                'title_rw' => 'Uruhushya rwo kubaka rutubahiriza inyandiko z’imikoreshereze y’ubutaka n’imitunganyirize y’imijyi',
                'sanctions' => [
                    [
                        'kind'   => 'all',
                        'scope'  => 'All categories',
                        'liable' => 'Issuing authority',
                        'amount' => null,
                        'action' => 'Removal at the cost of the issuing authority with possible compensation to the permittee after assessment of the case',
                    ],
                ],
            ],
            [
                'code'     => '12',
                'title'    => 'Construction violating building safety and stability',
                'title_rw' => 'Kubaka binyuranyije n’umutekano n’ubudahangarwa bw’inyubako',
                'sanctions' => [
                    [
                        'kind'   => 'all',
                        'scope'  => 'All categories',
                        'liable' => 'Defaulter',
                        'amount' => null,
                        'action' => 'Immediate Suspension of construction activities; Correction of defects or removal based on building assessment Audit report',
                    ],
                ],
            ],
            [
                'code'     => '13',
                'title'    => 'Non-compliance with approved building plans',
                'title_rw' => 'Kutubahiriza igishushanyo cy’inyubako cyemejwe',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 2',
                        'liable' => 'Permittee',
                        'amount' => 50000,
                        'action' => 'FRW 50,000 and immediate correction',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 3',
                        'liable' => 'Permittee',
                        'amount' => 500000,
                        'action' => 'FRW 500,000 and immediate correction, or request for permit to modify; suspension until compliance',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => 'Permittee',
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and immediate correction, or request for permit to modify; suspension until compliance',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => 'Permittee',
                        'amount' => 2500000,
                        'action' => 'FRW 2,500,000 and immediate correction, or request for permit to modify; suspension until compliance',
                    ],
                ],
            ],
            [
                'code'     => '14',
                'title'    => 'Non-compliance with fire-safety equipment and facilities',
                'title_rw' => 'Kutubahiriza ibikoresho n’ibikorwa byo kwirinda inkongi',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => null,
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and obligation to comply',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => null,
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and obligation to comply',
                    ],
                ],
            ],
            [
                'code'     => '15',
                'title'    => 'Non-compliance with security equipment',
                'title_rw' => 'Kutubahiriza ibikoresho by’umutekano',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => null,
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and obligation to comply',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => null,
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and obligation to comply',
                    ],
                ],
            ],
            [
                'code'     => '16',
                'title'    => 'Construction without required insurance',
                'title_rw' => 'Kubaka nta bwishingizi busabwa',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 3',
                        'liable' => null,
                        'amount' => 500000,
                        'action' => 'FRW 500,000 and obligation to comply',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => null,
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and obligation to comply',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => null,
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and obligation to comply',
                    ],
                ],
            ],
            [
                'code'     => '17',
                'title'    => 'Occupation/use without required insurance',
                'title_rw' => 'Gukoresha inyubako nta bwishingizi busabwa',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => null,
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and obligation to comply',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => null,
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and obligation to comply',
                    ],
                ],
            ],
            [
                'code'     => '18',
                'title'    => 'Non-compliance with inspector\'s instructions',
                'title_rw' => 'Kutubahiriza amabwiriza y’umugenzuzi',
                'sanctions' => [
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 2',
                        'liable' => 'Permittee or defaulter',
                        'amount' => 50000,
                        'action' => 'FRW 50,000 and obligation to comply',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 3',
                        'liable' => 'Permittee or defaulter',
                        'amount' => 500000,
                        'action' => 'FRW 500,000 and obligation to comply',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 4',
                        'liable' => 'Permittee or defaulter',
                        'amount' => 2000000,
                        'action' => 'FRW 2,000,000 and obligation to comply',
                    ],
                    [
                        'kind'   => 'building_category',
                        'scope'  => 'Category 5',
                        'liable' => 'Permittee or defaulter',
                        'amount' => 2500000,
                        'action' => 'FRW 2,500,000 and obligation to comply',
                    ],
                ],
            ],
            [
                'code'     => '19',
                'title'    => 'Obstruction of an inspector on duty',
                'title_rw' => 'Kubangamira umugenzuzi uri mu kazi',
                'sanctions' => [
                    [
                        'kind'   => 'all',
                        'scope'  => 'All categories',
                        'liable' => 'Permittee or defaulter',
                        'amount' => 200000,
                        'action' => 'FRW 200,000 and obligation to comply',
                    ],
                ],
            ],
            [
                'code'     => '20',
                'title'    => 'Failure to display construction-site signage',
                'title_rw' => 'Kudashyiraho icyapa cy’ahakorerwa ubwubatsi',
                'sanctions' => [
                    [
                        'kind'   => 'all',
                        'scope'  => 'All categories',
                        'liable' => 'Permittee or defaulter',
                        'amount' => 50000,
                        'action' => 'FRW 50,000 and obligation to comply',
                    ],
                ],
            ],
            [
                'code'     => '21',
                'title'    => 'Unauthorized construction interfering with public road use or encroaching beyond plot boundary',
                'title_rw' => 'Imirimo itemewe ibangamira ikoreshwa ry’umuhanda cyangwa irenga imbibi z’ikibanza',
                'sanctions' => [
                    [
                        'kind'   => 'road_class',
                        'scope'  => 'Primary distributor road',
                        'liable' => 'Defaulter',
                        'amount' => 200000,
                        'action' => 'FRW 200,000 and immediate stop and reversal of condition',
                    ],
                    [
                        'kind'   => 'road_class',
                        'scope'  => 'Secondary distributor road',
                        'liable' => 'Defaulter',
                        'amount' => 100000,
                        'action' => 'FRW 100,000 and immediate stop and reversal of condition',
                    ],
                    [
                        'kind'   => 'road_class',
                        'scope'  => 'Local distributor road',
                        'liable' => 'Defaulter',
                        'amount' => 50000,
                        'action' => 'FRW 50,000 and immediate stop and reversal of condition',
                    ],
                    [
                        'kind'   => 'road_class',
                        'scope'  => 'Access road',
                        'liable' => 'Defaulter',
                        'amount' => 50000,
                        'action' => 'FRW 50,000 and immediate stop and reversal of condition',
                    ],
                ],
            ],
            [
                'code'     => '22',
                'title'    => 'Prohibited activity in environmentally sensitive areas',
                'title_rw' => 'Igikorwa kibujijwe mu duce twangirika ku buryo bworoshye ku bidukikije',
                'sanctions' => [
                    [
                        'kind'   => 'sensitive_area',
                        'scope'  => 'Flood plains',
                        'liable' => null,
                        'amount' => 100000,
                        'action' => 'FRW 100,000 and immediate stop and reversal of condition',
                    ],
                    [
                        'kind'   => 'sensitive_area',
                        'scope'  => 'Wetlands',
                        'liable' => null,
                        'amount' => 100000,
                        'action' => 'FRW 100,000 and immediate stop and reversal of condition',
                    ],
                    [
                        'kind'   => 'sensitive_area',
                        'scope'  => 'Steep slopes / ridgelines / hilltops',
                        'liable' => null,
                        'amount' => 200000,
                        'action' => 'FRW 200,000 and immediate stop and reversal of condition',
                    ],
                    [
                        'kind'   => 'sensitive_area',
                        'scope'  => 'Natural open space',
                        'liable' => null,
                        'amount' => 50000,
                        'action' => 'FRW 50,000 and immediate stop and reversal of condition',
                    ],
                ],
            ],
        ];
    }
}
