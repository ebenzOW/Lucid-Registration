<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Low-Enrollment Section Cancellation Processor
 *
 * Atomically cancels an active upcoming-semester section with < 5 enrolled students
 * inside the final 10-day pre-semester window, notifies enrolled students via
 * STUDENT_ENROLLMENT_NOTICES, audits changes, clears ENROLLMENT/ATTENDANCE,
 * and dispatches non-@lucid.edu cancellation emails post-commit.
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/auth_helpers.php';
require_once __DIR__ . '/../includes/enrollment_helpers.php';
require_once __DIR__ . '/../includes/audit_helpers.php';
require_once __DIR__ . '/../email_functions.php';

$admin_id = (int)$userID;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: cancel_sections.php");
    exit;
}

$inTransaction = false;

try {
    requireAdminWriteAccess();
    requireValidCsrfToken('admin_cancel_section_csrf');

    $crn = filter_var($_POST['crn'] ?? null, FILTER_VALIDATE_INT);
    if (!$crn || $crn <= 0) {
        throw new Exception("Valid section CRN is required.");
    }

    $rawReason = trim((string)($_POST['admin_reason'] ?? ''));
    $noticeReason = ($rawReason !== '')
        ? substr($rawReason, 0, 255)
        : 'Section cancelled prior to semester start due to low enrollment (< 5 students).';

    $conn->begin_transaction();
    $inTransaction = true;

    // 1. Lock COURSE_SECTIONS row joined to COURSES and SEMESTER
    $secStmt = $conn->prepare("
        SELECT cs.CRN, cs.Course_ID, cs.Section_Number, cs.Semester_ID, cs.Available_seats,
               COALESCE(cs.Status, 'Active') AS Status,
               c.Course_Name,
               s.Semester_Name, s.Semester_Year, s.Start_Date,
               (s.Start_Date > CURRENT_DATE()) AS is_upcoming,
               (CURRENT_DATE() >= DATE_SUB(s.Start_Date, INTERVAL 10 DAY) AND CURRENT_DATE() < s.Start_Date) AS in_cancel_window
        FROM COURSE_SECTIONS cs
        JOIN COURSES c ON cs.Course_ID = c.Course_ID
        JOIN SEMESTER s ON cs.Semester_ID = s.Semester_ID
        WHERE cs.CRN = ?
        FOR UPDATE
    ");
    $secStmt->bind_param("i", $crn);
    $secStmt->execute();
    $sec = $secStmt->get_result()->fetch_assoc();
    $secStmt->close();

    if (!$sec) {
        throw new Exception("Course section CRN {$crn} was not found.");
    }
    if (($sec['Status'] ?? 'Active') !== 'Active') {
        throw new Exception("Course section CRN {$crn} cannot be cancelled because its status is '{$sec['Status']}'.");
    }
    if (empty($sec['is_upcoming'])) {
        throw new Exception("Sections belonging to active or past semesters cannot be cancelled.");
    }
    if (empty($sec['in_cancel_window'])) {
        throw new Exception("CRN {$crn} is outside the final 10-day pre-semester cancellation window (starts {$sec['Start_Date']}).");
    }

    // 2. Lock enrolled students for this section
    $enrStmt = $conn->prepare("
        SELECT e.Student_ID, u.User_FName, u.User_LName, l.User_Email
        FROM ENROLLMENT e
        JOIN `USER` u ON e.Student_ID = u.User_ID
        LEFT JOIN LOGIN l ON u.User_ID = l.User_ID
        WHERE e.CRN = ?
        FOR UPDATE
    ");
    $enrStmt->bind_param("i", $crn);
    $enrStmt->execute();
    $enrolledStudents = $enrStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $enrStmt->close();

    $enrolledCount = count($enrolledStudents);
    if ($enrolledCount >= 5) {
        throw new Exception("CRN {$crn} has {$enrolledCount} enrolled students; only sections with fewer than 5 enrolled students can be cancelled.");
    }

    // 3. Mark section Cancelled and restore seats
    $updStmt = $conn->prepare("
        UPDATE COURSE_SECTIONS
        SET Status = 'Cancelled', Available_seats = Available_seats + ?
        WHERE CRN = ?
    ");
    $updStmt->bind_param("ii", $enrolledCount, $crn);
    $updStmt->execute();
    $updStmt->close();

    // 4. Create student dashboard notices and USER_UPDATE_LOG records
    foreach ($enrolledStudents as $stu) {
        $sid = (int)$stu['Student_ID'];
        createStudentEnrollmentNotice($conn, $sid, $crn, 'Section Cancelled', $admin_id, $noticeReason);
        logUserUpdate($conn, $admin_id, $sid, "Section Cancelled (CRN {$crn})");
    }

    // 5. Delete ATTENDANCE first, then ENROLLMENT for this CRN
    $attDel = $conn->prepare("DELETE FROM ATTENDANCE WHERE CRN = ?");
    $attDel->bind_param("i", $crn);
    $attDel->execute();
    $attDel->close();

    $enrDel = $conn->prepare("DELETE FROM ENROLLMENT WHERE CRN = ?");
    $enrDel->bind_param("i", $crn);
    $enrDel->execute();
    $enrDel->close();

    // 6. Log to ADMIN_ACTIVITY_LOG
    $courseId = (string)$sec['Course_ID'];
    $secNum   = (string)$sec['Section_Number'];
    $semLabel = trim($sec['Semester_Name'] . ' ' . $sec['Semester_Year']);
    logAdminActivity(
        $conn,
        $admin_id,
        'Course Section',
        $crn,
        'Cancel',
        "Cancelled {$courseId} Sec {$secNum} ({$semLabel}, {$enrolledCount} student(s) notified): {$noticeReason}"
    );

    $conn->commit();
    $inTransaction = false;

    // 7. Post-commit email dispatch (skip synthetic @lucid.edu seed addresses)
    $sectionInfo = [
        'CRN'            => $crn,
        'Course_ID'      => $courseId,
        'Course_Name'    => (string)$sec['Course_Name'],
        'Section_Number' => $secNum,
        'Semester_Name'  => (string)$sec['Semester_Name'],
        'Semester_Year'  => (string)$sec['Semester_Year'],
        'Semester_Label' => $semLabel,
    ];

    $emailsSent = 0;
    foreach ($enrolledStudents as $stu) {
        $email = trim((string)($stu['User_Email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && !str_ends_with(strtolower($email), '@lucid.edu')) {
            $stuName = trim(($stu['User_FName'] ?? '') . ' ' . ($stu['User_LName'] ?? ''));
            if (sendSectionCancelledEmail($email, $stuName !== '' ? $stuName : 'Student', $sectionInfo, $noticeReason)) {
                $emailsSent++;
            }
        }
    }

    $_SESSION['success_message'] = "Cancelled CRN {$crn} ({$courseId} Sec {$secNum}, {$semLabel}). {$enrolledCount} student dashboard notice(s) posted and {$emailsSent} cancellation email(s) dispatched.";
} catch (Exception $e) {
    if ($inTransaction) {
        $conn->rollback();
        $inTransaction = false;
    }
    $_SESSION['error_message'] = $e->getMessage();
}

header("Location: cancel_sections.php");
exit;
