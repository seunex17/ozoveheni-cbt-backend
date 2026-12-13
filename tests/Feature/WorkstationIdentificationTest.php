<?php

use App\Events\ExamHallUpdated;
use App\Models\Attempt;
use App\Models\Course;
use App\Models\Department;
use App\Models\Exam;
use App\Models\ExamHall;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\SingleExam;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

function workstationFixture(): array
{
    $department = Department::create(['uuid' => (string) str()->uuid(), 'name' => 'Community Health']);
    $student = Student::forceCreate(['uuid' => (string) str()->uuid(), 'department_id' => $department->id, 'reg_no' => 'STD/25/003', 'set' => '2025/2026', 'level' => 'nd', 'first_name' => 'Ada', 'middle_name' => '', 'last_name' => 'James', 'gender' => 'Female']);
    $course = Course::create(['uuid' => (string) str()->uuid(), 'code' => 'ANA101', 'name' => 'Anatomy']);
    $exam = Exam::create(['uuid' => (string) str()->uuid(), 'department_id' => $department->id, 'title' => 'First semester', 'set' => $student->set, 'level' => 'nd', 'start_date' => now()->startOfDay(), 'end_date' => now()->addDay()]);
    $paper = SingleExam::create(['uuid' => (string) str()->uuid(), 'exam_id' => $exam->id, 'course_id' => $course->id, 'start' => now()->subHour(), 'end' => now()->addHour(), 'duration' => 40]);
    $question = Question::create(['single_exam_id' => $paper->id, 'question_text' => 'Question', 'marks' => 1]);
    QuestionOption::create(['question_id' => $question->id, 'option_text' => 'Yes', 'is_correct' => true]);
    $device = 'a81cf040-e53c-4a03-97e6-6745c5213096';
    $login = ['reg_no' => $student->reg_no, 'client' => 'flutter', 'login_id' => (string) str()->uuid(), 'device_id' => $device, 'computer_label' => 'ICT-042'];

    return compact('department', 'student', 'course', 'exam', 'paper', 'device', 'login');
}

function workstationLogin($test, array $fixture): array
{
    return $test->postJson('/api/student-login', $fixture['login'])->assertOk()->assertJsonPath('type', 'start')->json();
}

function workstationStart($test, array $fixture, array $login): void
{
    $test->withToken($login['attempt_token'])->getJson('/api/load-questions/'.$fixture['department']->id.'/2025-2026/'.$login['attempt_id'])->assertOk();
}

test('enrollment stores normalized workstation metadata in one attempt and retry preserves credentials and timing', function () {
    $fixture = workstationFixture();
    $fixture['login']['computer_label'] = ' ICT-042 ';
    $fixture['login']['device_id'] = strtoupper($fixture['device']);
    $login = workstationLogin($this, $fixture);
    $attempt = Attempt::findOrFail($login['attempt_id']);
    expect($attempt->device_id)->toBe($fixture['device']);
    expect($attempt->computer_label)->toBe('ICT-042');
    expect($attempt->started_at)->toBeNull();
    workstationStart($this, $fixture, $login);
    $original = $attempt->fresh();
    $this->travel(2)->minutes();
    $fixture['login']['computer_label'] = 'ICT-043';
    $retry = workstationLogin($this, $fixture);
    expect($retry['attempt_id'])->toBe($login['attempt_id']);
    expect($retry['attempt_token'])->toBe($login['attempt_token']);
    expect($original->fresh()->computer_label)->toBe('ICT-043');
    expect($original->fresh()->device_id)->toBe($fixture['device']);
    expect($original->fresh()->started_at->equalTo($original->started_at))->toBeTrue();
    expect($original->fresh()->expires_at->equalTo($original->expires_at))->toBeTrue();
    expect($original->fresh()->question_order)->toBe($original->question_order);
    $this->assertDatabaseCount('attempts', 1);
    expect($retry)->not->toHaveKeys(['device_id', 'computer_label']);
});

