<?php
/**
 * Lucid University Course Registration System
 * Backend POST Handler: Drop Course-Section
 *
 * Delegates deadline check, atomic ATTENDANCE/ENROLLMENT cleanup, and seat restoration
 * to dropStudentFromSection().
 */
require_once 'student_guard.php';
$student_id = (int)$userID;

require_once '../db_connect.php';
require_once __DIR__ . '/../includes/enrollment_helpers.php';

$post_semester = filter_var($_POST['semester'] ?? null, FILTER_VALIDATE_INT) ?: (getCurrentSemesterId($conn) ?? 0);
$fallbackRedirect = $post_semester > 0 ? ("register.php?semester=" . (int)$post_semester) : "register.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: " . $fallbackRedirect);
    exit;
}

$crn = filter_var($_POST['crn'] ?? null, FILTER_VALIDATE_INT);
if (!$crn || $crn <= 0) {
    $_SESSION['flash_error'] = "Invalid CRN provided.";
    header("Location: " . $fallbackRedirect);
    exit;
}

$semester_id = $post_semester;

try {
    requireValidCsrfToken('student_reg_csrf');

    $result = dropStudentFromSection($conn, $student_id, (int)$crn, null);
    $semester_id = (int)$result['semester_id'];
    $_SESSION['flash_success'] = "Successfully dropped {$result['course_id']} (CRN: {$result['crn']}).";
} catch (Exception $e) {
    $_SESSION['flash_error'] = $e->getMessage();
}

$redirect_semester = $semester_id ?: $post_semester;
header("Location: " . ($redirect_semester > 0 ? ("register.php?semester=" . (int)$redirect_semester) : "register.php"));
exit;
