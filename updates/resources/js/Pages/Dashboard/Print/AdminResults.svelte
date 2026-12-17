<script lang="ts">
    import { Link, router } from "@inertiajs/svelte";
    import { onDestroy } from "svelte";
    import axios from "axios";
    import { Printer, Search, Download, ExternalLink, LoaderCircle } from "lucide-svelte";
    import DashboardLayout from "../../../Components/Layouts/DashboardLayout.svelte";

    type Exam = { id: number; title: string; subtitle?: string; set: string; level: string; department?: { name: string } };
    type Student = { id: number; reg_no: string; first_name: string; middle_name?: string; last_name: string };
    type Students = { data: Student[]; total: number; current_page: number; last_page: number; prev_page_url: string | null; next_page_url: string | null };
    let { exams, students, filters, pdfUrl }: { exams: Exam[]; students: Students | null; filters: { exam_id: number | null; search: string }; pdfUrl: string } = $props();
    let examId = $state("");
    let search = $state("");
    let examSearch = $state("");
    let selected = $state<number[]>([]);
    let selectionExam = $state<number | null>(null);
    let loading = $state(false);
    let generating = $state(false);
    let failure = $state("");
    let preview = $state("");
    let ready = $state<{ count: number; title: string } | null>(null);
    const currentExam = $derived(exams.find((exam) => exam.id === filters.exam_id));
    const examOptions = $derived(exams.filter((exam) => String(exam.id) === examId || [exam.title, exam.subtitle, exam.set, exam.level, exam.department?.name].join(" ").toLowerCase().includes(examSearch.trim().toLowerCase())));
    const allOnPage = $derived(Boolean(students?.data.length) && students!.data.every((student) => selected.includes(student.id)));

    $effect(() => {
        examId = filters.exam_id ? String(filters.exam_id) : "";
        search = filters.search;
        if (selectionExam !== filters.exam_id) {
            selectionExam = filters.exam_id;
            selected = [];
            failure = "";
            clearPreview();
        }
    });

    function clearPreview() {
        if (preview) URL.revokeObjectURL(preview);
        preview = ""; ready = null;
    }
    function applyFilters(event: SubmitEvent) {
        event.preventDefault();
        failure = "";
        router.get("/dashboard/print/result", { exam_id: examId || undefined, search: search.trim() || undefined }, {
            preserveState: true, onStart: () => loading = true, onFinish: () => loading = false,
            onError: (errors) => failure = Object.values(errors).join(" "),
        });
    }
    function toggle(id: number) {
        if (selected.includes(id)) selected = selected.filter((value) => value !== id);
        else if (selected.length < 100) selected = [...selected, id];
        else failure = "Print this batch before selecting more than 100 students.";
    }
    function togglePage() {
        const ids = students?.data.map((student) => student.id) ?? [];
        if (allOnPage) selected = selected.filter((id) => !ids.includes(id));
        else {
            const next = [...new Set([...selected, ...ids])];
            if (next.length > 100) failure = "This would exceed 100 students. Clear some selections first.";
            else selected = next;
        }
    }
    async function print(ids: number[]) {
        if (generating || !currentExam || !ids.length) return;
        generating = true; failure = ""; clearPreview();
        const batch = { count: ids.length, title: `${currentExam.title} · ${currentExam.set}` };
        try {
            const response = await axios.post(pdfUrl, { exam_id: currentExam.id, student_ids: ids }, {
                responseType: "blob", headers: { Accept: "application/json" },
            });
            if (!response.headers["content-type"]?.includes("application/pdf")) throw new Error("Unexpected response");
            preview = URL.createObjectURL(response.data); ready = batch;
        } catch (error: any) {
            failure = "The PDF could not be prepared. Please try again.";
            if (error.response?.status === 422) {
                try {
                    const payload = JSON.parse(await error.response.data.text());
                    failure = Object.values(payload.errors ?? {}).flat().join(" ") || payload.message;
                } catch { /* Keep the readable fallback. */ }
            } else if ([401, 403, 419].includes(error.response?.status)) {
                failure = "Your session has expired or you do not have access. Sign in as an administrator and try again.";
            }
        } finally { generating = false; }
    }
    onDestroy(clearPreview);
</script>

