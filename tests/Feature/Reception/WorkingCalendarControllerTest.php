<?php

declare(strict_types=1);

namespace Tests\Feature\Reception;

use App\Domains\Reception\Models\WorkingDayException;
use App\Domains\Reception\Services\WorkingCalendarService;
use App\Domains\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WorkingCalendarControllerTest extends TestCase
{
    use RefreshDatabase;

    private const VIEW = 'Reception.TAT.View Dashboard';

    private const MANAGE = 'Reception.TAT.Manage Working Days';

    protected function setUp(): void
    {
        parent::setUp();
        WorkingDayException::query()->delete(); // holidays added by migration
        $this->withoutVite();
    }

    public function test_the_dashboard_shows_the_calendar(): void
    {
        WorkingDayException::create(['date' => '2026-11-25', 'is_working' => false, 'title' => 'National Day']);

        $this->actingAs($this->userWith(self::VIEW))
            ->get(route('tat.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('TAT/Dashboard', false)
                ->where('calendar.weekdays', [0, 1, 2, 3, 4])
                ->where('calendar.exceptions.0.date', '2026-11-25')
                ->where('calendar.can_manage', false));
    }

    public function test_changing_the_calendar_requires_permission(): void
    {
        $day = WorkingDayException::create(['date' => '2026-11-25', 'is_working' => false, 'title' => 'National Day']);
        $this->actingAs($this->userWith(self::VIEW));

        $this->put(route('tat.workingWeekdays.update'), ['weekdays' => [0]])->assertForbidden();
        $this->post(route('tat.workingDayExceptions.store'), $this->holiday())->assertForbidden();
        $this->delete(route('tat.workingDayExceptions.destroy', $day))->assertForbidden();

        $this->assertModelExists($day);
    }

    public function test_the_working_week_is_saved(): void
    {
        $this->actingAs($this->userWith(self::MANAGE))
            ->put(route('tat.workingWeekdays.update'), ['weekdays' => [0, 1, 2, 3, 4, 6]])
            ->assertSessionHasNoErrors();

        $this->assertSame([0, 1, 2, 3, 4, 6], app(WorkingCalendarService::class)->getCalendar()['weekdays']);
    }

    public function test_at_least_one_working_weekday_is_required(): void
    {
        $this->actingAs($this->userWith(self::MANAGE))
            ->put(route('tat.workingWeekdays.update'), ['weekdays' => []])
            ->assertSessionHasErrors('weekdays');
    }

    public function test_a_range_adds_every_date_and_replaces_existing_ones(): void
    {
        WorkingDayException::create(['date' => '2026-03-20', 'is_working' => true, 'title' => 'Old']);

        $this->actingAs($this->userWith(self::MANAGE))
            ->post(route('tat.workingDayExceptions.store'), $this->holiday())
            ->assertSessionHasNoErrors();

        $this->assertSame(5, WorkingDayException::query()->count());
        $this->assertSame(5, WorkingDayException::query()->where('title', 'Eid')->where('is_working', false)->count());
    }

    public function test_a_single_day_can_be_added_and_removed(): void
    {
        $this->actingAs($this->userWith(self::MANAGE))
            ->post(route('tat.workingDayExceptions.store'), [...$this->holiday(), 'date_to' => null])
            ->assertSessionHasNoErrors();
        $day = WorkingDayException::query()->sole();

        $this->delete(route('tat.workingDayExceptions.destroy', $day))->assertSessionHasNoErrors();

        $this->assertModelMissing($day);
    }

    public function test_bad_ranges_are_rejected(): void
    {
        $this->actingAs($this->userWith(self::MANAGE));

        $this->post(route('tat.workingDayExceptions.store'), [...$this->holiday(), 'date_to' => '2026-03-18'])
            ->assertSessionHasErrors('date_to');
        $this->post(route('tat.workingDayExceptions.store'), [...$this->holiday(), 'date_to' => '2036-03-23'])
            ->assertSessionHasErrors('date_to');

        $this->assertSame(0, WorkingDayException::query()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function holiday(): array
    {
        return ['title' => 'Eid', 'is_working' => '0', 'date_from' => '2026-03-19', 'date_to' => '2026-03-23'];
    }

    private function userWith(string $permission): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));

        return $user;
    }
}
