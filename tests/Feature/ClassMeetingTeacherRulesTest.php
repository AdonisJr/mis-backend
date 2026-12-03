<?php

namespace Tests\Feature;

use App\Http\Requests\StoreSchoolClassRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithClasses;
use Tests\TestCase;

class ClassMeetingTeacherRulesTest extends TestCase
{
    use InteractsWithClasses;
    use RefreshDatabase;

    private const UNKNOWN_TEACHER_ID = 999;

    private const TEACHER_ERROR_KEY = 'meetings.0.teacher_id';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClassFixtures();
    }

    public function test_create_rejects_inactive_override_teacher(): void
    {
        $inactiveTeacher = $this->createTeacher(['is_active' => false]);

        $this->postClass(['meetings' => [$this->buildMeeting(['teacher_id' => $inactiveTeacher->id])]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([self::TEACHER_ERROR_KEY => StoreSchoolClassRequest::TEACHER_NOT_ACTIVE_MESSAGE]);
    }

    public function test_create_rejects_registrar_only_override_teacher(): void
    {
        $registrarOnly = User::factory()->registrar()->create();

        $this->postClass(['meetings' => [$this->buildMeeting(['teacher_id' => $registrarOnly->id])]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([self::TEACHER_ERROR_KEY => StoreSchoolClassRequest::TEACHER_NOT_ACTIVE_MESSAGE]);
    }

    public function test_create_rejects_unknown_override_teacher(): void
    {
        $this->postClass(['meetings' => [$this->buildMeeting(['teacher_id' => self::UNKNOWN_TEACHER_ID])]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([self::TEACHER_ERROR_KEY]);
    }

    #[DataProvider('provideMalformedTeacherIds')]
    public function test_create_rejects_malformed_override_teacher(mixed $malformedTeacherId): void
    {
        $this->postClass(['meetings' => [$this->buildMeeting(['teacher_id' => $malformedTeacherId])]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([self::TEACHER_ERROR_KEY]);
    }

    /** @return array<string, array{mixed}> */
    public static function provideMalformedTeacherIds(): array
    {
        return ['boolean' => [true], 'text' => ['abc']];
    }

    public function test_update_keeps_unchanged_deactivated_override_teacher(): void
    {
        $schoolClass = $this->createClassForFixtures();
        $overrideTeacher = $this->createTeacher();
        $this->addOverrideMeeting($schoolClass, $overrideTeacher);
        $overrideTeacher->update(['is_active' => false]);

        $this->putClass($schoolClass->id, ['teacher_id' => $this->mathTeacher->id, 'meetings' => [$this->buildMeeting(['teacher_id' => $overrideTeacher->id])]])
            ->assertOk()
            ->assertJsonPath('class.meetings.0.teacher_id', $overrideTeacher->id);
    }

    public function test_update_rejects_new_override_to_inactive_teacher(): void
    {
        $schoolClass = $this->createClassForFixtures();
        $inactiveTeacher = $this->createTeacher(['is_active' => false]);

        $this->putClass($schoolClass->id, ['teacher_id' => $this->mathTeacher->id, 'meetings' => [$this->buildMeeting(['teacher_id' => $inactiveTeacher->id])]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([self::TEACHER_ERROR_KEY => StoreSchoolClassRequest::TEACHER_NOT_ACTIVE_MESSAGE]);
    }

    public function test_error_is_keyed_to_the_overriding_row(): void
    {
        $inactiveTeacher = $this->createTeacher(['is_active' => false]);

        $this->postClass(['meetings' => [$this->buildMeeting(), $this->buildMeeting(['day' => 2, 'teacher_id' => $inactiveTeacher->id])]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['meetings.1.teacher_id'])
            ->assertJsonMissingValidationErrors([self::TEACHER_ERROR_KEY]);
    }
}
