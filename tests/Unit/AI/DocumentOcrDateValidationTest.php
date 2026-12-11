<?php

declare(strict_types=1);

use App\Services\AI\AiGatewayService;
use App\Services\AI\DocumentOcrService;
use App\Services\AI\Drivers\MockAiDriver;

it('detects date mismatches accurately between extracted document dates and leave request range', function (): void {
    $service = new DocumentOcrService(new AiGatewayService(new MockAiDriver));

    $exactMatch = $service->evaluateDateMismatch('2026-12-10', '2026-12-12', '2026-12-10', '2026-12-12');
    expect($exactMatch['date_mismatch'])->toBeFalse()
        ->and($exactMatch['reason'])->toBeNull();

    $singleDayMatch = $service->evaluateDateMismatch('2026-12-10', null, '2026-12-10', '2026-12-10');
    expect($singleDayMatch['date_mismatch'])->toBeFalse();

    $mismatchedStart = $service->evaluateDateMismatch('2026-12-09', '2026-12-12', '2026-12-10', '2026-12-12');
    expect($mismatchedStart['date_mismatch'])->toBeTrue()
        ->and($mismatchedStart['reason'])->toContain('2026-12-09 s.d. 2026-12-12')
        ->and($mismatchedStart['reason'])->toContain('2026-12-10 s.d. 2026-12-12');

    $mismatchedEnd = $service->evaluateDateMismatch('2026-12-10', '2026-12-11', '2026-12-10', '2026-12-14');
    expect($mismatchedEnd['date_mismatch'])->toBeTrue()
        ->and($mismatchedEnd['reason'])->not->toBeNull();

    $withoutExpectedDates = $service->evaluateDateMismatch('2026-12-10', '2026-12-12', null, null);
    expect($withoutExpectedDates['date_mismatch'])->toBeFalse();
});
