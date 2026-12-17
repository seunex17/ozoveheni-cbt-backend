<?php

use App\Models\Department;
use App\Models\Exam;
use App\Models\Student;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Browsershot\Browsershot;

uses(RefreshDatabase::class);

function adminPrintFixture(): array
{
    $department = Department::create(['uuid' => (string) str()->uuid(), 'name' => 'Community Health']);
    $exam = Exam::create(['uuid' => (string) str()->uuid(), 'department_id' => $department->id, 'title' => 'Semester exam', 'set' => '2025/2026', 'level' => 'nd1', 'start_date' => '2026-11-10', 'end_date' => '2026-11-20']);
    $student = Student::forceCreate(['uuid' => (string) str()->uuid(), 'department_id' => $department->id, 'reg_no' => 'CH/001', 'first_name' => 'Ada', 'last_name' => 'Okafor', 'gender' => 'F', 'set' => $exam->set, 'level' => $exam->level]);

    return compact('exam', 'student');
}

test('administrators reach the printing screen without a PIN', function () {
    $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
    $this->actingAs($admin)->get('/dashboard/print/result')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Dashboard/Print/AdminResults')
            ->where('students', null)->where('filters.exam_id', null)->where('pdfUrl', route('print.adminPdf')));
});

test('admin search lists only students in the selected exam cohort', function () {
    ['exam' => $exam, 'student' => $student] = adminPrintFixture();
    Student::forceCreate([...$student->getAttributes(), 'id' => null, 'uuid' => (string) str()->uuid(), 'reg_no' => 'CH/002', 'level' => 'hnd']);
    Student::forceCreate([...$student->getAttributes(), 'id' => null, 'uuid' => (string) str()->uuid(), 'reg_no' => 'CH/003', 'first_name' => 'Other', 'last_name' => 'Student']);
    $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
    $this->actingAs($admin)->get('/dashboard/print/result?exam_id='.$exam->id.'&search=Ada%20Okafor')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('students.total', 1)
            ->where('students.data.0.reg_no', 'CH/001')->where('students.per_page', 20)
            ->where('filters.search', 'Ada Okafor')->missing('students.data.0.dob')->missing('students.data.0.photo'));
    $this->get('/dashboard/print/result?exam_id='.$exam->id.'&search=CH%2F003')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('students.total', 1)->where('students.data.0.reg_no', 'CH/003'));
});

test('sixty students can be paged forward and backward with the exam and search retained', function () {
    ['exam' => $exam, 'student' => $student] = adminPrintFixture();
    for ($i = 2; $i <= 60; $i++) {
        Student::forceCreate([...$student->getAttributes(), 'id' => null, 'uuid' => (string) str()->uuid(),
            'reg_no' => 'CH/'.str_pad((string) $i, 3, '0', STR_PAD_LEFT)]);
    }
    $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
    $url = '/dashboard/print/result?exam_id='.$exam->id.'&search=Ada&page=';
    foreach ([1 => 'CH/001', 2 => 'CH/021', 3 => 'CH/041'] as $number => $firstRegistration) {
        $this->actingAs($admin)->get($url.$number)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('students.total', 60)
                ->where('students.current_page', $number)->where('students.last_page', 3)
                ->has('students.data', 20)->where('students.data.0.reg_no', $firstRegistration)
                ->where('students.next_page_url', $number < 3 ? url($url.($number + 1)) : null)
                ->where('students.prev_page_url', $number > 1 ? url($url.($number - 1)) : null));
    }
});

test('single and bulk admin PDFs need no PIN and leave vouchers untouched', function (int $quantity) {
    ['exam' => $exam, 'student' => $student] = adminPrintFixture();
    $other = Student::forceCreate([...$student->getAttributes(), 'id' => null, 'uuid' => (string) str()->uuid(), 'reg_no' => 'CH/002']);
    $voucher = Voucher::create(['exam_id' => $exam->id, 'pin' => '123456789012', 'serial' => 'SN-TEST', 'reference' => (string) str()->uuid()]);
    $ids = $quantity === 1 ? [$student->id] : [$other->id, $student->id];
    $temporaryHtml = null;
    $this->mock(Browsershot::class, function ($mock) use ($quantity, &$temporaryHtml): void {
        $mock->shouldReceive('setHtmlFromFilePath')->once()->with(Mockery::on(function (string $path) use ($quantity, &$temporaryHtml): bool {
            $temporaryHtml = $path;
            $html = file_get_contents($path);
            expect(substr_count($html, '<!doctype html>'))->toBe(1);
            expect(substr_count($html, '<main class="page '))->toBe($quantity);
            expect($html)->toContain('CH/001');
            if ($quantity === 2) {
                expect($html)->toContain('CH/002');
                expect(strpos($html, 'CH/001'))->toBeLessThan(strpos($html, 'CH/002'));
            } else {
                expect($html)->not->toContain('CH/002');
            }

            return true;
        }))->andReturnSelf();
        foreach (['format', 'showBackground', 'setChromePath', 'setNodeBinary', 'setNpmBinary', 'noSandbox'] as $method) {
            $mock->shouldReceive($method)->once()->andReturnSelf();
        }
        $mock->shouldReceive('pdf')->once()->andReturn('%PDF-test');
    });
    $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
    $this->actingAs($admin)->postJson(route('print.adminPdf'), ['exam_id' => $exam->id, 'student_ids' => $ids])
        ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertContent('%PDF-test')
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->assertDatabaseHas('vouchers', ['id' => $voucher->id]);
    expect(file_exists($temporaryHtml))->toBeFalse();
})->with([1, 2]);

