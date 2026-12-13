<?php

namespace App\Providers;

use App\Models\Exam;
use App\Models\Level;
use App\Models\Student;
use App\Observers\AuditObserver;
use App\Services\AuditTrail;
use App\Services\StudentLevelService;
use App\Services\StudentResultService;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as ViewInstance;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(AuditTrail::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach (array_keys(AuditObserver::MODELS) as $model) {
            $model::observe(AuditObserver::class);
        }

        View::composer('student-result-slip', function (ViewInstance $view): void {
            /** @var Exam $exam */
            $exam = $view->getData()['exam'];
            /** @var Student $student */
            $student = $view->getData()['student'];
            $programmeCode = $exam->level ?: $student->level;
            $programmeName = Level::where('code', $programmeCode)->value('name') ?? strtoupper($programmeCode);
            try {
                $number = StudentLevelService::getLevelFromSet($student->set, maxLevel: 0);
                $suffix = $number > 0 ? (string) $number : 'Not yet enrolled';
            } catch (InvalidArgumentException) {
                $suffix = 'Level unavailable';
            }
            $view->with('level', trim($programmeName.' '.$suffix));
            $view->with('scoreRanges', StudentResultService::courseExamScoreRanges($exam));
            $cgpa = StudentResultService::calculateCGPA($student, $exam);
            $view->with('cgpa', $cgpa);
            $view->with('remark', $student->reports()->where('exam_id', $exam->id)->exists()
                ? StudentResultService::remarkFromCGPA($cgpa) : '');
        });
    }
}
