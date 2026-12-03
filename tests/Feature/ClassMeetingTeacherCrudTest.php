<?php

namespace Tests\Feature;

use App\Models\ClassMeeting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithClasses;
use Tests\TestCase;

class ClassMeetingTeacherCrudTest extends TestCase
{
    use InteractsWithClasses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClassFixtures();
    }

    public function test_create_stores_each_meeting_teacher(): void
    {
        $overrideTeacher = $this->createTeacher();

        $this->postClass(['meetings' => [$this->buildMeeting(), $this->buildMeeting(['day' => 2, 'teacher_id' => $overrideTeacher->id])]])
            ->assertCreated()
            ->assertJsonPath('class.meetings.0.teacher_id', null)
            ->assertJsonPath('class.meetings.0.teacher', null)
            ->assertJsonPath('class.meetings.1.teacher_id', $overrideTeacher->id)
            ->assertJsonPath('class.meetings.1.teacher', ['id' => $overrideTeacher->id, 'name' => $overrideTeacher->name]);

        $this->assertDatabaseHas('class_meetings', ['day' => 2, 'teacher_id' => $overrideTeacher->id]);
    }

    public function test_override_equal_to_main_teacher_is_stored_as_inherit(): void
    {
        $this->postClass(['meetings' => [$this->buildMeeting(['teacher_id' => (string) $this->mathTeacher->id])]])
            ->assertCreated()
            ->assertJsonPath('class.meetings.0.teacher_id', null);

        $this->assertDatabaseMissing('class_meetings', ['teacher_id' => $this->mathTeacher->id]);
    }

    public function test_show_returns_main_teacher_and_saved_overrides(): void
    {
        $schoolClass = $this->createClassForFixtures();
        $overrideTeacher = $this->createTeacher();
        $this->addOverrideMeeting($schoolClass, $overrideTeacher);

        $response = $this->withToken($this->adminToken)->getJson(self::CLASSES_URL.'/'.$schoolClass->id)
            ->assertOk()
            ->assertJsonPath('class.teacher_id', $this->mathTeacher->id)
            ->assertJsonPath('class.meetings.0.teacher_id', $overrideTeacher->id);

        $this->assertSame(self::CLASS_MEETING_KEYS, array_keys($response->json('class.meetings.0')));
    }

    public function test_update_without_meeting_teacher_clears_the_override(): void
    {
        $schoolClass = $this->createClassForFixtures();
        $overrideTeacher = $this->createTeacher();
        $this->addOverrideMeeting($schoolClass, $overrideTeacher);

        $this->putClass($schoolClass->id, ['teacher_id' => $this->mathTeacher->id, 'meetings' => [$this->buildMeeting()]])
            ->assertOk()
            ->assertJsonPath('class.meetings.0.teacher_id', null);

        $this->assertDatabaseMissing('class_meetings', ['teacher_id' => $overrideTeacher->id]);
    }

    public function test_payload_without_overrides_keeps_the_class_teacher_on_every_meeting(): void
    {
        $this->postClass()
            ->assertCreated()
            ->assertJsonPath('class.teacher_id', $this->mathTeacher->id);

        $this->assertSame(0, ClassMeeting::whereNotNull('teacher_id')->count());
    }
}
