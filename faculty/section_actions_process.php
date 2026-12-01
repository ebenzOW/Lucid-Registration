<?php
/**
 * Lucid University Course Registration System
 * Faculty Section Actions Process (Midterm Grades, Final Grades, Attendance)
 */

require_once 'faculty_guard.php';
$faculty_id = (int)$userID;

require_once '../db_connect.php';
require_once __DIR__ . '/../includes/schedule_helpers.php';
require_once __DIR__ . '/../includes/student_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: faculty_dashboard.php");
    exit;
}

$crn = isset($_POST['crn']) ? (int)$_POST['crn'] : 0;
$action = $_POST['action'] ?? '';
$returnTab = in_array($_POST['return_tab'] ?? '', ['roster', 'attendance', 'grades'], true) ? $_POST['return_tab'] : 'roster';

if ($crn <= 0) {
    $_SESSION['error_message'] = "Invalid section requested.";
    header("Location: faculty_dashboard.php");
    exit;
}

$currentSemId = getCurrentSemesterId($conn);

// Verify section belongs to logged-in faculty, is Current Semester, and is not Past or Cancelled
$sec = null;
if ($currentSemId !== null) {
    $secStmt = $conn->prepare("
        SELECT cs.CRN, cs.Course_ID, cs.Semester_ID, cs.Status, ir.Date_Of_Midterm_Grade_Recording, ir.Date_Of_Final_Grades_Recording
        FROM COURSE_SECTIONS cs
        JOIN INFORMATION_RELATION ir ON cs.Semester_ID = ir.Semester_ID
        WHERE cs.CRN = ? AND cs.Faculty_ID = ? AND cs.Semester_ID = ?
          AND COALESCE(cs.Status, 'Active') NOT IN ('Past', 'Cancelled')
    ");
    $secStmt->bind_param("iii", $crn, $faculty_id, $currentSemId);
    $secStmt->execute();
    $sec = $secStmt->get_result()->fetch_assoc();
    $secStmt->close();
}

if (!$sec) {
    $_SESSION['error_message'] = "Unauthorized or section not eligible for grading/attendance.";
    header("Location: faculty_dashboard.php");
    exit;
}

$allowedGrades = ['', 'A', 'A-', 'B+', 'B', 'B-', 'C+', 'C', 'C-', 'D+', 'D', 'F'];
$inTransaction = false;

try {
    switch ($action) {
        case 'submit_midterm':
            if (!isWithinGradeWindow($sec['Date_Of_Midterm_Grade_Recording'], 72)) {
                $_SESSION['error_message'] = "Can not submit grades outside of time-window.";
                header("Location: faculty_dashboard.php?roster_crn={$crn}&tab=grades#section-workspace");
                exit;
            }

            $conn->begin_transaction();
            $inTransaction = true;

            // Lock enrolled rows for this section
            $lockStmt = $conn->prepare("SELECT Student_ID FROM ENROLLMENT WHERE CRN = ? FOR UPDATE");
            $lockStmt->bind_param("i", $crn);
            $lockStmt->execute();
            $enrolledRes = $lockStmt->get_result();
            $enrolledStudents = [];
            while ($r = $enrolledRes->fetch_assoc()) {
                $enrolledStudents[] = (int)$r['Student_ID'];
            }
            $lockStmt->close();

            $submittedGrades = $_POST['midterm_grades'] ?? [];
            $updateStmt = $conn->prepare("UPDATE ENROLLMENT SET Midterm_Grade = ? WHERE CRN = ? AND Student_ID = ?");

            foreach ($enrolledStudents as $sid) {
                if (isset($submittedGrades[$sid])) {
                    $gradeVal = trim((string)$submittedGrades[$sid]);
                    if (in_array($gradeVal, $allowedGrades, true)) {
                        $gradeParam = ($gradeVal === '') ? null : $gradeVal;
                        $updateStmt->bind_param("sii", $gradeParam, $crn, $sid);
                        $updateStmt->execute();
                    }
                }
            }
            $updateStmt->close();

            $conn->commit();
            $inTransaction = false;
            $_SESSION['success_message'] = "Midterm grades submitted successfully.";
            header("Location: faculty_dashboard.php?roster_crn={$crn}&tab=grades#section-workspace");
            exit;

        case 'submit_final':
            if (!isWithinGradeWindow($sec['Date_Of_Final_Grades_Recording'], 72)) {
                $_SESSION['error_message'] = "Can not submit grades outside of time-window.";
                header("Location: faculty_dashboard.php?roster_crn={$crn}&tab=grades#section-workspace");
                exit;
            }

            $conn->begin_transaction();
            $inTransaction = true;

            // Lock enrolled rows for this section
            $lockStmt = $conn->prepare("SELECT Student_ID FROM ENROLLMENT WHERE CRN = ? FOR UPDATE");
            $lockStmt->bind_param("i", $crn);
            $lockStmt->execute();
            $enrolledRes = $lockStmt->get_result();
            $enrolledStudents = [];
            while ($r = $enrolledRes->fetch_assoc()) {
                $enrolledStudents[] = (int)$r['Student_ID'];
            }
            $lockStmt->close();

            $submittedFinals = $_POST['final_exam_grades'] ?? $_POST['final_grades'] ?? [];
            $updateGradeStmt = $conn->prepare("UPDATE ENROLLMENT SET Final_Grade = ?, Grade = ? WHERE CRN = ? AND Student_ID = ?");
            $updatedFinalGrades = [];

            foreach ($enrolledStudents as $sid) {
                if (isset($submittedFinals[$sid])) {
                    $gradeVal = trim((string)$submittedFinals[$sid]);
                    if (in_array($gradeVal, $allowedGrades, true)) {
                        $gradeParam = ($gradeVal === '') ? null : $gradeVal;
                        $updateGradeStmt->bind_param("ssii", $gradeParam, $gradeParam, $crn, $sid);
                        $updateGradeStmt->execute();
                        if ($gradeParam !== null) {
                            $updatedFinalGrades[$sid] = $gradeParam;
                        }
                    }
                }
            }
            $updateGradeStmt->close();

            $conn->commit();
            $inTransaction = false;

            $courseId = (string)($sec['Course_ID'] ?? '');
            $autoDropCount = 0;
            if ($courseId !== '') {
                foreach ($updatedFinalGrades as $sid => $gradeVal) {
                    $req = getRequiredPassingGradeForStudentCourse($conn, (int)$sid, $courseId);
                    $pt = getGradePoint($gradeVal);
                    if ($pt !== null && $pt < $req['points']) {
                        $droppedNotices = checkAndEnforceFailedPrerequisites($conn, (int)$sid);
                        $autoDropCount += count($droppedNotices);
                    }
                }
            }

            $_SESSION['success_message'] = "Final grades submitted successfully."
                . ($autoDropCount > 0 ? " Prerequisite enforcement auto-dropped {$autoDropCount} upcoming enrollment(s)." : "");
            header("Location: faculty_dashboard.php?roster_crn={$crn}&tab=grades#section-workspace");
            exit;

        case 'request_grade_change':
            $targetStudentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
            $gradeType = trim((string)($_POST['grade_type'] ?? ''));
            $requestedGrade = strtoupper(trim((string)($_POST['requested_grade'] ?? '')));
            $requestReason = trim((string)($_POST['request_reason'] ?? ''));
            $validFinalGrades = ['A', 'A-', 'B+', 'B', 'B-', 'C+', 'C', 'C-', 'D+', 'D', 'F'];

            if (!$targetStudentId || $targetStudentId <= 0) {
                throw new Exception("Valid student ID is required.");
            }
            if (!in_array($gradeType, ['Midterm', 'Final'], true)) {
                throw new Exception("Grade type must be Midterm or Final.");
            }
            if (!in_array($requestedGrade, $validFinalGrades, true)) {
                throw new Exception("Please select a valid requested letter grade.");
            }
            if ($requestReason === '' || strlen($requestReason) > 255) {
                throw new Exception("Please provide a reason for the grade change request (max 255 characters).");
            }

            $windowDate = ($gradeType === 'Midterm')
                ? ($sec['Date_Of_Midterm_Grade_Recording'] ?? null)
                : ($sec['Date_Of_Final_Grades_Recording'] ?? null);

            if (!isGradeWindowExpired($windowDate, 72)) {
                throw new Exception("{$gradeType} grade change requests are only permitted after the 72-hour direct submission window has expired.");
            }
            if (!isBeforeNextSemesterStart($conn, (int)$sec['Semester_ID'])) {
                throw new Exception("Grade change requests are closed because the next semester has already started.");
            }

            $conn->begin_transaction();
            $inTransaction = true;

            $enrStmt = $conn->prepare("
                SELECT Midterm_Grade, Final_Grade, Grade
                FROM ENROLLMENT
                WHERE CRN = ? AND Student_ID = ?
                FOR UPDATE
            ");
            $enrStmt->bind_param("ii", $crn, $targetStudentId);
            $enrStmt->execute();
            $enrRow = $enrStmt->get_result()->fetch_assoc();
            $enrStmt->close();

            if (!$enrRow) {
                throw new Exception("Student #{$targetStudentId} is not enrolled in CRN {$crn}.");
            }

            $pendStmt = $conn->prepare("
                SELECT Request_ID
                FROM GRADE_CHANGE_REQUESTS
                WHERE CRN = ? AND Student_ID = ? AND Grade_Type = ? AND Request_Status = 'Pending'
                FOR UPDATE
            ");
            $pendStmt->bind_param("iis", $crn, $targetStudentId, $gradeType);
            $pendStmt->execute();
            $hasPending = (bool)$pendStmt->get_result()->fetch_row();
            $pendStmt->close();

            if ($hasPending) {
                throw new Exception("A pending {$gradeType} grade change request already exists for Student #{$targetStudentId} in CRN {$crn}.");
            }

            $rawOld = ($gradeType === 'Midterm')
                ? ($enrRow['Midterm_Grade'] ?? '')
                : (!empty($enrRow['Grade']) ? $enrRow['Grade'] : ($enrRow['Final_Grade'] ?? ''));
            $oldGrade = trim((string)$rawOld);
            $oldGradeDb = ($oldGrade === '') ? null : $oldGrade;

            if ($oldGradeDb !== null && strcasecmp($oldGradeDb, $requestedGrade) === 0) {
                throw new Exception("Requested {$gradeType} grade ({$requestedGrade}) is identical to the current recorded grade.");
            }

            $insStmt = $conn->prepare("
                INSERT INTO GRADE_CHANGE_REQUESTS
                    (CRN, Student_ID, Faculty_ID, Grade_Type, Old_Grade, Requested_Grade, Request_Reason, Request_Status, Requested_At)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending', CURRENT_TIMESTAMP)
            ");
            $insStmt->bind_param("iiissss", $crn, $targetStudentId, $faculty_id, $gradeType, $oldGradeDb, $requestedGrade, $requestReason);
            $insStmt->execute();
            $insStmt->close();

            $conn->commit();
            $inTransaction = false;
            $_SESSION['success_message'] = "Submitted {$gradeType} grade change request for Student #{$targetStudentId} (" . ($oldGradeDb ?? 'Ungraded') . " -> {$requestedGrade}).";
            header("Location: faculty_dashboard.php?roster_crn={$crn}&tab=grades#section-workspace");
            exit;

        case 'cancel_grade_request':
            $reqId = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$reqId || $reqId <= 0) {
                throw new Exception("Valid request ID is required.");
            }

            $conn->begin_transaction();
            $inTransaction = true;

            $delStmt = $conn->prepare("
                DELETE FROM GRADE_CHANGE_REQUESTS
                WHERE Request_ID = ? AND Faculty_ID = ? AND CRN = ? AND Request_Status = 'Pending'
            ");
            $delStmt->bind_param("iii", $reqId, $faculty_id, $crn);
            $delStmt->execute();
            $affected = $delStmt->affected_rows;
            $delStmt->close();

            if ($affected !== 1) {
                throw new Exception("Pending grade change request #{$reqId} could not be cancelled (already processed or not found).");
            }

            $conn->commit();
            $inTransaction = false;
            $_SESSION['success_message'] = "Grade change request #{$reqId} has been cancelled.";
            header("Location: faculty_dashboard.php?roster_crn={$crn}&tab=grades#section-workspace");
            exit;

        case 'submit_attendance':
            $meetingMeta = getSectionMeetingDates($conn, $crn);
            if (!$meetingMeta['is_live_now']) {
                $_SESSION['error_message'] = "Cannot submit attendance outside the scheduled class date and time-slot.";
                header("Location: faculty_dashboard.php?roster_crn={$crn}&tab=attendance#section-workspace");
                exit;
            }

            $conn->begin_transaction();
            $inTransaction = true;

            // Lock enrolled rows
            $lockStmt = $conn->prepare("SELECT Student_ID FROM ENROLLMENT WHERE CRN = ? FOR UPDATE");
            $lockStmt->bind_param("i", $crn);
            $lockStmt->execute();
            $enrolledRes = $lockStmt->get_result();
            $enrolledStudents = [];
            while ($r = $enrolledRes->fetch_assoc()) {
                $enrolledStudents[] = (int)$r['Student_ID'];
            }
            $lockStmt->close();

            $presentIds = isset($_POST['present_students']) && is_array($_POST['present_students'])
                ? array_map('intval', $_POST['present_students'])
                : [];

            $today = date('Y-m-d');
            $attStmt = $conn->prepare("
                INSERT INTO ATTENDANCE (CRN, Student_ID, Class_Date, Status)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE Status = VALUES(Status), Recorded_At = CURRENT_TIMESTAMP
            ");

            foreach ($enrolledStudents as $sid) {
                $status = in_array($sid, $presentIds, true) ? 'Present' : 'Absent';
                $attStmt->bind_param("iiss", $crn, $sid, $today, $status);
                $attStmt->execute();
            }
            $attStmt->close();

            $conn->commit();
            $inTransaction = false;
            $_SESSION['success_message'] = "Attendance submission successful";
            header("Location: faculty_dashboard.php?roster_crn={$crn}&tab=attendance#section-workspace");
            exit;

        default:
            $_SESSION['error_message'] = "Unrecognized action requested.";
            header("Location: faculty_dashboard.php?roster_crn={$crn}&tab={$returnTab}#section-workspace");
            exit;
    }
} catch (Exception $e) {
    if ($inTransaction) {
        $conn->rollback();
        $inTransaction = false;
    }
    $_SESSION['error_message'] = "Transaction error: " . $e->getMessage();
    header("Location: faculty_dashboard.php?roster_crn={$crn}&tab={$returnTab}#section-workspace");
    exit;
}
