<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Zara\Studio\Database\Console\DestructiveQueryAssessment;
use Zara\Studio\Database\Console\DestructiveQueryDetector;
use Zara\Studio\Http\StudioQueryController;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $message);
    }
}

$detector = new DestructiveQueryDetector();

// --- Detector: read-only statements never block ---
$readOnly = [
    'SELECT * FROM users',
    'SHOW TABLES',
    'DESCRIBE users',
    'EXPLAIN SELECT * FROM users',
    "-- DROP TABLE users\nSELECT 1",
    'SELECT 1 /* DROP TABLE users */',
];
foreach ($readOnly as $sql) {
    $assessment = $detector->analyze($sql, 'mysql');
    expect($assessment->isReadOnly(), sprintf('"%s" should be read-only, got risk %s.', $sql, $assessment->risk));
    expect(!$assessment->requiresReinforcedConfirmation, sprintf('"%s" must not require confirmation.', $sql));
}

// A statement hidden entirely in a comment is unidentifiable: fails closed.
$assessment = $detector->analyze('-- DROP TABLE users', 'mysql');
expect($assessment->isDestructive(), 'A statement hidden entirely in a comment must fail closed.');

// --- Detector: low-risk statements never reach the confirmation gate ---
foreach (['INSERT INTO logs (id) VALUES (1)', 'CREATE TABLE logs (id INT)'] as $sql) {
    $assessment = $detector->analyze($sql, 'mysql');
    expect($assessment->risk === DestructiveQueryAssessment::RISK_LOW, sprintf('"%s" should be low risk.', $sql));
}

// --- Detector: destructive statements are flagged with the right severity ---
$severity = [
    'DELETE FROM users' => DestructiveQueryAssessment::RISK_CRITICAL,
    'DELETE FROM users WHERE id = 1' => DestructiveQueryAssessment::RISK_HIGH,
    'UPDATE users SET name = \'x\'' => DestructiveQueryAssessment::RISK_CRITICAL,
    'UPDATE users SET name = \'x\' WHERE id = 1' => DestructiveQueryAssessment::RISK_HIGH,
    'TRUNCATE TABLE users' => DestructiveQueryAssessment::RISK_CRITICAL,
    'DROP TABLE users' => DestructiveQueryAssessment::RISK_CRITICAL,
    'DROP DATABASE zara' => DestructiveQueryAssessment::RISK_CRITICAL,
    'DROP VIEW users_view' => DestructiveQueryAssessment::RISK_HIGH,
    'ALTER TABLE users DROP COLUMN name' => DestructiveQueryAssessment::RISK_HIGH,
];
foreach ($severity as $sql => $expectedRisk) {
    $assessment = $detector->analyze($sql, 'mysql');
    expect($assessment->risk === $expectedRisk, sprintf('"%s" should be %s, got %s.', $sql, $expectedRisk, $assessment->risk));
    expect($assessment->isDestructive(), sprintf('"%s" should be destructive.', $sql));
    expect($assessment->description !== '', sprintf('"%s" must carry a consequence description.', $sql));
}

// --- Detector: hidden destructive clauses cannot bypass detection ---
$assessment = $detector->analyze('DELETE /* hidden */ FROM users', 'mysql');
expect($assessment->isDestructive(), 'A destructive statement under a comment must still be detected.');
$assessment = $detector->analyze('SELECT * FROM users WHERE id IN (1) ; DELETE FROM users', 'mysql');
// Only the first statement is analysed by the detector itself; the runner splits statements beforehand.
expect($assessment->isReadOnly(), 'The detector analyses a single statement; splitting happens in the runner.');

// --- Controller gate: assess, token and notice logic ---
$controller = (new ReflectionClass(StudioQueryController::class))->newInstanceWithoutConstructor();
$property = new ReflectionProperty(StudioQueryController::class, 'destructiveQueries');
$property->setValue($controller, $detector);

$assess = new ReflectionMethod(StudioQueryController::class, 'destructiveAssessments');
$token = new ReflectionMethod(StudioQueryController::class, 'destructiveConfirmToken');
$notice = new ReflectionMethod(StudioQueryController::class, 'destructiveNotice');

// Read-only batch: nothing blocks, no confirmation required.
$blocking = $assess->invoke($controller, ['SELECT 1', 'SHOW TABLES'], 'mysql');
expect($blocking === [], 'Read-only statements must not require confirmation.');

// Low-risk batch: INSERT/CREATE stay friction-free.
$blocking = $assess->invoke($controller, ['INSERT INTO logs (id) VALUES (1)', 'CREATE TABLE logs (id INT)'], 'mysql');
expect($blocking === [], 'Low-risk statements must not require confirmation.');

// Single destructive kind: the typed challenge is the operation keyword.
$blocking = $assess->invoke($controller, ['SELECT 1', 'DROP TABLE users', 'DROP VIEW v1'], 'mysql');
expect(count($blocking) === 2, 'DROP statements must be blocked.');
expect($token->invoke($controller, $blocking) === 'DROP', 'A single destructive operation must be confirmed by its own keyword.');

// Mixed destructive kinds: the challenge must not name one operation only.
$blocking = $assess->invoke($controller, ['DELETE FROM users', 'TRUNCATE TABLE logs'], 'mysql');
expect(count($blocking) === 2, 'DELETE and TRUNCATE must both be blocked.');
expect($token->invoke($controller, $blocking) === 'CONFIRM', 'Mixed destructive operations must require the generic CONFIRM token.');

// Unanalysable statement: treated as destructive (fails closed).
$blocking = $assess->invoke($controller, [''], 'mysql');
expect(count($blocking) === 1, 'An unanalysable statement must fail closed.');
expect($token->invoke($controller, $blocking) === 'OTHER', 'An unanalysable statement must be confirmed by typing OTHER.');
expect(str_contains($notice->invoke($controller, $blocking, 'OTHER'), 'type "OTHER"'), 'The notice must explain the typed challenge.');

// Critical DELETE carries the reinforced flag the UI relies on.
$assessment = $detector->analyze('DELETE FROM users', 'mysql');
expect($assessment->requiresConfirmation && $assessment->requiresReinforcedConfirmation, 'DELETE without WHERE must require reinforced confirmation.');

echo "Destructive query confirmation tests passed.\n";
