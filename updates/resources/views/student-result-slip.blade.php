@php $embedImages = $embedImages ?? true; @endphp
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Student result slips</title><style>
@include('student-result-slip-styles')
</style></head><body>
@foreach($slips as $slip)
    @include('student-result-slip-page', $slip)
@endforeach
</body></html>