<svelte:head><title>Print student results · Ozoveheni</title></svelte:head>
<DashboardLayout title="Print student results" description="Print a single slip or selected students together. No examination PIN required for administrators.">
    <div class="flex flex-col gap-6" aria-busy={loading || generating}>
        <section class="card card-border bg-base-100">
            <div class="card-body gap-5 p-5 sm:p-6">
                <h2 class="text-base font-semibold">Choose an examination</h2>
                <form onsubmit={applyFilters} class="grid items-end gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)_auto]">
                    <div><label for="exam-search" class="mb-2 block text-sm font-medium">Find exam</label><input id="exam-search" type="search" class="input w-full" placeholder="Title, department, set…" bind:value={examSearch} disabled={generating || loading} /></div>
                    <div><label for="result-exam" class="mb-2 block text-sm font-medium">Examination</label><select id="result-exam" class="select w-full" bind:value={examId} disabled={generating || loading} required><option value="">Select examination</option>{#each examOptions as exam}<option value={String(exam.id)}>{exam.title} · {exam.department?.name ?? ""} · {exam.set} · {exam.level.toUpperCase()}{exam.subtitle ? ` · ${exam.subtitle}` : ""}</option>{/each}</select></div>
                    <button class="btn" type="submit" disabled={generating || loading || !examId}>{loading ? "Loading…" : "Show students"}</button>
                </form>
                {#if !exams.length}<p class="text-sm text-base-content/65">No examinations available. Add an examination to get started.</p>{/if}
            </div>
        </section>
        {#if currentExam && students}
            <section class="card card-border min-w-0 bg-base-100">
                <div class="flex flex-col gap-4 p-5 sm:p-6">
                    <div class="flex flex-wrap items-start justify-between gap-4"><div><h2 class="break-words text-base font-semibold">{currentExam.title}</h2><p class="mt-1 text-sm text-base-content/65">{currentExam.department?.name} · {currentExam.set} · {currentExam.level.toUpperCase()}</p></div><p class="text-sm text-base-content/65">{students.total} matching students</p></div>
                    <form onsubmit={applyFilters} class="flex flex-col gap-3 sm:flex-row"><label class="input flex w-full items-center gap-2"><Search size={17} class="shrink-0 text-base-content/50" /><input aria-label="Search students by name or registration number" type="search" maxlength="100" placeholder="Search name or registration number…" bind:value={search} disabled={generating || loading} /></label><button class="btn" type="submit" disabled={generating || loading}>Search</button></form>
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-base-200 p-4"><div><p class="text-sm font-medium" role="status">{selected.length} selected</p><p class="mt-1 text-xs leading-5 text-base-content/65">Selections stay across pages and searches in this exam. Up to 100 slips per PDF.</p></div><div class="flex flex-wrap gap-2"><button class="btn btn-sm btn-ghost" onclick={() => selected = []} disabled={!selected.length || generating || loading}>Clear selection</button><button class="btn btn-sm btn-primary" onclick={() => print([...selected])} disabled={!selected.length || generating || loading}>{#if generating}<LoaderCircle size={16} class="animate-spin" /> Preparing…{:else}<Printer size={16} /> Print selected{/if}</button></div></div>
                </div>
                <div class="overflow-x-auto"><table class="table"><thead><tr><th class="w-12"><input type="checkbox" class="checkbox checkbox-sm" aria-label="Select students on this page" checked={allOnPage} indeterminate={!allOnPage && Boolean(students.data.some((student) => selected.includes(student.id)))} onchange={togglePage} disabled={generating || loading || !students.data.length} /></th><th>Student</th><th>Registration number</th><th class="text-right">Result slip</th></tr></thead><tbody>{#each students.data as student (student.id)}<tr><td><input type="checkbox" class="checkbox checkbox-sm" aria-label={`Select ${student.reg_no}`} checked={selected.includes(student.id)} onchange={() => toggle(student.id)} disabled={generating || loading} /></td><td class="min-w-44 font-medium">{[student.last_name, student.middle_name, student.first_name].filter(Boolean).join(" ")}</td><td class="whitespace-nowrap text-base-content/65">{student.reg_no}</td><td class="text-right"><button class="btn btn-sm btn-ghost" onclick={() => print([student.id])} disabled={generating || loading}><Printer size={15} /> Print</button></td></tr>{:else}<tr><td colspan="4" class="p-10 text-center text-base-content/65">No students found for this exam and search.</td></tr>{/each}</tbody></table></div>
                {#if students.last_page > 1}<nav aria-label="Student pages" class="flex flex-wrap items-center justify-between gap-3 border-t border-base-300 p-5"><p class="text-xs text-base-content/65">Page {students.current_page} of {students.last_page}</p><div class="flex gap-2">{#if students.prev_page_url && !generating && !loading}{#key students.prev_page_url}<Link href={students.prev_page_url} preserveState class="btn btn-sm">Previous</Link>{/key}{/if}{#if students.next_page_url && !generating && !loading}{#key students.next_page_url}<Link href={students.next_page_url} preserveState class="btn btn-sm">Next</Link>{/key}{/if}</div></nav>{/if}
            </section>
        {:else}<div class="rounded-xl border border-dashed border-base-300 p-10 text-center"><Printer size={28} class="mx-auto text-base-content/40" /><h2 class="mt-4 text-base font-semibold">Select an exam to start</h2><p class="mt-2 text-sm text-base-content/65">Find a student for a single slip, or select several students for bulk printing.</p></div>{/if}
        {#if failure}<p role="alert" class="rounded-lg bg-error/10 p-4 text-sm text-error">{failure}</p>{/if}
        {#if preview && ready}<section class="card card-border bg-base-100"><div class="card-body gap-4 p-5 sm:p-6"><h2 class="text-base font-semibold" role="status">PDF ready · {ready.count} {ready.count === 1 ? "student" : "students"}</h2><p class="text-sm text-base-content/65">{ready.title}</p><div class="flex flex-wrap gap-3"><a href={preview} target="_blank" rel="noopener noreferrer" class="btn btn-sm"><ExternalLink size={16} /> Open PDF to print</a><a href={preview} download="student-result-slips.pdf" class="btn btn-sm"><Download size={16} /> Download PDF</a></div></div></section>{/if}
    </div>
</DashboardLayout>