test('authorized resume can move an attempt to another workstation and publishes the existing live hall update', function () {
    $fixture = workstationFixture();
    $login = workstationLogin($this, $fixture);
    workstationStart($this, $fixture, $login);
    $before = Attempt::findOrFail($login['attempt_id']);
    Event::fake([ExamHallUpdated::class]);
    $device = (string) str()->uuid();
    $this->withToken($login['attempt_token'])->postJson('/api/resume-exam', ['attempt_id' => $before->id, 'device_id' => $device, 'computer_label' => 'ICT-100'])
        ->assertOk()->assertJsonPath('attempt_id', $before->id)->assertJsonPath('hall_heartbeat_required', false)->assertJsonMissingPath('device_id');
    expect($before->fresh()->device_id)->toBe($device);
    expect($before->fresh()->computer_label)->toBe('ICT-100');
    expect($before->fresh()->expires_at->equalTo($before->expires_at))->toBeTrue();
    Event::assertDispatchedTimes(ExamHallUpdated::class, 1);
    Event::assertDispatched(ExamHallUpdated::class, fn ($event) => $event->operation === 'upsert' && $event->participant['computer_label'] === 'ICT-100' && $event->participant['device_id'] === $device && $event->participant['exam']['course_code'] === 'ANA101');
});

test('missing and invalid attempt tokens cannot modify workstation data or broadcast a change', function (bool $wrongToken) {
    $fixture = workstationFixture();
    $login = workstationLogin($this, $fixture);
    Event::fake([ExamHallUpdated::class]);
    if ($wrongToken) {
        $this->withToken('invalid-token');
    }
    $this->postJson('/api/resume-exam', ['attempt_id' => $login['attempt_id'], 'device_id' => (string) str()->uuid(), 'computer_label' => 'Untrusted'])->assertUnauthorized();
    $attempt = Attempt::findOrFail($login['attempt_id']);
    expect($attempt->device_id)->toBe($fixture['device']);
    expect($attempt->computer_label)->toBe('ICT-042');
    Event::assertNotDispatched(ExamHallUpdated::class);
})->with([false, true]);

test('older clients preserve metadata and a blank label clears only the label', function () {
    $fixture = workstationFixture();
    $login = workstationLogin($this, $fixture);
    $this->postJson('/api/student-login', array_diff_key($fixture['login'], array_flip(['device_id', 'computer_label'])))->assertOk();
    $this->withToken($login['attempt_token'])->postJson('/api/resume-exam', ['attempt_id' => $login['attempt_id']])->assertOk();
    expect(Attempt::sole()->computer_label)->toBe('ICT-042');
    $this->postJson('/api/resume-exam', ['attempt_id' => $login['attempt_id'], 'device_id' => null, 'computer_label' => '   '])->assertOk();
    expect(Attempt::sole()->computer_label)->toBeNull();
    expect(Attempt::sole()->device_id)->toBe($fixture['device']);
});

test('invalid workstation metadata returns validation errors on login and resume without changing the attempt', function (array $invalid, string $field) {
    $fixture = workstationFixture();
    $login = workstationLogin($this, $fixture);
    $this->postJson('/api/student-login', [...$fixture['login'], ...$invalid])->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->withToken($login['attempt_token'])->postJson('/api/resume-exam', ['attempt_id' => $login['attempt_id'], ...$invalid])->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Attempt::sole()->computer_label)->toBe('ICT-042');
    expect(Attempt::sole()->device_id)->toBe($fixture['device']);
    $this->assertDatabaseCount('attempts', 1);
})->with([
    [['device_id' => 'not-a-uuid'], 'device_id'],
    [['computer_label' => str_repeat('x', 41)], 'computer_label'],
    [['computer_label' => ['invalid']], 'computer_label'],
]);

test('one workstation may serve different student attempts and survives a hall sweep', function () {
    $fixture = workstationFixture();
    $first = workstationLogin($this, $fixture);
    $student = Student::forceCreate([...$fixture['student']->getAttributes(), 'id' => 99, 'uuid' => (string) str()->uuid(), 'reg_no' => 'STD/25/004']);
    $second = $this->postJson('/api/student-login', [...$fixture['login'], 'reg_no' => $student->reg_no, 'login_id' => (string) str()->uuid()])->assertOk()->json();
    expect($second['attempt_id'])->not->toBe($first['attempt_id']);
    expect(Attempt::where('device_id', $fixture['device'])->count())->toBe(2);
    $this->actingAs(User::factory()->create(['status' => 'active']))->post('/dashboard/sweep-exam-hall')->assertRedirect();
    $this->assertDatabaseCount('exam_halls', 0);
    expect(Attempt::where('device_id', $fixture['device'])->count())->toBe(2);
    $this->withToken($first['attempt_token'])->postJson('/api/resume-exam', ['attempt_id' => $first['attempt_id']])->assertOk();
    expect(Attempt::findOrFail($first['attempt_id'])->computer_label)->toBe('ICT-042');
});

