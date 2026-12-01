<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Process Faculty Grade Change Requests
 *
 * Atomically approves or rejects post-deadline grade change requests, updates
 * ENROLLMENT, creates a student dashboard notice ('Grade Changed'), logs to
 * USER_UPDATE_LOG and ADMIN_ACTIVITY_LOG, and triggers prerequisite auto-drop
 * checks only when an approved Final grade falls below the passing threshold.
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/auth_helpers.php';
require_once __DIR__ . '/../includes/audit_helpers.php';
require_once __DIR__ . '/../includes/enrollment_helpers.php';
require_once __DIR__ . '/../includes/student_helpers.php';

$admin_id = (int)$userID;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: manage_change_requests.php?tab=grade_requests");
    exit;
}

$request_id  = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
$decision    = trim((string)($_POST['decision'] ?? ''));
$admin_notes = trim((string)($_POST['admin_notes'] ?? ''));
$inTransaction = false;

try {
    requireAdminWriteAccess();

    if (!$request_id || $request_id <= 0 || !in_array($decision, ['approve', 'reject'], true)) {
        throw new Exception("Invalid grade change request ID or decision specified.");
    }

    $notesDb = ($admin_notes !== '') ? substr($admin_notes, 0, 255) : null;

    $conn->begin_transaction();
    $inTransaction = true;

    // 1. Lock GRADE_CHANGE_REQUESTS row
    $reqStmt = $conn->prepare("
        SELECT g.Request_ID, g.CRN, g.Student_ID, g.Faculty_ID, g.Grade_Type,
               g.Old_Grade, g.Requested_Grade, g.Request_Reason, g.Request_Status,
               cs.Course_ID, cs.Section_Number
        FROM GRADE_CHANGE_REQUESTS g
        JOIN COURSE_SECTIONS cs ON g.CRN = cs.CRN
        WHERE g.Request_ID = ?
        FOR UPDATE
    ");
    $reqStmt->bind_param("i", $request_id);
    $reqStmt->execute();
    $req = $reqStmt->get_result()->fetch_assoc();
    $reqStmt->close();

    if (!$req) {
        throw new Exception("Grade change request (#{$request_id}) was not found.");
    }
    if ($req['Request_Status'] !== 'Pending') {
        throw new Exception("Grade change request (#{$request_id}) has already been processed ({$req['Request_Status']}).");
    }

    $crn            = (int)$req['CRN'];
    $studentId      = (int)$req['Student_ID'];
    $facultyId      = (int)$req['Faculty_ID'];
    $gradeType      = (string)$req['Grade_Type'];
    $requestedGrade = (string)$req['Requested_Grade'];
    $courseId       = (string)$req['Course_ID'];
    $oldLabel       = ($req['Old_Grade'] !== null && trim((string)$req['Old_Grade']) !== '')
        ? trim((string)$req['Old_Grade'])
        : 'Ungraded';

    if ($decision === 'reject') {
        $rejStmt = $conn->prepare("
            UPDATE GRADE_CHANGE_REQUESTS
            SET Request_Status = 'Rejected',
                Reviewed_By = ?,
                Reviewed_At = CURRENT_TIMESTAMP,
                Admin_Notes = ?
            WHERE Request_ID = ?
        ");
        $rejStmt->bind_param("isi", $admin_id, $notesDb, $request_id);
        $rejStmt->execute();
        $rejStmt->close();

        $rejDetails = "Rejected {$gradeType} grade change request for Student #{$studentId} in {$courseId} (CRN {$crn}): {$oldLabel} -> {$requestedGrade}";
        if ($notesDb !== null) {
            $rejDetails .= " (Notes: {$notesDb})";
        }
        logAdminActivity($conn, $admin_id, 'Grade Request', $request_id, 'Reject', $rejDetails);

        $conn->commit();
        $inTransaction = false;

        $_SESSION['success_message'] = "Grade change request (#{$request_id}) for Student #{$studentId} ({$courseId}, {$gradeType}) has been rejected.";
        header("Location: manage_change_requests.php?tab=grade_requests");
        exit;
    }

    // 2. Decision === 'approve': Lock target ENROLLMENT row
    $enrStmt = $conn->prepare("
        SELECT Midterm_Grade, Final_Grade, Grade
        FROM ENROLLMENT
        WHERE CRN = ? AND Student_ID = ?
        FOR UPDATE
    ");
    $enrStmt->bind_param("ii", $crn, $studentId);
    $enrStmt->execute();
    $enrRow = $enrStmt->get_result()->fetch_assoc();
    $enrStmt->close();

    if (!$enrRow) {
        throw new Exception("Cannot approve Request #{$request_id}: Student #{$studentId} is no longer enrolled in CRN {$crn}.");
    }

    // 3. Apply grade update
    if ($gradeType === 'Midterm') {
        $updEnr = $conn->prepare("UPDATE ENROLLMENT SET Midterm_Grade = ? WHERE CRN = ? AND Student_ID = ?");
        $updEnr->bind_param("sii", $requestedGrade, $crn, $studentId);
        $updEnr->execute();
        $updEnr->close();
    } else {
        $updEnr = $conn->prepare("UPDATE ENROLLMENT SET Final_Grade = ?, Grade = ? WHERE CRN = ? AND Student_ID = ?");
        $updEnr->bind_param("ssii", $requestedGrade, $requestedGrade, $crn, $studentId);
        $updEnr->execute();
        $updEnr->close();

        $updHist = $conn->prepare("UPDATE STUDENT_HISTORY SET Grade = ? WHERE Student_ID = ? AND CRN = ?");
        $updHist->bind_param("sii", $requestedGrade, $studentId, $crn);
        $updHist->execute();
        $updHist->close();

        $transcriptData = getStudentTranscriptData($conn, $studentId);
        $updatedCredits = (int)($transcriptData['level_credits_earned'] ?? 0);
        $updStuCredits = $conn->prepare("UPDATE STUDENT SET Credits_Earned = ? WHERE Student_ID = ?");
        $updStuCredits->bind_param("ii", $updatedCredits, $studentId);
        $updStuCredits->execute();
        $updStuCredits->close();
    }

    // 4. Mark request Approved
    $appStmt = $conn->prepare("
        UPDATE GRADE_CHANGE_REQUESTS
        SET Request_Status = 'Approved',
            Reviewed_By = ?,
            Reviewed_At = CURRENT_TIMESTAMP,
            Admin_Notes = ?
        WHERE Request_ID = ?
    ");
    $appStmt->bind_param("isi", $admin_id, $notesDb, $request_id);
    $appStmt->execute();
    $appStmt->close();

    // 5. Notify student & record audit entries
    createStudentEnrollmentNotice(
        $conn,
        $studentId,
        $crn,
        'Grade Changed',
        $admin_id,
        "Your {$gradeType} grade was updated from {$oldLabel} to {$requestedGrade}."
    );
    logUserUpdate($conn, $admin_id, $studentId, "Grade Changed ({$gradeType}): {$oldLabel} -> {$requestedGrade}");

    $appDetails = "Approved {$gradeType} grade change for Student #{$studentId} in {$courseId} (CRN {$crn}, Faculty #{$facultyId}): {$oldLabel} -> {$requestedGrade}";
    if ($notesDb !== null) {
        $appDetails .= " (Notes: {$notesDb})";
    }
    logAdminActivity($conn, $admin_id, 'Grade Request', $request_id, 'Approve', $appDetails);

    $conn->commit();
    $inTransaction = false;

    $successMsg = "Approved Grade Request (#{$request_id}) for Student #{$studentId} in {$courseId} (CRN {$crn}): {$gradeType} grade updated from {$oldLabel} to {$requestedGrade}.";

    // 6. Conditional prerequisite auto-drop (ONLY when Final grade falls below dynamic passing threshold)
    if ($gradeType === 'Final') {
        $req = getRequiredPassingGradeForStudentCourse($conn, $studentId, $courseId);
        $newPt = getGradePoint($requestedGrade);
        if ($newPt !== null && $newPt < $req['points']) {
            $droppedNotices = checkAndEnforceFailedPrerequisites($conn, $studentId);
            if (!empty($droppedNotices)) {
                $successMsg .= " Prerequisite enforcement triggered (" . count($droppedNotices) . " downstream enrollment(s) auto-dropped): " . implode(' ', $droppedNotices);
            }
        }
    }

    $_SESSION['success_message'] = $successMsg;
} catch (Exception $e) {
    if ($inTransaction) {
        $conn->rollback();
        $inTransaction = false;
    }
    $_SESSION['error_message'] = $e->getMessage();
}

header("Location: manage_change_requests.php?tab=grade_requests");
exit;
