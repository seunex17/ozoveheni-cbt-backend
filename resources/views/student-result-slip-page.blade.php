@php
    use Illuminate\Support\Facades\Storage;

    $imageData = static function (?string $path) use ($embedImages): ?string {
        if (! $path || ! is_file($path)) {
            return null;
        }
        $mime = mime_content_type($path);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return null;
        }
        if (! $embedImages) {
            $absolutePath = str_replace('\\', '/', realpath($path));
            $encodedPath = str_replace(['%2F', '%3A'], ['/', ':'], rawurlencode($absolutePath));

            return 'file://'.(str_starts_with($absolutePath, '/') ? '' : '/').$encodedPath;
        }
        return 'data:'.$mime.';base64,'.base64_encode(file_get_contents($path));
    };
    $logo = $imageData(public_path('images/logo.jpg'));
    $stamp = $imageData(public_path('images/stamp.png'));
    $passport = $imageData($student->photo ? Storage::disk('public')->path($student->photo) : null);
@endphp
<main class="page {{ $singleExams->count() > 12 ? 'compact' : '' }}">
<header>@if($logo)<img class="logo" src="{{ $logo }}" alt="College logo">@endif<div class="school"><h1>OZOVEHENI COLLEGE</h1><h2>OF HEALTH SCIENCE AND TECHNOLOGY</h2><p>Uhuodo · Okehi LGA, Kogi State</p></div></header>
<section class="title-row"><div><p class="eyebrow">Academic record</p><h2>Student result slip</h2></div></section>
<section class="identity"><div class="identity-body"><span class="label">Student name</span><div class="name">{{ collect([$student->last_name, $student->middle_name, $student->first_name])->filter()->implode(' ') }}</div><div class="details"><div><span class="label">Registration number</span><div class="value registration">{{ $student->reg_no }}</div></div><div><span class="label">Department</span><div class="value">{{ $exam->department?->name ?? '—' }}</div></div><div><span class="label">Student set</span><div class="value">{{ $student->set }}</div></div><div><span class="label">Level</span><div class="value">{{ $level }}</div></div></div></div><div><div class="passport">@if($passport)<img src="{{ $passport }}" alt="Student passport">@else<div class="head"></div><div class="shoulders"></div><small>NO PASSPORT</small>@endif</div></div></section>
<section class="exam-band"><div><span class="label">Examination</span><div class="value">{{ $exam->title }}</div></div>@if($exam->subtitle)<div class="session"><span class="label">Academic session</span><div class="value">{{ $exam->subtitle }}</div></div>@endif</section>
<section class="records" style="--college-logo:url('{{ $logo ?? '' }}')"><table><colgroup><col style="width:13%"><col style="width:39%"><col style="width:9%"><col style="width:9%"><col style="width:10%"><col style="width:10%"><col style="width:10%"></colgroup><thead><tr><th>CODE</th><th>COURSE TITLE</th><th class="num">LOWEST</th><th class="num">HIGHEST</th><th class="num">EXAM</th><th class="num">TOTAL</th><th class="num">GRADE</th></tr></thead><tbody>
@forelse($singleExams as $singleExam)
    @php $grade = $rows[$singleExam->id]['grade']; @endphp
    <tr><td class="code">{{ $singleExam->course->code }}</td><td class="title">{{ $singleExam->course->name }}</td><td class="num">{{ $scoreRanges[$singleExam->course_id]['lowest'] ?? '—' }}</td><td class="num">{{ $scoreRanges[$singleExam->course_id]['highest'] ?? '—' }}</td><td class="num">{{ $rows[$singleExam->id]['exam'] }}</td><td class="num total">{{ $rows[$singleExam->id]['total'] }}</td><td class="num grade {{ $grade === 'F' ? 'grade-f' : '' }}">{{ $grade }}</td></tr>
@empty
    <tr><td colspan="7">No course papers are available for this examination.</td></tr>
@endforelse
</tbody></table></section>
<div class="summary-group">
<section class="summary"><div><span class="label">Courses listed</span><div class="number">{{ $singleExams->count() }}</div></div><div class="highlight"><span class="label">CGPA</span><div class="number">{{ number_format($cgpa, 2) }} <small>/ 4.00</small></div></div><div><span class="label">Remark</span><div class="remark">{{ $remark ?: '—' }}</div></div></section>
<div class="grade-key"><strong>GRADE KEY</strong><span>A 70–100 &nbsp; B 65–69 &nbsp; C 60–64 &nbsp; D 55–59 &nbsp; E 50–54 &nbsp; F 0–49</span></div>
<section class="authorisation"><div class="signature"><div class="signature-line"></div><p>Authorised signature</p></div><div class="stamp-space">@if($stamp)<img src="{{ $stamp }}" alt="Official stamp">@else Validation / stamp @endif</div></section>
</div>
<footer><div>Ozoveheni College of Health Science and Technology<br>Computer-generated student result slip.</div><div class="folio">{{ $student->reg_no }}<br>Academic Division</div></footer>
</main>
