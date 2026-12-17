<?php

/**
 * Copyright (C) ZubDev Digital Media - All Rights Reserved
 *
 * File: PrintController.php
 * Author: Zubayr Ganiyu
 *   Email: <seunexseun@gmail.com>
 *   Website: https://zubdev.net
 * Date: 2/15/26
 * Time: 11:13 AM
 */

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\Student;
use App\Models\Voucher;
use App\Services\StudentResultSlipData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Spatie\Browsershot\Browsershot;
use Spatie\TemporaryDirectory\TemporaryDirectory;

class PrintController extends Controller
{
    public function index()
    {
        //
    }

    public function result(Request $request): \Inertia\Response
    {
        $exams = Exam::query()->select(['id', 'title', 'subtitle', 'set', 'level', 'department_id'])
            ->with('department:id,name')->latest('created_at')->orderByDesc('id')->get();

        if ($request->user()->is_admin) {
            $input = $request->validate([
                'exam_id' => ['nullable', 'integer', 'exists:exams,id'],
                'search' => ['nullable', 'string', 'max:100'],
            ]);
            $exam = isset($input['exam_id']) ? Exam::findOrFail($input['exam_id']) : null;
            $search = trim($input['search'] ?? '');
            $students = $exam ? $this->examStudents($exam)
                ->select(['id', 'reg_no', 'first_name', 'middle_name', 'last_name'])
                ->when($search !== '', function (Builder $query) use ($search): void {
                    foreach (preg_split('/\s+/', $search) ?: [] as $term) {
                        $query->where(function (Builder $query) use ($term): void {
                            foreach (['reg_no', 'first_name', 'middle_name', 'last_name'] as $column) {
                                $query->orWhere($column, 'like', '%'.$term.'%');
                            }
                        });
                    }
                })->orderBy('reg_no')->orderBy('id')->paginate(20)->withQueryString() : null;

            return Inertia::render('Dashboard/Print/AdminResults', [
                'exams' => $exams, 'students' => $students,
                'filters' => ['exam_id' => $exam?->id, 'search' => $search],
                'pdfUrl' => route('print.adminPdf'),
            ]);
        }

        return Inertia::render('Dashboard/Print/Result', [
            'exams' => $exams,
        ]);
    }

    public function adminPdf(Request $request, StudentResultSlipData $slipData, Browsershot $pdf): Response
    {
        $input = $request->validate([
            'exam_id' => ['required', 'integer', 'exists:exams,id'],
            'student_ids' => ['required', 'array', 'min:1', 'max:100'],
            'student_ids.*' => ['required', 'integer', 'distinct'],
        ]);
        $exam = Exam::with('department')->findOrFail($input['exam_id']);
        $students = $this->examStudents($exam)->whereIn('id', $input['student_ids'])
            ->orderBy('reg_no')->orderBy('id')->get();
        if ($students->count() !== count($input['student_ids'])) {
            throw ValidationException::withMessages([
                'student_ids' => 'Select students from the selected examination’s department, set and level only. Refresh the list and try again.',
            ]);
        }
        $directory = (new TemporaryDirectory)->permission(0700)->create();
        try {
            $htmlPath = $directory->path('student-result-slips.html');
            file_put_contents($htmlPath, view('student-result-slip', [
                'slips' => $slipData->prepare($exam, $students), 'embedImages' => false,
            ])->render());
            $content = $pdf->setHtmlFromFilePath($htmlPath)->format('A4')->showBackground()
                ->setChromePath(config('pdf.chrome_path'))->setNodeBinary(config('pdf.node_binary'))
                ->setNpmBinary(config('pdf.npm_binary'))->noSandbox()->pdf();
        } finally {
            $directory->delete();
        }

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="student-result-slips.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** @return Builder<Student> */
    private function examStudents(Exam $exam): Builder
    {
        return Student::where('department_id', $exam->department_id)
            ->where('set', $exam->set)->where('level', $exam->level);
    }

    public function resultPost(Request $request): \Inertia\Response
    {
        $input = $request->validate([
            'exam_id' => ['required', 'integer', 'exists:exams,id'],
            'reg_no' => ['required', 'string', 'max:255'],
            'pin' => ['required', 'string', 'regex:/^[0-9]{12}$/'],
        ]);
        $exam = Exam::findOrFail($input['exam_id']);
        $student = Student::where('reg_no', $input['reg_no'])
            ->where('department_id', $exam->department_id)->where('set', $exam->set)->first();

        if (! $student) {
            throw ValidationException::withMessages(['reg_no' => 'No student with this registration number was found in the selected examination’s department and set.']);
        }

        $consumed = Voucher::where('pin', $input['pin'])->where('exam_id', $exam->id)->delete();
        if ($consumed !== 1) {
            throw ValidationException::withMessages(['pin' => 'This voucher is invalid, already used, or belongs to another examination.']);
        }

        return Inertia::render('Dashboard/Print/ResultGenerate', [
            'exam' => $exam,
            'student' => $student->only(['first_name', 'middle_name', 'last_name', 'reg_no']),
            'pdfUrl' => route('studentResultSlip', [
                'exam' => $exam->uuid,
                'sid' => $student->id,
            ]),
        ]);
    }
}
