<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\Level;
use App\Models\Report;
use App\Models\SingleExam;
use App\Models\Student;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class StudentResultSlipData
{
    /**
     * @param  Collection<int, Student>  $students
     * @return array<int, array<string, mixed>>
     */
    public function prepare(Exam $exam, Collection $students): array
    {
        $exam->loadMissing('department');
        $papers = SingleExam::with('course')->where('exam_id', $exam->id)->orderBy('id')->get();
        $reports = Report::with('course')->where('exam_id', $exam->id)
            ->whereIn('student_id', $students->pluck('id')->all())->orderBy('id')->get()->groupBy('student_id');
        $ranges = StudentResultService::courseExamScoreRanges($exam);
        $levels = Level::pluck('name', 'code');
        $slips = [];

        foreach ($students as $student) {
            $studentReports = $reports->get($student->id, collect());
            $byCourse = $studentReports->groupBy('course_id');
            $points = 0.0;
            $units = 0;
            foreach ($studentReports as $report) {
                $total = $report->first_ca + $report->second_ca + $report->exam;
                $unit = $report->course->unit ?? 0;
                $points += self::gradePoint($total) * $unit;
                $units += $unit;
            }
            $cgpa = $units > 0 ? $points / $units : 0.0;
            $code = $exam->level ?: $student->level;
            try {
                $number = StudentLevelService::getLevelFromSet($student->set, maxLevel: 0);
                $suffix = $number > 0 ? (string) $number : 'Not yet enrolled';
            } catch (InvalidArgumentException) {
                $suffix = 'Level unavailable';
            }
            $rows = [];
            foreach ($papers as $paper) {
                $report = $byCourse->get($paper->course_id)?->first();
                $total = $report ? $report->first_ca + $report->second_ca + $report->exam : 0;
                $rows[$paper->id] = ['exam' => $report->exam ?? 0, 'total' => $total,
                    'grade' => match (self::gradePoint($total)) {
                        4.0 => 'A', 3.5 => 'B', 3.0 => 'C', 2.5 => 'D', 2.0 => 'E', default => 'F',
                    }];
            }
            $slips[] = ['exam' => $exam, 'student' => $student, 'singleExams' => $papers,
                'scoreRanges' => $ranges, 'rows' => $rows, 'cgpa' => $cgpa,
                'level' => trim(($levels->get($code) ?? strtoupper($code)).' '.$suffix),
                'remark' => $studentReports->isNotEmpty() ? StudentResultService::remarkFromCGPA($cgpa) : ''];
        }

        return $slips;
    }

    private static function gradePoint(int $score): float
    {
        return match (true) {
            $score >= 70 => 4.0, $score >= 65 => 3.5, $score >= 60 => 3.0,
            $score >= 55 => 2.5, $score >= 50 => 2.0, default => 0.0,
        };
    }
}
