<?php

use App\Services\StudentResultService;

test('CGPA remarks use the approved classification bands', function (float $cgpa, string $remark) {
    expect(StudentResultService::remarkFromCGPA($cgpa))->toBe($remark);
})->with([
    [4.00, 'DISTINCTION'], [3.50, 'DISTINCTION'],
    [3.49, 'UPPER CREDIT'], [3.00, 'UPPER CREDIT'],
    [2.99, 'LOWER CREDIT'], [2.50, 'LOWER CREDIT'],
    [2.49, 'PASS'], [2.00, 'PASS'],
    [1.99, 'FAIL'], [0.00, 'FAIL'],
]);

test('remark classification matches the two decimal CGPA displayed on the slip', function (float $cgpa, string $remark) {
    expect(StudentResultService::remarkFromCGPA($cgpa))->toBe($remark);
})->with([
    [3.495, 'DISTINCTION'], [3.494, 'UPPER CREDIT'],
    [2.995, 'UPPER CREDIT'], [2.994, 'LOWER CREDIT'],
    [2.495, 'LOWER CREDIT'], [2.494, 'PASS'],
    [1.995, 'PASS'], [1.994, 'FAIL'],
]);
