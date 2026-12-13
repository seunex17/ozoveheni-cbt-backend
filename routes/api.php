<?php

use App\Http\Controllers\App\ExamHallProgressController;
use App\Http\Controllers\App\ExaminationController;
use App\Http\Controllers\App\PracticeController;
use App\Http\Middleware\HealthCheckThrottle;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/health', function (): JsonResponse {
    try {
        DB::select('SELECT 1');

        return response()->json([
            'service' => 'ozoveheni-exam-api',
            'status' => 'ok',
        ])->header('Cache-Control', 'no-store, private');
    } catch (Throwable $error) {
        report($error);

        return response()->json([
            'service' => 'ozoveheni-exam-api',
            'status' => 'unavailable',
        ], 503)->header('Cache-Control', 'no-store, private');
    }
})->middleware(HealthCheckThrottle::class.':60,1')->name('api.health');

Route::get('/load-questions/{department}/{set}/{attempt}', [ExaminationController::class, 'loadQuestions'])->name('exam.loadQuestions');

Route::post('/student-login', [ExaminationController::class, 'studentLogin'])->name('exam.studentLogin');
Route::post('/save-answers', [ExaminationController::class, 'saveAnswers'])->name('exam.saveAnswers');
Route::post('/submit-exam', [ExaminationController::class, 'submitExam'])->name('exam.submitExam');
Route::post('/resume-exam', [ExaminationController::class, 'resumeExam'])->name('exam.resumeExam');
Route::get('/attempt-status/{attempt}', [ExaminationController::class, 'attemptStatus'])->whereNumber('attempt')->name('exam.attemptStatus');

Route::get('/test', function () {
    broadcast(new \App\Events\ExamHallEvent(0))->toOthers();
});

Route::post('/exam-hall/heartbeat', [ExamHallProgressController::class, 'store'])->name('exam.hallHeartbeat');

Route::prefix('practice')->group(function () {
    Route::post('/login', [PracticeController::class, 'login'])->middleware('throttle:60,1')->name('practice.login');
    Route::get('/sessions', [PracticeController::class, 'sessions'])->name('practice.sessions');
    Route::get('/exams', [PracticeController::class, 'exams'])->name('practice.exams');
    Route::get('/exams/{exam}/courses', [PracticeController::class, 'courses'])->name('practice.courses');
    Route::get('/papers/{paper}/questions', [PracticeController::class, 'questions'])->name('practice.questions');
});
