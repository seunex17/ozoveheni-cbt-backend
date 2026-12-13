<?php

use App\Services\StudentLevelService;

test('student year starts at 100 in the admission year and advances each calendar year', function (string $set, int $year, int $expected) {
    expect(StudentLevelService::getLevelFromSet($set, $year))->toBe($expected);
})->with([
    ['2026/2027', 2026, 100],
    ['2025/2026', 2026, 200],
    ['2024/2025', 2026, 300],
    ['2026-2027', 2026, 100],
    ['2027/2028', 2026, 0],
    ['2026/2027', 2027, 200],
]);

test('uncapped level calculation supports older cohorts without assuming a programme length', function () {
    expect(StudentLevelService::getLevelFromSet('2021/2022', 2026, maxLevel: 0))->toBe(600);
});

test('malformed admission sets do not produce invented year numbers', function () {
    expect(fn () => StudentLevelService::getLevelFromSet('unknown', 2026))->toThrow(InvalidArgumentException::class);
});
