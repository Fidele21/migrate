<?php

namespace Tests\Feature;

use App\Mail\SummaryReportTransmitted;
use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Services\SummaryReport;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The Summary, sent rather than downloaded.
 *
 * Every other act on the executive dashboard answers a reader who asked
 * for it. This one puts a document under the City's name into an office
 * that did not — the City Manager's, with the Vice Mayor and the Director
 * of Inspection copied in — and the figures in it will be quoted at a
 * meeting. Three things follow, and they are what this file pins down.
 *
 *   IT GOES WHERE THE CITY SAID  The roles are config/reports.php's and
 *                                the holders are resolved from accounts,
 *                                so a report follows the office rather
 *                                than a mail address somebody typed into
 *                                a config file two years ago.
 *
 *   IT REFUSES RATHER THAN       Addressed to nobody is not sent, and the
 *   SENDS INTO THE DARK          reader is told which office has no
 *                                address. A mail that silently went
 *                                nowhere is worse than one that failed.
 *
 *   READING IS NOT SENDING       Six offices read these figures on this
 *                                page; two may send them. The gate is
 *                                report.summary.transmit, held by the
 *                                Chief Inspector and the Senior
 *                                Inspector and by nobody the report is
 *                                addressed to — an office does not
 *                                transmit a report to itself. And it is
 *                                a POST carrying the page's token,
 *                                because a link that mails the City
 *                                Manager is a link somebody can be made
 *                                to follow.
 *
 * And one thing more, which is the reason the figures are recounted here
 * rather than posted up from the browser the way the Export beside it
 * does: a report addressed to the City Manager may not carry numbers that
 * arrived from somebody's screen. See App\Services\SummaryReport.
 */
class SummaryReportTransmitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        /* Stated rather than inherited from config/reports.php, so that
           changing who the City addresses the report to does not quietly
           change what these tests are asserting about the machinery. */
        config()->set('reports.summary.to', ['City Manager']);
        config()->set('reports.summary.cc', ['Vice Mayor', 'Director of Inspection']);
        config()->set('reports.summary.zone', 'Africa/Kigali');
    }

    /* ==============================================================
       Fixtures
       ============================================================== */

    private function withRole(string $role, string $email, array $overrides = []): User
    {
        $user = User::factory()->create(array_merge([
            'email'       => $email,
            'is_active'   => true,
            'district_id' => null,
        ], $overrides));

        $user->assignRole($role);

        return $user->fresh();
    }

    /** The office the report is addressed to. */
    private function cityManager(string $email = 'city.manager@kigalicity.gov.rw'): User
    {
        return $this->withRole('City Manager', $email);
    }

    private function viceMayor(string $email = 'vice.mayor@kigalicity.gov.rw'): User
    {
        return $this->withRole('Vice Mayor', $email);
    }

    private function directorOfInspection(string $email = 'director@kigalicity.gov.rw'): User
    {
        return $this->withRole('Director of Inspection', $email, [
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
    }

    /**
     * An office that may press Transmit.
     *
     * The Senior Inspector, and the Chief Inspector where a test wants
     * the other one - the two holding report.summary.transmit. Neither is
     * on the report's own address list, which is the arrangement the
     * City asked for: the Unit sends, the offices above it receive.
     */
    private function seniorInspector(string $email = 'senior@kigalicity.gov.rw'): User
    {
        return $this->withRole('Senior Inspector', $email);
    }

    private function chiefInspector(string $email = 'chief@kigalicity.gov.rw'): User
    {
        return $this->withRole('Chief Inspector', $email);
    }

    /**
     * One inspector, made once and reused.
     *
     * Several visits in a test are several visits by the same officer -
     * which is also true on the ground, and keeps the account's own
     * address unique without inventing one per visit.
     */
    private function inspector(): User
    {
        return $this->inspector ??= $this->withRole(
            'Inspector',
            'inspector@kigalicity.gov.rw',
            ['district_id' => District::where('code', 'GASABO')->value('id')],
        );
    }

    private ?User $inspector = null;

    /** One completed inspection, so the sheet has something in it. */
    private function visit(string $district = 'Gasabo', ?string $on = null): Inspection
    {
        $inspector = $this->inspector();

        $site = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'SITE ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => $district,
            'sector'    => 'Remera',
            'cell'      => 'Rukiri I',
            'latitude'  => -1.9536,
            'longitude' => 30.1044,
        ]);

        return Inspection::create([
            'entity_id'       => $site->id,
            'type_code'       => 'building',
            'stage'           => null,
            'inspection_date' => $on ?: now()->subDays(3)->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => District::where('name', $district)->value('id'),
            'status'          => Inspection::COMPLETED,
            'compliance'      => 72.5,
            'decision'        => [Inspection::DECISION_INCOMPLIANT],
        ]);
    }

    private function transmit(User $as, array $query = [])
    {
        return $this->actingAs($as)
            ->postJson(route('dashboard.transmit', $query));
    }

    /* ==============================================================
       Who it reaches
       ============================================================== */

    public function test_the_summary_reaches_the_city_manager_with_the_two_offices_copied(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->viceMayor();
        $this->directorOfInspection();
        $this->visit();

        $this->transmit($this->seniorInspector())
            ->assertOk()
            ->assertJson(['sent' => true])
            ->assertJsonPath('to', ['city.manager@kigalicity.gov.rw']);

        Mail::assertSent(SummaryReportTransmitted::class, fn ($mail) =>
            $mail->hasTo('city.manager@kigalicity.gov.rw')
            && $mail->hasCc('vice.mayor@kigalicity.gov.rw')
            && $mail->hasCc('director@kigalicity.gov.rw')
            /* And the office that sent it is not on either list: the
               Unit transmits, the offices above it receive. */
            && ! $mail->hasTo('senior@kigalicity.gov.rw')
            && ! $mail->hasCc('senior@kigalicity.gov.rw'));
    }

    /** And it carries the sheet, as a PDF, not merely a link to it. */
    public function test_the_mail_carries_the_sheet_as_a_pdf(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->visit();

        $this->transmit($this->seniorInspector())->assertOk();

        Mail::assertSent(SummaryReportTransmitted::class, function ($mail) {
            /* The bytes themselves, because an attachment that is not a
               PDF is an attachment nobody can open - and TCPDF failing
               quietly would otherwise read as a successful send. */
            $this->assertStringStartsWith('%PDF', $mail->pdf);
            $this->assertStringEndsWith('.pdf', $mail->fileName);

            return true;
        });
    }

    /**
     * Every holder of the role, and only the ones still working here.
     *
     * An officer who has left the City keeps their role rows until
     * somebody tidies them, and the city's inspection figures are not
     * something to post to a former address.
     */
    public function test_a_deactivated_account_is_not_sent_to(): void
    {
        Mail::fake();

        $manager = $this->cityManager();
        $second  = $this->withRole('City Manager', 'second.manager@kigalicity.gov.rw');
        $this->withRole('City Manager', 'left.the.city@kigalicity.gov.rw', ['is_active' => false]);
        $this->visit();

        $this->transmit($this->seniorInspector())->assertOk();

        Mail::assertSent(SummaryReportTransmitted::class, fn ($mail) =>
            $mail->hasTo($manager->email)
            && $mail->hasTo($second->email)
            && ! $mail->hasTo('left.the.city@kigalicity.gov.rw'));
    }

    /**
     * One person is one recipient.
     *
     * A reader on both lists would otherwise get the report twice, under
     * two headings, from one send.
     */
    public function test_somebody_on_both_lists_is_copied_only_once(): void
    {
        Mail::fake();

        $manager = $this->cityManager();
        $manager->assignRole('Vice Mayor');
        $this->visit();

        $this->transmit($this->seniorInspector())
            ->assertOk()
            ->assertJsonPath('to', [$manager->email])
            ->assertJsonPath('cc', []);
    }

    /* ==============================================================
       Refusing rather than sending into the dark
       ============================================================== */

    public function test_it_refuses_where_the_addressed_office_has_nobody(): void
    {
        Mail::fake();

        /* No City Manager account at all - which is the state every
           installation is in until an Administrator appoints one, so it
           is the first thing an office pressing this will meet. */
        $this->visit();

        $this->transmit($this->seniorInspector())
            ->assertStatus(422)
            ->assertJson(['sent' => false])
            ->assertJsonFragment(['reason' => 'No active account holding the City Manager role '
                                            . 'has an email address, and no address was added, '
                                            . 'so there is nobody to send this to.']);

        Mail::assertNothingSent();
    }

    /* ==============================================================
       Who may press it
       ============================================================== */

    /** The two offices the Unit asked for, and they are enough. */
    public function test_the_two_inspector_offices_may_transmit(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->visit();

        foreach ([$this->seniorInspector(), $this->chiefInspector()] as $office) {
            $this->transmit($office)->assertOk()->assertJson(['sent' => true]);
        }

        Mail::assertSentCount(2);
    }

    /**
     * And nobody else, the offices it is addressed to included.
     *
     * Reading these figures and putting them in the City Manager's inbox
     * are different acts. Four of the six offices that open this panel
     * hold no part of the second - and that includes the City Manager
     * and the Vice Mayor, because an office does not transmit a report
     * to itself, and the Director of Inspection, who is copied on it.
     */
    public function test_no_other_office_may_transmit_however_much_it_reads(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->visit();

        foreach ([
            'City Manager'           => $this->withRole('City Manager', 'cm2@kigalicity.gov.rw'),
            'Vice Mayor'             => $this->viceMayor(),
            'Director of Inspection' => $this->directorOfInspection(),
            'Lord Mayor'             => $this->withRole('Lord Mayor', 'lord.mayor@kigalicity.gov.rw'),
            'DEA'                    => $this->withRole('DEA', 'dea@kigalicity.gov.rw'),
            'Inspector'              => $this->inspector(),
        ] as $role => $office) {
            $this->transmit($office)->assertForbidden();
        }

        Mail::assertNothingSent();
    }

    /**
     * And the button is not drawn for them either.
     *
     * A button a reader can see and the action then refuses is a button
     * that reports 403, which tells them nothing about why. The panel
     * and the action read one permission - see
     * DashboardController::TRANSMIT_SUMMARY.
     */
    public function test_the_button_is_drawn_only_for_an_office_that_may_press_it(): void
    {
        $this->visit();

        $senior = $this->actingAs($this->seniorInspector())
            ->get(route('dashboard.list', ['pane' => 'summary-panel']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('class="sum-transmit"', $senior);

        $mayor = $this->actingAs($this->withRole('Lord Mayor', 'lord.mayor@kigalicity.gov.rw'))
            ->get(route('dashboard.list', ['pane' => 'summary-panel']))
            ->assertOk()->getContent();

        $this->assertStringNotContainsString('sum-transmit', $mayor);

        /* The Export is still theirs. Withholding the send is not
           withholding the sheet - they may still take it away. */
        $this->assertStringContainsString('class="lf-export"', $mayor);
    }

    /**
     * The office the report is addressed to can open what it is sent.
     *
     * A role created only to receive a mail would be a role that cannot
     * sign in to anything - and a City Manager handed a PDF of figures
     * with no way to look behind any of them is being asked to take the
     * sheet on trust. So the role reads the executive dashboard the
     * figures are drawn from, and the Summary panel within it.
     */
    public function test_the_city_manager_reads_the_dashboard_the_report_is_drawn_from(): void
    {
        $this->visit();

        $manager = $this->cityManager();

        $this->actingAs($manager)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('id="ops-stats"', false)
            ->assertSee('data-chart="list-summary"', false);

        $this->actingAs($manager)
            ->get(route('dashboard.list', ['pane' => 'summary-panel']))
            ->assertOk()
            ->assertSee('Desk Review');
    }

    /**
     * A link that mails the City Manager is still not a link.
     *
     * The same path answers a GET now - it is what the button opens onto,
     * and it says what a send would do. What it must never do is send,
     * because a GET is a thing a reader can be made to follow and a
     * browser can fetch twice. So the two live at one address and only
     * the POST acts.
     */
    public function test_opening_the_composer_sends_nothing(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->visit();

        $this->actingAs($this->seniorInspector())
            ->getJson(route('dashboard.transmit.preview'))
            ->assertOk()
            ->assertJsonPath('sendable', true);

        Mail::assertNothingSent();
    }

    /* ==============================================================
       What the composer shows before anybody sends
       ============================================================== */

    /**
     * Every named office, resolved to the addresses it actually holds.
     *
     * An office nobody holds comes back empty rather than being left
     * out. That absence is the single most useful thing on the panel -
     * it is the difference between "this reaches the City Manager" and
     * "this reaches nobody" - and before the composer existed it could
     * only be discovered by pressing Send.
     */
    public function test_the_composer_names_each_office_and_what_it_resolves_to(): void
    {
        $this->cityManager();
        $this->directorOfInspection();
        $this->visit();

        $preview = $this->actingAs($this->seniorInspector())
            ->getJson(route('dashboard.transmit.preview'))
            ->assertOk();

        $preview->assertJsonPath('to.0.role', 'City Manager')
                ->assertJsonPath('to.0.addresses.0', 'city.manager@kigalicity.gov.rw')
                ->assertJsonPath('cc.0.role', 'Vice Mayor')
                /* Named, and plainly empty: nobody holds it here. */
                ->assertJsonPath('cc.0.addresses', [])
                ->assertJsonPath('cc.1.role', 'Director of Inspection')
                ->assertJsonPath('cc.1.addresses.0', 'director@kigalicity.gov.rw');
    }

    /** And it says so when there is nobody to send to at all. */
    public function test_the_composer_reports_that_a_send_is_not_possible(): void
    {
        $this->visit();

        $this->actingAs($this->seniorInspector())
            ->getJson(route('dashboard.transmit.preview'))
            ->assertOk()
            ->assertJsonPath('sendable', false)
            ->assertJsonPath('to.0.addresses', []);
    }

    /** The scope it would cover, and the link the mail will carry. */
    public function test_the_composer_states_the_scope_and_the_link(): void
    {
        $this->cityManager();
        $this->visit('Gasabo');

        $preview = $this->actingAs($this->seniorInspector())
            ->getJson(route('dashboard.transmit.preview', ['district' => 'Gasabo']))
            ->assertOk()->json();

        $this->assertStringContainsString('Gasabo', $preview['scope']);
        $this->assertStringContainsString('open=summary', $preview['summaryUrl']);
        $this->assertStringContainsString('district=Gasabo', $preview['summaryUrl']);
    }

    /** Nobody without the permission may even look. */
    public function test_the_composer_is_refused_to_an_office_that_may_not_send(): void
    {
        $this->actingAs($this->viceMayor())
            ->getJson(route('dashboard.transmit.preview'))
            ->assertForbidden();
    }

    /* ==============================================================
       Addresses the sender adds
       ============================================================== */

    /**
     * Added, never instead of.
     *
     * The offices the City named are written to whatever anybody types,
     * which is the one property that keeps this a composer rather than a
     * way to redirect an official report.
     */
    public function test_an_added_address_rides_along_with_the_named_offices(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->visit();

        $this->actingAs($this->seniorInspector())
            ->postJson(route('dashboard.transmit'), [
                'extra_to' => ['consultant@example.com'],
                'extra_cc' => ['committee@example.com'],
            ])
            ->assertOk()
            ->assertJsonPath('sent', true);

        Mail::assertSent(SummaryReportTransmitted::class, fn ($mail) =>
            $mail->hasTo('city.manager@kigalicity.gov.rw')
            && $mail->hasTo('consultant@example.com')
            && $mail->hasCc('committee@example.com'));
    }

    /**
     * And an address is enough on its own.
     *
     * The refusal is about having nobody to send to, not about the
     * office seat being filled - an officer who types an address has
     * said where it goes.
     */
    public function test_an_added_address_is_enough_where_no_office_is_filled(): void
    {
        Mail::fake();

        $this->visit();

        $this->actingAs($this->seniorInspector())
            ->postJson(route('dashboard.transmit'), [
                'extra_to' => ['acting.manager@kigalicity.gov.rw'],
            ])
            ->assertOk()
            ->assertJsonPath('to', ['acting.manager@kigalicity.gov.rw']);

        Mail::assertSent(SummaryReportTransmitted::class, fn ($mail) =>
            $mail->hasTo('acting.manager@kigalicity.gov.rw'));
    }

    /** What is not an address does not reach a mail server. */
    public function test_a_line_that_is_not_an_address_is_refused(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->visit();

        $this->actingAs($this->seniorInspector())
            ->postJson(route('dashboard.transmit'), ['extra_to' => ['not an address']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('extra_to.0');

        Mail::assertNothingSent();
    }

    /**
     * The scope's own dates and the recipient lists do not collide.
     *
     * The scope travels in the query string and its end date is called
     * 'to'; the recipients are posted in the body. Both were read as one
     * merged set by the validator, so a send narrowed to a date range
     * arrived with 'to' holding a date where an array was expected and
     * was refused outright. Hence extra_to and extra_cc. Asserted here
     * because the two names are far apart in the code and nothing else
     * would catch them drifting back together.
     */
    public function test_a_dated_scope_and_an_added_address_travel_together(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->visit('Gasabo');

        $this->actingAs($this->seniorInspector())
            ->postJson(route('dashboard.transmit', [
                'district' => 'Gasabo',
                'period'   => 'custom',
                'from'     => now()->subDays(7)->toDateString(),
                'to'       => now()->toDateString(),
            ]), ['extra_to' => ['consultant@example.com']])
            ->assertOk()
            ->assertJsonPath('sent', true);

        Mail::assertSent(SummaryReportTransmitted::class, fn ($mail) =>
            $mail->hasTo('consultant@example.com')
            && str_contains($mail->scopeLine, 'Gasabo'));
    }

    /* ==============================================================
       The link back to the figures
       ============================================================== */

    /**
     * The mail carries a way back to the live Summary.
     *
     * An attachment says what the week came to; this lets the reader open
     * any figure in it and see the inspections behind it. That is the
     * difference between a report somebody can act on and a number they
     * have to take on trust.
     */
    public function test_the_mail_links_back_to_the_summary_under_the_same_scope(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->visit('Gasabo');

        $this->actingAs($this->seniorInspector())
            ->postJson(route('dashboard.transmit', ['district' => 'Gasabo']))
            ->assertOk();

        Mail::assertSent(SummaryReportTransmitted::class, function ($mail) {
            /* Absolute, because it is read in a mail client. */
            $this->assertStringStartsWith('http', $mail->summaryUrl);

            /* The panel opens on arrival, under the scope that was sent. */
            $this->assertStringContainsString('open=summary', $mail->summaryUrl);
            $this->assertStringContainsString('district=Gasabo', $mail->summaryUrl);

            return true;
        });
    }

    /** And the page knows how to act on it. */
    public function test_the_dashboard_opens_the_summary_from_the_address(): void
    {
        $this->visit();

        $html = $this->actingAs($this->seniorInspector())
            ->get(route('dashboard'))
            ->assertOk()->getContent();

        /* The mapping the script reads, and the panel it names. */
        $this->assertStringContainsString("{ summary: 'list-summary' }", $html);
        $this->assertStringContainsString("get('open')", $html);
    }

    /* ==============================================================
       What it covers
       ============================================================== */

    /**
     * The report covers the scope the reader had narrowed the Summary
     * to, which is why the button sits inside that filter row.
     */
    public function test_the_report_covers_the_scope_the_reader_had_narrowed_to(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->visit('Gasabo');
        $this->visit('Kicukiro');

        $this->transmit($this->seniorInspector(), [
            'district' => 'Gasabo',
            'period'   => 'custom',
            'from'     => now()->subDays(7)->toDateString(),
            'to'       => now()->toDateString(),
        ])->assertOk();

        Mail::assertSent(SummaryReportTransmitted::class, function ($mail) {
            $this->assertStringContainsString('Gasabo', $mail->scopeLine);

            /* The Occupied Building table counts the one Gasabo visit
               and not the Kicukiro one - the scope reached the figures
               and not merely the heading. */
            $building = collect($mail->tables)->firstWhere('label', 'Occupied Building');

            $this->assertSame(1, $building['total']);

            return true;
        });
    }

    /** And it says who sent it, which the weekly send cannot. */
    public function test_the_mail_names_whoever_pressed_the_button(): void
    {
        Mail::fake();

        $this->cityManager();
        $senior = $this->seniorInspector();
        $this->visit();

        $this->transmit($senior)->assertOk();

        Mail::assertSent(SummaryReportTransmitted::class,
            fn ($mail) => $mail->sentBy === $senior->name);
    }

    /* ==============================================================
       The weekly send
       ============================================================== */

    /**
     * Monday to Sunday on Kigali's clock, not the application's.
     *
     * The platform reckons in UTC. A week taken off that clock at eight
     * on a Kigali Monday morning is still reckoned from Sunday evening,
     * and the window handed to the City Manager would end two hours
     * before the week did.
     */
    public function test_the_week_is_the_one_that_has_just_closed(): void
    {
        $week = SummaryReport::lastWeek(
            Carbon::parse('2026-12-14 06:30:00', 'UTC')   // Monday, 08:30 in Kigali
        );

        $this->assertSame('2026-12-07', $week['from']);   // the Monday before
        $this->assertSame('2026-12-13', $week['to']);     // and its Sunday
        $this->assertSame('7 Dec 2026 to 13 Dec 2026', $week['label']);
    }

    public function test_the_weekly_command_sends_the_week_that_has_closed(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->viceMayor();
        $this->directorOfInspection();

        $week = SummaryReport::lastWeek();

        /* One inside the window and one outside it, so the command is
           shown to be reading the week rather than everything. */
        $this->visit('Gasabo', $week['from']);
        $this->visit('Gasabo', Carbon::parse($week['from'])->subMonth()->toDateString());

        $this->artisan('reports:weekly-summary')
            ->expectsOutputToContain('city.manager@kigalicity.gov.rw')
            ->assertSuccessful();

        Mail::assertSent(SummaryReportTransmitted::class, function ($mail) use ($week) {
            $this->assertSame($week['label'], $mail->periodLabel);
            $this->assertNull($mail->sentBy);

            $building = collect($mail->tables)->firstWhere('label', 'Occupied Building');

            $this->assertSame(1, $building['total']);

            return true;
        });
    }

    /** A dry run names the offices and sends nothing. */
    public function test_a_dry_run_names_the_recipients_without_sending(): void
    {
        Mail::fake();

        $this->cityManager();
        $this->viceMayor();
        $this->directorOfInspection();

        /* One expectation per printed line, and no more. Mockery hands
           each write to the first expectation that matches it, so two
           substrings of the one Cc line cannot both be satisfied - the
           second would report as missing output that is plainly there.
           Whether the copy list itself is right is asserted where it is
           actually built, against the mail. */
        $this->artisan('reports:weekly-summary --dry')
            ->expectsOutputToContain('city.manager@kigalicity.gov.rw')   // the To line
            ->expectsOutputToContain('vice.mayor@kigalicity.gov.rw')     // the Cc line
            ->assertSuccessful();

        Mail::assertNothingSent();

        /* And the Director is on that Cc line, asked of the service the
           command prints from rather than of the printed line. */
        $this->assertContains(
            'director@kigalicity.gov.rw',
            app(SummaryReport::class)
                ->holders((array) config('reports.summary.cc'))
                ->pluck('email')->all()
        );
    }

    /** And it fails rather than reporting success when nobody holds the role. */
    public function test_the_weekly_command_fails_where_there_is_nobody_to_send_to(): void
    {
        Mail::fake();

        $this->artisan('reports:weekly-summary')->assertFailed();

        Mail::assertNothingSent();
    }

    /* ==============================================================
       The button itself
       ============================================================== */

    /** It posts where the action listens, and sits beside the Export. */
    public function test_the_panel_points_the_button_at_the_transmit_route(): void
    {
        $this->visit();

        $html = $this->actingAs($this->seniorInspector())
            ->get(route('dashboard.list', ['pane' => 'summary-panel']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('class="sum-transmit"', $html);
        $this->assertStringContainsString(route('dashboard.transmit'), $html);
        $this->assertStringContainsString(route('dashboard.transmit.preview'), $html);
        $this->assertStringContainsString(route('dashboard.transmit.schedule'), $html);

        /* Beside the Export and not instead of it: the two are
           different acts and an office that may send still needs the
           copy it takes to the meeting. */
        $this->assertStringContainsString('class="lf-export"', $html);
    }

    /**
     * The composer's inputs sit outside the filter form.
     *
     * Not a layout preference. That form's own script reads every element
     * in it to build the scope it re-fetches under - see scopeFrom() in
     * the page's script - so an email box nested inside it would travel
     * as a filter, and an officer adding a recipient would silently
     * narrow the Summary they were about to send.
     */
    public function test_the_composer_is_not_inside_the_filter_form(): void
    {
        $this->visit();

        $html = $this->actingAs($this->seniorInspector())
            ->get(route('dashboard.list', ['pane' => 'summary-panel']))
            ->assertOk()->getContent();

        $form = substr($html, strpos($html, '<form class="sum-filters'));
        $form = substr($form, 0, strpos($form, '</form>'));

        $this->assertStringContainsString('class="sum-transmit"', $form,
            'the button belongs in the row');
        $this->assertStringNotContainsString('tx-panel', $form,
            'the composer must not be inside the filter form');
        $this->assertStringNotContainsString('tx-add-to', $form,
            'an email box inside the filter form would travel as a scope filter');
    }

    /* ==============================================================
       The automatic sends
       ============================================================== */

    /**
     * Neither of them runs until somebody says so.
     *
     * The one default on this feature that is not merely a sensible
     * value. A platform that begins posting documents to the City
     * Manager in the week it is commissioned is posting them because
     * nobody decided not to - so both switches start off, and the chip
     * in the filter row says as much without the composer being opened.
     */
    public function test_both_automatic_sends_start_switched_off(): void
    {
        $schedules = ReportSchedule::both();

        $this->assertFalse($schedules['weekly']->enabled);
        $this->assertFalse($schedules['monthly']->enabled);

        /* And on the defaults the Unit asked for. */
        $this->assertSame('Friday', $schedules['weekly']->dayName());
        $this->assertSame('18:00', $schedules['weekly']->timeOfDay());
        $this->assertSame('18:00', $schedules['monthly']->timeOfDay());
        $this->assertTrue($schedules['monthly']->isMonthly());
    }

    /** Off, on, moved - and recorded against whoever moved it. */
    public function test_the_automatic_send_can_be_turned_off_and_moved(): void
    {
        $senior = $this->seniorInspector();

        $this->actingAs($senior)
            ->postJson(route('dashboard.transmit.schedule'), [
                'weekly'   => ['enabled' => false, 'day_of_week' => 4, 'time_of_day' => '17:30'],
                'monthly'  => ['enabled' => false, 'time_of_day' => '18:00'],
                'extra_cc' => ['committee@example.com'],
            ])
            ->assertOk()
            ->assertJsonPath('saved', true)
            ->assertJsonPath('schedules.weekly.enabled', false)
            ->assertJsonPath('schedules.weekly.day_name', 'Thursday')
            ->assertJsonPath('schedules.weekly.time_of_day', '17:30')
            /* No next date while it is off: printing one would be a
               promise the platform is not making. */
            ->assertJsonPath('schedules.weekly.next', null);

        $schedule = ReportSchedule::for();

        $this->assertFalse($schedule->enabled);
        $this->assertSame(4, $schedule->day_of_week);
        $this->assertSame('17:30', $schedule->timeOfDay());
        $this->assertSame(['committee@example.com'], $schedule->extraCc());
        $this->assertSame($senior->id, $schedule->updated_by);

        /* And the cron the scheduler registers follows it. */
        $this->assertSame('30 17 * * 4', $schedule->cronExpression());
    }

    /** Turned back on, it says when it will next go. */
    public function test_an_enabled_schedule_states_when_it_is_next_due(): void
    {
        $this->actingAs($this->seniorInspector())
            ->postJson(route('dashboard.transmit.schedule'), [
                'weekly'  => ['enabled' => true, 'day_of_week' => 1, 'time_of_day' => '08:00'],
                'monthly' => ['enabled' => false, 'time_of_day' => '18:00'],
            ])
            ->assertOk()
            ->assertJsonPath('schedules.weekly.enabled', true)
            ->assertJsonPath('schedules.weekly.zone', 'Africa/Kigali')
            ->assertJsonPath('schedules.weekly.when', 'every Monday at 08:00');

        $next = ReportSchedule::for()->nextRunAt();

        $this->assertSame(1, $next->dayOfWeek, 'the next run falls on the chosen day');
        $this->assertSame('08:00', $next->format('H:i'));
        $this->assertTrue($next->isFuture());
    }

    /**
     * The month's send, switched on, falls on the last day of the month.
     *
     * Whichever month that is. The day is worked out rather than stored,
     * because a stored 31 would not fire at all in the four months that
     * end on the 30th - nor in February, ever.
     */
    public function test_the_monthly_send_falls_on_the_last_day_of_the_month(): void
    {
        $this->actingAs($this->seniorInspector())
            ->postJson(route('dashboard.transmit.schedule'), [
                'weekly'  => ['enabled' => false, 'day_of_week' => 5, 'time_of_day' => '18:00'],
                'monthly' => ['enabled' => true,  'time_of_day' => '18:00'],
            ])
            ->assertOk()
            ->assertJsonPath('schedules.monthly.enabled', true)
            ->assertJsonPath('schedules.monthly.when', 'the last day of each month at 18:00');

        $monthly = ReportSchedule::monthly();

        /* February from the inside: the 28th, and not a 31 that would
           never come round. The expression is built from the month the
           scheduler is in when it reads it - routes/console.php is
           evaluated afresh every minute - so the clock is held still to
           ask which month that is. */
        $this->travelTo(Carbon::parse('2026-02-10 09:00:00', 'Africa/Kigali'));

        $this->assertSame(
            '0 18 28 * *',
            $monthly->cronExpression(),
            'the cron names February\'s own last day'
        );

        $this->travelBack();

        $next = $monthly->nextRunAt(Carbon::parse('2026-02-10 09:00:00', 'Africa/Kigali'));

        $this->assertSame('2026-02-28 18:00', $next->format('Y-m-d H:i'));

        /* And on the last day itself, before the hour, it is today
           rather than a month away. */
        $this->assertSame(
            '2026-02-28 18:00',
            $monthly->nextRunAt(Carbon::parse('2026-02-28 09:00:00', 'Africa/Kigali'))->format('Y-m-d H:i'),
        );

        /* After it, next month's own last day - counted from the first
           of the month, because 31 January plus a month is a date
           February does not have. */
        $this->assertSame(
            '2026-03-31 18:00',
            $monthly->nextRunAt(Carbon::parse('2026-02-28 19:00:00', 'Africa/Kigali'))->format('Y-m-d H:i'),
        );
    }

    /** One decision, so one request: a save that names only half is refused. */
    public function test_an_impossible_schedule_is_refused(): void
    {
        $senior = $this->seniorInspector();

        $month = ['enabled' => false, 'time_of_day' => '18:00'];

        foreach ([
            ['weekly' => ['enabled' => true, 'day_of_week' => 9, 'time_of_day' => '08:00'], 'monthly' => $month],
            ['weekly' => ['enabled' => true, 'day_of_week' => 1, 'time_of_day' => 'later'], 'monthly' => $month],
            ['weekly' => ['enabled' => true, 'day_of_week' => 1, 'time_of_day' => '25:00'], 'monthly' => $month],
            /* The month's own hour, and then the month left out
               altogether - half a decision does not land. */
            ['weekly' => ['enabled' => true, 'day_of_week' => 1, 'time_of_day' => '08:00'],
             'monthly' => ['enabled' => true, 'time_of_day' => '25:00']],
            ['weekly' => ['enabled' => true, 'day_of_week' => 1, 'time_of_day' => '08:00']],
        ] as $posted) {
            $this->actingAs($senior)
                ->postJson(route('dashboard.transmit.schedule'), $posted)
                ->assertStatus(422);
        }
    }

    /** And an office that may not send may not move the schedule either. */
    public function test_an_office_that_may_not_send_may_not_change_the_schedule(): void
    {
        ReportSchedule::for()->update(['enabled' => true]);

        $this->actingAs($this->viceMayor())
            ->postJson(route('dashboard.transmit.schedule'), [
                'weekly'  => ['enabled' => false, 'day_of_week' => 1, 'time_of_day' => '08:00'],
                'monthly' => ['enabled' => false, 'time_of_day' => '18:00'],
            ])
            ->assertForbidden();

        $this->assertTrue(ReportSchedule::for()->enabled, 'the schedule is untouched');
    }

    /**
     * Whether anything sends itself is legible without opening anything.
     *
     * The state used to live inside the composer, which put the answer to
     * "is this going out on its own?" behind a button whose other
     * meaning is "send a report to the City Manager". The chip in the
     * filter row answers it in the row.
     */
    public function test_the_filter_row_says_whether_the_summary_sends_itself(): void
    {
        $this->visit();
        $senior = $this->seniorInspector();

        $off = $this->actingAs($senior)
            ->get(route('dashboard.list', ['pane' => 'summary-panel']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('Auto off', $off);
        $this->assertStringContainsString('not sent automatically', $off);

        ReportSchedule::for()->update(['enabled' => true, 'day_of_week' => 5, 'time_of_day' => '18:00']);

        $on = $this->actingAs($senior)
            ->get(route('dashboard.list', ['pane' => 'summary-panel']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('Auto · Fri 18:00', $on);
        $this->assertStringContainsString('every Friday at 18:00', $on);
    }

    /**
     * The composer starts closed.
     *
     * It is a panel the Transmit button opens, and for a while it was
     * neither: `hidden` is display:none in the browser's own stylesheet
     * and .tx-panel sets display:flex in the page's, which wins - so it
     * was drawn open over the figures with an × that set an attribute
     * nothing was reading. The attribute is checked here and the rule
     * that makes it mean something is checked with it.
     */
    public function test_the_composer_starts_closed_and_can_be_closed(): void
    {
        $this->visit();
        $senior = $this->seniorInspector();

        $html = $this->actingAs($senior)
            ->get(route('dashboard.list', ['pane' => 'summary-panel']))
            ->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/<div class="tx-panel"\s+hidden/',
            $html,
            'the composer is drawn closed'
        );

        $page = $this->actingAs($senior)
            ->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('.tx-panel[hidden]{display:none}', $page,
            'without this rule the hidden attribute is overruled by display:flex');
    }

    /**
     * A send is noted against the schedule.
     *
     * So the composer can say whether this week's has already gone before
     * somebody sends a second copy of it.
     */
    public function test_a_send_is_recorded_against_the_schedule(): void
    {
        Mail::fake();

        $this->cityManager();
        $senior = $this->seniorInspector();
        $this->visit();

        $this->assertNull(ReportSchedule::for()->last_sent_at);

        $this->transmit($senior)->assertOk();

        $schedule = ReportSchedule::for()->fresh();

        $this->assertNotNull($schedule->last_sent_at);
        $this->assertSame($senior->id, $schedule->last_sent_by);
        $this->assertSame(['city.manager@kigalicity.gov.rw'], $schedule->last_sent_to);

        /* Recording a send is not editing the schedule: updated_by still
           answers "who last changed this", and nobody has. */
        $this->assertNull($schedule->updated_by);
    }

    /**
     * The weekly command carries the schedule's own extra addresses.
     *
     * An address added for the automatic send has to actually be used by
     * it, or the box is a box that does nothing.
     */
    public function test_the_weekly_send_carries_the_addresses_saved_on_the_schedule(): void
    {
        Mail::fake();

        $this->cityManager();

        ReportSchedule::for()->update([
            'extra_to' => ['standing.invitee@example.com'],
            'extra_cc' => ['committee@example.com'],
        ]);

        $this->visit('Gasabo', SummaryReport::lastWeek()['from']);

        $this->artisan('reports:weekly-summary')->assertSuccessful();

        Mail::assertSent(SummaryReportTransmitted::class, fn ($mail) =>
            $mail->hasTo('city.manager@kigalicity.gov.rw')
            && $mail->hasTo('standing.invitee@example.com')
            && $mail->hasCc('committee@example.com'));
    }
}
