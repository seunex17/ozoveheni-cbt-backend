<?php

use App\Models\Course;
use App\Models\Department;
use App\Models\Exam;
use App\Models\Report;
use App\Models\SingleExam;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('bulk slips keep student scores separate and use shared queries for the batch', function () {
    ['exam' => $exam, 'student' => $student] = resultSlipFixture(12);
    $other = Student::forceCreate([...$student->getAttributes(), 'id' => null, 'uuid' => (string) str()->uuid(), 'reg_no' => 'OCHST/ND/25/0148']);
    foreach ($student->reports()->get() as $report) {
        Report::create(['student_id' => $other->id, 'exam_id' => $exam->id, 'course_id' => $report->course_id, 'exam' => 0]);
    }
    $service = app(\App\Services\StudentResultSlipData::class);
    \Illuminate\Support\Facades\DB::enableQueryLog();
    $service->prepare($exam, collect([$student]));
    $singleQueries = count(\Illuminate\Support\Facades\DB::getQueryLog());
    \Illuminate\Support\Facades\DB::flushQueryLog();
    $slips = $service->prepare($exam, collect([$student, $other]));
    expect(count(\Illuminate\Support\Facades\DB::getQueryLog()))->toBe($singleQueries);
    \Illuminate\Support\Facades\DB::disableQueryLog();
    $firstPaper = $exam->singleExams()->first()->id;
    expect($slips[0]['rows'][$firstPaper])->toBe(['exam' => 48, 'total' => 79, 'grade' => 'A']);
    expect($slips[1]['rows'][$firstPaper])->toBe(['exam' => 0, 'total' => 0, 'grade' => 'F']);
    expect($slips[1]['cgpa'])->toBe(0.0);
    expect($slips[1]['remark'])->toBe('FAIL');
    expect($slips[0]['scoreRanges'])->toBe($slips[1]['scoreRanges']);
    $html = view('student-result-slip', compact('slips'))->render();
    expect(substr_count($html, '<main class="page '))->toBe(2);
    if ($previewPath = getenv('RESULT_SLIP_PREVIEW_DIR')) {
        file_put_contents($previewPath.'/student-result-slips-bulk.html', $html);
        file_put_contents($previewPath.'/student-result-slips-local.html', view('student-result-slip', [
            'slips' => $slips, 'embedImages' => false,
        ])->render());
    }
});

test('bulk slip local image paths encode spaces and special characters', function () {
    $fixture = resultSlipFixture(0);
    Storage::fake('public');
    $path = "students/Ada's passport #1.png";
    Storage::disk('public')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWQAAAABJRU5ErkJggg=='));
    $fixture['student']->photo = $path;
    $html = view('student-result-slip', [...$fixture, 'embedImages' => false])->render();
    expect($html)->toContain('file://', 'Ada%27s%20passport%20%231.png', 'alt="Student passport"')->not->toContain('base64,', 'NO PASSPORT');
});

