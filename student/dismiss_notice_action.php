<?php
/**
 * Lucid University Course Registration System
 * Student Portal - Dismiss Schedule / Enrollment Notification
 */

require_once 'student_guard.php';
$student_id = (int)$userID;

require_once '../db_connect.php';
require_once __DIR__ . '/../includes/enrollment_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: student_dashboard.php");
    exit;
}

try {
    requireValidCsrfToken('student_notice_csrf');

    $action = trim((string)($_POST['action'] ?? 'dismiss_one'));
    if ($action === 'dismiss_all') {
        dismissStudentEnrollmentNotice($conn, $student_id, null);
    } else {
        $noticeId = filter_var($_POST['notice_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$noticeId) {
            throw new Exception("Invalid notification identifier.");
        }
        dismissStudentEnrollmentNotice($conn, $student_id, (int)$noticeId);
    }
} catch (Exception $e) {
    $_SESSION['flash_error'] = $e->getMessage();
}

header("Location: student_dashboard.php");
exit;
