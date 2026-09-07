<?php

namespace Tests\Feature\Agenda;

use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use Carbon\CarbonImmutable;
use Database\Seeders\AgendaSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TenantTestCase;

/**
 * How an appointment got to the status it has.
 *
 * Recorded from a model event rather than from the three places that write the
 * column, because a fourth writer tomorrow cannot forget an event — and a
 * timeline with a gap is worse than no timeline, since a gap reads as "nothing
 * happened".
 */
class AppointmentStatusHistoryTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('history');
        Artisan::call('db:seed', ['--class' => AgendaSeeder::class, '--force' => true]);
    }

    private function make(): Appointment
    {
        return Appointment::create([
            'appointment_type_id' => AppointmentType::where('slug', 'visit')->value('id'),
            'appointment_status_id' => AppointmentStatus::where('slug', 'scheduled')->value('id'),
            'title' => 'A visit',
            'starts_at' => CarbonImmutable::parse('2026-09-10 10:00'),
            'ends_at' => CarbonImmutable::parse('2026-09-10 11:00'),
        ]);
    }

    private function history(string $id): array
    {
        return DB::table('appointment_status_history')
            ->where('appointment_id', $id)->orderBy('created_at')->get()->all();
    }

    public function test_creating_an_appointment_opens_its_timeline(): void
    {
        $appointment = $this->make();

        $rows = $this->history($appointment->id);

        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]->from_label);
        $this->assertSame('Scheduled', $rows[0]->to_label);
    }

    public function test_a_transition_records_both_ends(): void
    {
        $appointment = $this->make();

        $appointment->update([
            'appointment_status_id' => AppointmentStatus::where('slug', 'no_show')->value('id'),
        ]);

        $rows = $this->history($appointment->id);

        $this->assertCount(2, $rows);
        $this->assertSame('Scheduled', $rows[1]->from_label);
        $this->assertSame('No show', $rows[1]->to_label);
    }

    public function test_an_unrelated_edit_writes_no_history(): void
    {
        // Otherwise a timeline fills with rows saying nothing changed, and the
        // one row that matters becomes hard to find.
        $appointment = $this->make();

        $appointment->update(['title' => 'A renamed visit']);

        $this->assertCount(1, $this->history($appointment->id));
    }

    public function test_the_label_is_frozen_at_the_moment_it_happened(): void
    {
        // A tenant renames a status afterwards, and a timeline that silently
        // rewrites its own past to match today's vocabulary answers the wrong
        // question.
        $appointment = $this->make();

        AppointmentStatus::where('slug', 'scheduled')->update(['label' => 'Agendado']);

        $this->assertSame('Scheduled', $this->history($appointment->id)[0]->to_label);
    }

    public function test_a_change_with_nobody_signed_in_records_no_actor(): void
    {
        // A scheduled sweep or an import moves rows too. Recording a false
        // actor is worse than recording none.
        $appointment = $this->make();

        $this->assertNull($this->history($appointment->id)[0]->changed_by_admin_id);
    }
}