function resultSlipFixture(int $count = 8): array
{
    $department = Department::create(['uuid' => (string) str()->uuid(), 'name' => 'Community Health']);
    $student = Student::forceCreate(['uuid' => (string) str()->uuid(), 'department_id' => $department->id, 'reg_no' => 'OCHST/ND/25/0147', 'first_name' => 'Amina', 'middle_name' => 'Grace', 'last_name' => 'Adebayo', 'set' => '2025/2026', 'level' => 'nd2', 'gender' => 'F']);
    $exam = Exam::create(['uuid' => (string) str()->uuid(), 'department_id' => $department->id, 'title' => 'First Semester Examination', 'subtitle' => '2026/2027', 'set' => $student->set, 'level' => 'nd1', 'start_date' => '2026-11-10', 'end_date' => '2026-11-20']);
    $rows = [
        ['ANA101', 'Human Anatomy', 16, 15, 48, 3], ['PHY101', 'Human Physiology', 14, 14, 39, 3],
        ['CHT101', 'Introduction to Community Health', 17, 16, 44, 2], ['MCB101', 'General Microbiology', 12, 14, 36, 2],
        ['NUT101', 'Nutrition and Dietetics', 15, 17, 40, 2], ['FAD101', 'First Aid and Emergency Care', 16, 15, 36, 2],
        ['PSY101', 'Introduction to Psychology', 12, 14, 37, 2], ['COM101', 'Communication Skills', 17, 16, 44, 2],
    ];
    for ($i = 0; $i < $count; $i++) {
        [$code, $name, $first, $second, $score, $units] = $rows[$i % 8];
        if ($i >= 8) {
            $code = 'EXT'.$i;
            $name = 'Extended Course '.$i.' in Community Health Administration and Practical Clinical Communication';
        }
        $course = Course::create(['uuid' => (string) str()->uuid(), 'code' => $code, 'name' => $name, 'unit' => $units]);
        SingleExam::create(['uuid' => (string) str()->uuid(), 'exam_id' => $exam->id, 'course_id' => $course->id, 'start' => '2026-11-10 08:00:00', 'end' => '2026-11-10 12:00:00', 'duration' => 40]);
        Report::create(['exam_id' => $exam->id, 'course_id' => $course->id, 'student_id' => $student->id, 'first_ca' => $first, 'second_ca' => $second, 'exam' => $score]);
    }
    $exam->load('department');
    $singleExams = $exam->singleExams()->with('course')->get();

    return compact('exam', 'student', 'singleExams');
}

test('approved result slip uses live identity scores and existing grade calculations', function () {
    $fixture = resultSlipFixture();
    $html = view('student-result-slip', $fixture)->render();
    expect($html)->toContain('Adebayo Grace Amina', 'OCHST/ND/25/0147', 'Community Health', 'ND1', '2026/2027', '3.64', 'DISTINCTION');
    expect($html)->toContain('Human Anatomy', 'ANA101', '<td class="num total">79</td>', '>A</td>');
    expect($html)->not->toContain('DESIGN PROPOSAL', 'SAMPLE ONLY', 'Demonstration student', 'tailwind.js', 'daisy.css');
    expect($html)->toContain('NO PASSPORT', 'data:image/jpeg;base64,', 'Official stamp');
    if ($previewPath = getenv('RESULT_SLIP_PREVIEW_DIR')) {
        file_put_contents($previewPath.'/student-result-slip-live.html', $html);
    }
});

test('result slip embeds available student passports and falls back for missing files', function () {
    $fixture = resultSlipFixture(0);
    Storage::fake('public');
    Storage::disk('public')->put('students/passport.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWQAAAABJRU5ErkJggg=='));
    $fixture['student']->photo = 'students/passport.png';
    $html = view('student-result-slip', $fixture)->render();
    expect($html)->toContain('data:image/png;base64,', 'alt="Student passport"')->not->toContain('NO PASSPORT');
    $fixture['student']->photo = 'students/missing.jpg';
    expect(view('student-result-slip', $fixture)->render())->toContain('NO PASSPORT');
});

test('result slip classifies a zero CGPA as fail while preserving zero scores', function () {
    $fixture = resultSlipFixture(1);
    Report::query()->update(['first_ca' => 0, 'second_ca' => 0, 'exam' => 0]);
    $html = view('student-result-slip', $fixture)->render();
    expect($html)->toContain('FAIL', '0.00', '<td class="num total">0</td>', '>F</td>')->not->toContain('No outstanding courses');
});

test('result slip supports empty papers and escapes student and course text', function () {
    $fixture = resultSlipFixture(0);
    $fixture['student']->first_name = '<script>alert(1)</script>';
    $html = view('student-result-slip', $fixture)->render();
    expect($html)->toContain('No course papers are available', '0.00', '&lt;script&gt;alert(1)&lt;/script&gt;')->not->toContain('<script>');
});

