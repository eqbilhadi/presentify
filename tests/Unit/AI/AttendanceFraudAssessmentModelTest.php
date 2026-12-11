<?php

declare(strict_types=1);

use App\Models\AttendanceFraudAssessment;

it('maps fraud risk score thresholds to low, medium, high, and critical levels', function (): void {
    expect(AttendanceFraudAssessment::resolveRiskLevel(0.0))->toBe(AttendanceFraudAssessment::RISK_LOW)
        ->and(AttendanceFraudAssessment::resolveRiskLevel(24.99))->toBe(AttendanceFraudAssessment::RISK_LOW)
        ->and(AttendanceFraudAssessment::resolveRiskLevel(25.0))->toBe(AttendanceFraudAssessment::RISK_MEDIUM)
        ->and(AttendanceFraudAssessment::resolveRiskLevel(54.99))->toBe(AttendanceFraudAssessment::RISK_MEDIUM)
        ->and(AttendanceFraudAssessment::resolveRiskLevel(55.0))->toBe(AttendanceFraudAssessment::RISK_HIGH)
        ->and(AttendanceFraudAssessment::resolveRiskLevel(79.99))->toBe(AttendanceFraudAssessment::RISK_HIGH)
        ->and(AttendanceFraudAssessment::resolveRiskLevel(80.0))->toBe(AttendanceFraudAssessment::RISK_CRITICAL)
        ->and(AttendanceFraudAssessment::resolveRiskLevel(100.0))->toBe(AttendanceFraudAssessment::RISK_CRITICAL);
});
