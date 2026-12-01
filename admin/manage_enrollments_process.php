<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Shared Enrollment Add / Drop Processor
 *
 * Processes administrator Add and Drop actions via shared enrollment_helpers.php
 * (zero overrides, identical rules to student self-service, plus notices & audit logs).
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/enrollment_helpers.php';

$admin_id = (int)$userID;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: manage_enrollments.php");
    exit;
}

$action     = trim((string)($_POST['action'] ?? ''));
$studentId  = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$crn        = filter_var($_POST['crn'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$semesterId = filter_var($_POST['semester'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$rosterCrn  = filter_var($_POST['roster_crn'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$returnTo   = trim((string)($_POST['return_to'] ?? 'manage_enrollments'));

$buildRedirectUrl = function (?int $resolvedSemId = null) use ($returnTo, $studentId, $semesterId, $rosterCrn): string {
    $sem = $semesterId ?: $resolvedSemId;
    if ($returnTo === 'user_profile' && $studentId) {
        return '../user_profile.php?user_id=' . (int)$studentId . '&view=enrollment';
    }
    if ($returnTo === 'master_schedule') {
        $params = [];
        if ($sem) {
            $params['semester'] = (int)$sem;
        }
        if ($rosterCrn) {
            $params['roster_crn'] = (int)$rosterCrn;
        }
        $qs = !empty($params) ? ('?' . http_build_query($params)) : '';
        $hash = $rosterCrn ? '#admin-roster-card' : '';
        return 'master_schedule.php' . $qs . $hash;
    }

    $params = [];
    if ($studentId) {
        $params['student_id'] = (int)$studentId;
    }
    if ($sem) {
        $params['semester'] = (int)$sem;
    }
    return 'manage_enrollments.php' . (!empty($params) ? ('?' . http_build_query($params)) : '');
};

$redirectUrl = $buildRedirectUrl();

try {
    requireAdminWriteAccess();
    requireValidCsrfToken('admin_enrollment_csrf');

    if (!in_array($action, ['add', 'drop'], true)) {
        throw new Exception("Invalid enrollment action requested.");
    }
    if (!$studentId || !$crn) {
        throw new Exception("Please select both a valid student and course section (CRN).");
    }

    if ($action === 'add') {
        $res = enrollStudentInSection($conn, (int)$studentId, (int)$crn, $admin_id);
        $redirectUrl = $buildRedirectUrl((int)$res['semester_id']);
        $_SESSION['success_message'] = "Enrolled student #{$studentId} in {$res['course_id']} — {$res['course_name']} (CRN: {$res['crn']}, {$res['semester_label']}).";
    } else {
        $res = dropStudentFromSection($conn, (int)$studentId, (int)$crn, $admin_id);
        $redirectUrl = $buildRedirectUrl((int)$res['semester_id']);
        $_SESSION['success_message'] = "Dropped student #{$studentId} from {$res['course_id']} — {$res['course_name']} (CRN: {$res['crn']}, {$res['semester_label']}). Attendance and grade records for this section were removed.";
    }
} catch (Exception $e) {
    $_SESSION['error_message'] = $e->getMessage();
}

header("Location: " . $redirectUrl);
exit;