test('result slip includes every paper for long course lists', function () {
    $fixture = resultSlipFixture(32);
    $html = view('student-result-slip', $fixture)->render();
    expect($html)->toContain('EXT31', 'Extended Course 31')->not->toContain('Page 1 of 1');
    expect(substr_count($html, '<td class="code">'))->toBe(32);
    if ($previewPath = getenv('RESULT_SLIP_PREVIEW_DIR')) {
        file_put_contents($previewPath.'/student-result-slip-long.html', $html);
    }
});

test('result slip retains all courses and scores in compact single-sheet layouts', function (int $count) {
    $fixture = resultSlipFixture($count);
    $html = view('student-result-slip', $fixture)->render();
    expect(substr_count($html, '<td class="code">'))->toBe($count);
    expect($html)->toContain('EXT'.($count - 1), 'CGPA', 'DISTINCTION', 'Academic Division');
    if ($previewPath = getenv('RESULT_SLIP_PREVIEW_DIR')) {
        file_put_contents($previewPath.'/student-result-slip-'.$count.'.html', $html);
    }
})->with([12, 16, 20]);

test('result slip combines the database programme name with the calculated student year', function (string $set, string $expected) {
    $this->travelTo(now()->setDate(2026, 12, 13));
    $fixture = resultSlipFixture(0);
    \App\Models\Level::create(['code' => 'community-health', 'name' => 'CHEW']);
    $fixture['exam']->update(['level' => 'community-health']);
    $fixture['student']->update(['level' => 'community-health', 'set' => $set]);
    $html = view('student-result-slip', $fixture)->render();
    expect($html)->toContain($expected);
    expect($fixture['exam']->fresh()->level)->toBe('community-health');
    expect($fixture['student']->fresh()->level)->toBe('community-health');
})->with([
    ['2026/2027', 'CHEW 100'],
    ['2025/2026', 'CHEW 200'],
    ['2024/2025', 'CHEW 300'],
]);

test('result slip advances the displayed year automatically when the current year changes', function () {
    $fixture = resultSlipFixture(0);
    \App\Models\Level::create(['code' => 'chew', 'name' => 'CHEW']);
    $fixture['exam']->update(['level' => 'chew']);
    $fixture['student']->update(['set' => '2026/2027']);
    $this->travelTo(now()->setDate(2026, 12, 31));
    expect(view('student-result-slip', $fixture)->render())->toContain('CHEW 100');
    $this->travelTo(now()->setDate(2027, 1, 1));
    expect(view('student-result-slip', $fixture)->render())->toContain('CHEW 200');
});

test('result slip handles unavailable or future admission sets without breaking PDF rendering', function (string $set, string $expected) {
    $this->travelTo(now()->setDate(2026, 12, 13));
    $fixture = resultSlipFixture(0);
    $fixture['exam']->update(['level' => 'nd']);
    $fixture['student']->update(['set' => $set]);
    expect(view('student-result-slip', $fixture)->render())->toContain($expected);
})->with([
    ['unknown', 'ND Level unavailable'],
    ['2027/2028', 'ND Not yet enrolled'],
]);

function resultSlipPeer(Student $student, string $registration): Student
{
    $attributes = $student->getAttributes();
    unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);

    return Student::forceCreate([...$attributes, 'uuid' => (string) str()->uuid(), 'reg_no' => $registration]);
}

test('result slip shows the lowest and highest exam scores for the same paper without adding them to the total', function () {
    $fixture = resultSlipFixture(1);
    $course = $fixture['singleExams']->first()->course;
    foreach ([20, 90] as $score) {
        $peer = resultSlipPeer($fixture['student'], 'PEER/'.$score);
        Report::create(['exam_id' => $fixture['exam']->id, 'course_id' => $course->id, 'student_id' => $peer->id, 'exam' => $score]);
    }
    $html = view('student-result-slip', $fixture)->render();
    expect($html)->toContain('<th class="num">LOWEST</th><th class="num">HIGHEST</th>')
        ->toContain('<td class="num">20</td><td class="num">90</td><td class="num">48</td><td class="num total">79</td>')
        ->not->toContain('1ST CA', '2ND CA');
    expect(Report::where('student_id', $fixture['student']->id)->sole()->only(['first_ca', 'second_ca', 'exam']))
        ->toBe(['first_ca' => 16, 'second_ca' => 15, 'exam' => 48]);
});