test('the staff hall snapshot exposes workstation and exam identity without credentials or questions', function () {
    $fixture = workstationFixture();
    workstationLogin($this, $fixture);
    $this->actingAs(User::factory()->create(['status' => 'active']))->getJson('/dashboard/exam-hall/snapshot')->assertOk()
        ->assertJsonPath('participants.0.device_id', $fixture['device'])
        ->assertJsonPath('participants.0.computer_label', 'ICT-042')
        ->assertJsonPath('participants.0.exam.title', 'First semester')
        ->assertJsonPath('participants.0.exam.course_name', 'Anatomy')
        ->assertJsonPath('participants.0.status', 'ongoing')
        ->assertJsonMissingPath('participants.0.access_token_hash')->assertJsonMissingPath('participants.0.questions');
});

test('unchanged login retries do not write or broadcast and older new clients can omit metadata entirely', function () {
    $fixture = workstationFixture();
    $login = workstationLogin($this, $fixture);
    $before = Attempt::sole()->updated_at;
    Event::fake([ExamHallUpdated::class]);
    $this->travel(1)->minutes();
    workstationLogin($this, $fixture);
    expect(Attempt::sole()->updated_at->equalTo($before))->toBeTrue();
    Event::assertNotDispatched(ExamHallUpdated::class);
    Attempt::sole()->delete();
    unset($fixture['login']['device_id'], $fixture['login']['computer_label']);
    workstationLogin($this, $fixture);
    expect(Attempt::sole()->device_id)->toBeNull();
    expect(Attempt::sole()->computer_label)->toBeNull();
});

test('failed admission and failed paper recovery cannot overwrite the current workstation', function () {
    $fixture = workstationFixture();
    $login = workstationLogin($this, $fixture);
    workstationStart($this, $fixture, $login);
    $this->postJson('/api/student-login', [...$fixture['login'], 'login_id' => (string) str()->uuid(), 'computer_label' => 'Rejected'])->assertJsonPath('type', 'error');
    QuestionOption::query()->delete();
    $this->withToken($login['attempt_token'])->postJson('/api/resume-exam', ['attempt_id' => $login['attempt_id'], 'computer_label' => 'Failed resume'])->assertConflict();
    expect(Attempt::sole()->computer_label)->toBe('ICT-042');
});

test('authorized completed resume updates visible workstation details without reopening a swept hall entry', function () {
    $fixture = workstationFixture();
    $login = workstationLogin($this, $fixture);
    workstationStart($this, $fixture, $login);
    $submission = (string) str()->uuid();
    $this->withToken($login['attempt_token'])->postJson('/api/submit-exam', ['attempt_id' => $login['attempt_id'], 'submission_id' => $submission, 'answers' => []])->assertOk();
    Event::fake([ExamHallUpdated::class]);
    $this->postJson('/api/resume-exam', ['attempt_id' => $login['attempt_id'], 'computer_label' => 'ICT-050'])->assertOk()
        ->assertJsonPath('attempt_status', 'completed')->assertJsonPath('receipt.submission_id', $submission);
    Event::assertDispatched(ExamHallUpdated::class, fn ($event) => $event->participant['computer_label'] === 'ICT-050' && $event->participant['status'] === 'submitted');
    ExamHall::query()->delete();
    $this->postJson('/api/resume-exam', ['attempt_id' => $login['attempt_id'], 'computer_label' => 'ICT-051'])->assertOk();
    $this->assertDatabaseCount('exam_halls', 0);
    expect(Attempt::sole()->status)->toBe('completed');
    expect(Attempt::sole()->computer_label)->toBe('ICT-051');
});