test('large bulk PDFs keep image data out of HTML and remove temporary files after generation', function (int $quantity) {
    ['exam' => $exam, 'student' => $student] = adminPrintFixture();
    $ids = [$student->id];
    for ($i = 2; $i <= $quantity; $i++) {
        $ids[] = Student::forceCreate([...$student->getAttributes(), 'id' => null, 'uuid' => (string) str()->uuid(), 'reg_no' => 'CH/'.str_pad((string) $i, 3, '0', STR_PAD_LEFT)])->id;
    }
    $temporaryHtml = null;
    $this->mock(Browsershot::class, function ($mock) use ($quantity, &$temporaryHtml): void {
        $mock->shouldReceive('setHtmlFromFilePath')->once()->with(Mockery::on(function (string $path) use ($quantity, &$temporaryHtml): bool {
            $temporaryHtml = $path;
            $html = file_get_contents($path);
            expect($html)->not->toContain('base64,');
            expect($html)->toContain('file://', 'logo.jpg', 'stamp.png');
            expect(substr_count($html, '<main class="page '))->toBe($quantity);
            expect(strlen($html))->toBeLessThan(1000000);

            return true;
        }))->andReturnSelf();
        foreach (['format', 'showBackground', 'setChromePath', 'setNodeBinary', 'setNpmBinary', 'noSandbox'] as $method) {
            $mock->shouldReceive($method)->once()->andReturnSelf();
        }
        $mock->shouldReceive('pdf')->once()->andReturn('%PDF-test');
    });
    $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
    $this->actingAs($admin)->postJson(route('print.adminPdf'), ['exam_id' => $exam->id, 'student_ids' => $ids])
        ->assertOk()->assertContent('%PDF-test');
    expect(file_exists($temporaryHtml))->toBeFalse();
})->with([6, 20, 100]);

test('failed PDF generation also removes the temporary student records', function () {
    ['exam' => $exam, 'student' => $student] = adminPrintFixture();
    \Illuminate\Support\Facades\Exceptions::fake();
    $temporaryHtml = null;
    $this->mock(Browsershot::class, function ($mock) use (&$temporaryHtml): void {
        $mock->shouldReceive('setHtmlFromFilePath')->once()->with(Mockery::on(function (string $path) use (&$temporaryHtml): bool {
            $temporaryHtml = $path;

            return is_file($path);
        }))->andReturnSelf();
        foreach (['format', 'showBackground', 'setChromePath', 'setNodeBinary', 'setNpmBinary', 'noSandbox'] as $method) {
            $mock->shouldReceive($method)->once()->andReturnSelf();
        }
        $mock->shouldReceive('pdf')->once()->andThrow(new RuntimeException('Chrome unavailable'));
    });
    $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
    $this->actingAs($admin)->postJson(route('print.adminPdf'), ['exam_id' => $exam->id, 'student_ids' => [$student->id]])->assertStatus(500);
    expect(file_exists($temporaryHtml))->toBeFalse();
    \Illuminate\Support\Facades\Exceptions::assertReported(RuntimeException::class);
});

test('only active administrators can generate a PIN free PDF', function () {
    $this->post(route('print.adminPdf'))->assertRedirect('/login');
    $staff = User::factory()->create(['is_admin' => false, 'status' => 'active']);
    $this->actingAs($staff)->postJson(route('print.adminPdf'), [])->assertRedirect(route('dashboard'));
    $inactive = User::factory()->create(['is_admin' => true, 'status' => 'inactive']);
    $this->actingAs($inactive)->post(route('print.adminPdf'))->assertRedirect('/');
});

test('admin printing rejects an entire batch containing a student from another cohort', function (string $field, mixed $value) {
    ['exam' => $exam, 'student' => $student] = adminPrintFixture();
    $other = Student::forceCreate([...$student->getAttributes(), 'id' => null, 'uuid' => (string) str()->uuid(), 'reg_no' => 'CH/002', $field => $value]);
    $this->mock(Browsershot::class)->shouldNotReceive('pdf');
    $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
    $this->actingAs($admin)->postJson(route('print.adminPdf'), ['exam_id' => $exam->id, 'student_ids' => [$student->id, $other->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('student_ids');
})->with(['level' => ['level', 'hnd'], 'set' => ['set', '2024/2025']]);

test('admin printing requires valid explicit IDs and caps each PDF at 100 students', function (array $changes, string $field) {
    ['exam' => $exam, 'student' => $student] = adminPrintFixture();
    $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
    $this->actingAs($admin)->postJson(route('print.adminPdf'), [...['exam_id' => $exam->id, 'student_ids' => [$student->id]], ...$changes])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'missing selection' => [['student_ids' => null], 'student_ids'],
    'empty selection' => [['student_ids' => []], 'student_ids'],
    'duplicate selection' => [['student_ids' => [1, 1]], 'student_ids.0'],
    'missing student' => [['student_ids' => [99999]], 'student_ids'],
    'invalid student' => [['student_ids' => ['invalid']], 'student_ids.0'],
    'oversized batch' => [['student_ids' => range(1, 101)], 'student_ids'],
    'missing exam' => [['exam_id' => null], 'exam_id'],
    'unknown exam' => [['exam_id' => 99999], 'exam_id'],
]);

test('admin printing cannot include students from a different department', function () {
    ['exam' => $exam, 'student' => $student] = adminPrintFixture();
    $department = Department::create(['uuid' => (string) str()->uuid(), 'name' => 'Other department']);
    $student->update(['department_id' => $department->id]);
    $admin = User::factory()->create(['is_admin' => true, 'status' => 'active']);
    $this->actingAs($admin)->get('/dashboard/print/result?exam_id='.$exam->id)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('students.total', 0));
    $this->postJson(route('print.adminPdf'), ['exam_id' => $exam->id, 'student_ids' => [$student->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('student_ids');
});