test('score comparisons are isolated by both examination and course', function () {
    $fixture = resultSlipFixture(2);
    $courses = $fixture['singleExams']->pluck('course');
    $peer = resultSlipPeer($fixture['student'], 'PEER/001');
    Report::create(['exam_id' => $fixture['exam']->id, 'course_id' => $courses[1]->id, 'student_id' => $peer->id, 'exam' => 10]);
    $otherExam = Exam::create(['uuid' => (string) str()->uuid(), 'department_id' => $fixture['exam']->department_id, 'title' => 'Other semester', 'set' => $fixture['exam']->set, 'level' => 'nd', 'start_date' => '2026-01-01', 'end_date' => '2026-01-02']);
    Report::create(['exam_id' => $otherExam->id, 'course_id' => $courses[0]->id, 'student_id' => $peer->id, 'exam' => 100]);
    $ranges = \App\Services\StudentResultService::courseExamScoreRanges($fixture['exam']);
    expect($ranges[$courses[0]->id])->toBe(['lowest' => 48, 'highest' => 48]);
    expect($ranges[$courses[1]->id])->toBe(['lowest' => 10, 'highest' => 39]);
});

test('a recorded zero remains a valid lowest score and a single result supplies both comparison values', function () {
    $fixture = resultSlipFixture(1);
    Report::query()->update(['exam' => 0]);
    $html = view('student-result-slip', $fixture)->render();
    expect($html)->toContain('<td class="num">0</td><td class="num">0</td><td class="num">0</td>');
});

test('papers without recorded results show unavailable comparisons rather than invented zero scores', function () {
    $fixture = resultSlipFixture(1);
    Report::query()->delete();
    expect(view('student-result-slip', $fixture)->render())->toContain('<td class="num">—</td><td class="num">—</td>');
});

test('comparison values do not depend on retained attempts and are aggregated in one query for all courses', function () {
    $fixture = resultSlipFixture(12);
    \Illuminate\Support\Facades\DB::enableQueryLog();
    \Illuminate\Support\Facades\DB::flushQueryLog();
    $ranges = \App\Services\StudentResultService::courseExamScoreRanges($fixture['exam']);
    $queries = \Illuminate\Support\Facades\DB::getQueryLog();
    \Illuminate\Support\Facades\DB::disableQueryLog();
    expect($ranges)->toHaveCount(12);
    expect($queries)->toHaveCount(1);
    $this->assertDatabaseCount('attempts', 0);
});

test('result slip displays the CGPA classification instead of a course pass or carry over remark', function (int $score, string $cgpa, string $remark) {
    $fixture = resultSlipFixture(1);
    Report::query()->update(['first_ca' => 0, 'second_ca' => 0, 'exam' => $score]);
    $html = view('student-result-slip', $fixture)->render();
    expect($html)->toContain($cgpa, '<div class="remark">'.$remark.'</div>')->not->toContain('C/O (', '>Passed<');
})->with([
    [70, '4.00', 'DISTINCTION'],
    [65, '3.50', 'DISTINCTION'],
    [60, '3.00', 'UPPER CREDIT'],
    [55, '2.50', 'LOWER CREDIT'],
    [50, '2.00', 'PASS'],
    [49, '0.00', 'FAIL'],
]);

test('a student without recorded results has no classification yet', function () {
    $fixture = resultSlipFixture(1);
    Report::query()->delete();
    expect(view('student-result-slip', $fixture)->render())->toContain('<div class="remark">—</div>');
});
