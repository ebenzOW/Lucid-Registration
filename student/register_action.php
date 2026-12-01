<?php
/**
 * Lucid University Course Registration System
 * Backend POST Handler: Register Course-Section
 *
 * Delegates validation, row locking, and atomic insertion to enrollStudentInSection().
 */
require_once 'student_guard.php';
$student_id = (int)$userID;

require_once '../db_connect.php';
require_once __DIR__ . '/../includes/enrollment_helpers.php';

$post_semester = filter_var($_POST['semester'] ?? null, FILTER_VALIDATE_INT) ?: (getCurrentSemesterId($conn) ?? 0);
$fallbackRedirect = $post_semester > 0 ? ("register.php?semester=" . (int)$post_semester) : "register.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['flash_error'] = "Invalid request method.";
    header("Location: " . $fallbackRedirect);
    exit;
}

$crn = filter_var($_POST['crn'] ?? null, FILTER_VALIDATE_INT);
if ($crn === false || $crn <= 0) {
    $_SESSION['flash_error'] = "Invalid CRN provided.";
    header("Location: " . $fallbackRedirect);
    exit;
}

try {
    requireValidCsrfToken('student_reg_csrf');

    $result = enrollStudentInSection($conn, $student_id, (int)$crn, null);
    $_SESSION['flash_success'] = "Successfully registered for " . $result['course_id'] . " (CRN: " . $result['crn'] . ")!";
    header("Location: register.php?semester=" . (int)$result['semester_id']);
    exit;
} catch (Exception $e) {
    $redirectSem = $post_semester;
    $semLookup = $conn->prepare("SELECT Semester_ID FROM COURSE_SECTIONS WHERE CRN = ?");
    $semLookup->bind_param("i", $crn);
    $semLookup->execute();
    $secRow = $semLookup->get_result()->fetch_assoc();
    $semLookup->close();
    if ($secRow && !empty($secRow['Semester_ID'])) {
        $redirectSem = (int)$secRow['Semester_ID'];
    }

    $_SESSION['flash_error'] = $e->getMessage();
    header("Location: " . ($redirectSem > 0 ? ("register.php?semester=" . (int)$redirectSem) : "register.php"));
    exit;
}
