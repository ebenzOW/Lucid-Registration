<?php
/**
 * Lucid University Course Registration System
 * Admin Course Catalog & Prerequisite POST Processor
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/auth_helpers.php';
require_once __DIR__ . '/../includes/schedule_helpers.php';
require_once __DIR__ . '/../includes/audit_helpers.php';

$admin_id = (int)$userID;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['error_message'] = "Invalid request method.";
    header("Location: manage_courses.php");
    exit;
}

$action = $_POST['action'] ?? '';
$inTransaction = false;

/**
 * Count active/historical references to a catalog course across schedule, history, requirements, and prerequisites.
 */
function getCourseUsageCounts(mysqli $conn, string $courseId): array {
    $stmt = $conn->prepare("
        SELECT
            (SELECT COUNT(*) FROM COURSE_SECTIONS WHERE Course_ID = ?) AS sections,
            (SELECT COUNT(*) FROM STUDENT_HISTORY WHERE Course_ID = ?) AS student_history,
            (SELECT COUNT(*) FROM FACULTY_HISTORY WHERE Course_ID = ?) AS faculty_history,
            (SELECT COUNT(*) FROM MAJOR_REQUIREMENTS WHERE Course_ID = ?) AS major_req,
            (SELECT COUNT(*) FROM MINOR_REQUIREMENTS WHERE Course_ID = ?) AS minor_req,
            (SELECT COUNT(*) FROM COURSE_PREREQUISITE WHERE Prerequisite_Course_ID = ?) AS dependent_prereq
    ");
    $stmt->bind_param("ssssss", $courseId, $courseId, $courseId, $courseId, $courseId, $courseId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return [
        'sections'         => (int)($row['sections'] ?? 0),
        'student_history'  => (int)($row['student_history'] ?? 0),
        'faculty_history'  => (int)($row['faculty_history'] ?? 0),
        'major_req'        => (int)($row['major_req'] ?? 0),
        'minor_req'        => (int)($row['minor_req'] ?? 0),
        'dependent_prereq' => (int)($row['dependent_prereq'] ?? 0),
    ];
}

try {
    // Enforce Security Level >= 2
    requireAdminWriteAccess();

    $conn->begin_transaction();
    $inTransaction = true;

    if ($action === 'create_course') {
        $course_number      = filter_var($_POST['course_number'] ?? null, FILTER_VALIDATE_INT);
        $course_name        = trim($_POST['course_name'] ?? '');
        $course_type        = trim($_POST['course_type'] ?? '');
        $course_credits     = filter_var($_POST['course_credits'] ?? null, FILTER_VALIDATE_INT);
        $department_id      = filter_var($_POST['department_id'] ?? null, FILTER_VALIDATE_INT);
        $course_description = trim($_POST['course_description'] ?? '');
        $prerequisite_ids   = $_POST['prerequisite_ids'] ?? [];

        // 1. Validation
        if (empty($course_name) || strlen($course_name) > 100) {
            throw new Exception("Course Name is required and must not exceed 100 characters.");
        }

        if (!in_array($course_type, ['Undergraduate', 'Graduate'], true)) {
            throw new Exception("Course Type must be either Undergraduate or Graduate.");
        }

        if ($course_type === 'Undergraduate') {
            if ($course_number === false || $course_number === null || $course_number < 100 || $course_number > 499) {
                throw new Exception("Undergraduate course numbers must be a 3-digit integer between 100 and 499.");
            }
        } else {
            if ($course_number === false || $course_number === null || $course_number < 500 || $course_number > 999) {
                throw new Exception("Graduate course numbers must be a 3-digit integer between 500 and 999.");
            }
        }

        if (!$course_credits || $course_credits < 1 || $course_credits > 6) {
            throw new Exception("Course Credits must be between 1 and 6.");
        }

        if (!$department_id || $department_id <= 0) {
            throw new Exception("Please select a valid Department.");
        }

        // Lock department and construct Course_ID strictly server-side from Course_Prefix + 3-digit number
        $dStmt = $conn->prepare("SELECT Department_ID, Course_Prefix FROM DEPARTMENT WHERE Department_ID = ? FOR UPDATE");
        $dStmt->bind_param("i", $department_id);
        $dStmt->execute();
        $deptFound = $dStmt->get_result()->fetch_assoc();
        $dStmt->close();
        if (!$deptFound) {
            throw new Exception("The selected Department does not exist.");
        }

        $deptPrefix = strtoupper(trim((string)($deptFound['Course_Prefix'] ?? '')));
        if (!preg_match('/^[A-Z]{2,5}$/', $deptPrefix)) {
            throw new Exception("The selected Department does not have a valid Course Prefix configured.");
        }

        $course_id = $deptPrefix . $course_number;
        if (strlen($course_id) > 15) {
            throw new Exception("Generated Course ID '{$course_id}' exceeds maximum length.");
        }

        // Verify Course_ID uniqueness
        $chkStmt = $conn->prepare("SELECT Course_ID FROM COURSES WHERE Course_ID = ? FOR UPDATE");
        $chkStmt->bind_param("s", $course_id);
        $chkStmt->execute();
        $exists = $chkStmt->get_result()->fetch_assoc();
        $chkStmt->close();
        if ($exists) {
            throw new Exception("Course ID '{$course_id}' already exists in the course catalog.");
        }

        // 2. Prerequisite validations
        $cleanPrereqs = validateCoursePrerequisites($conn, $course_id, $course_type, $course_number, $prerequisite_ids, false);

        // 3. Insert Course
        $ins = $conn->prepare("
            INSERT INTO COURSES (Course_ID, Course_Type, Course_Name, Course_Description, Course_Credits, Department_ID)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $ins->bind_param("ssssii", $course_id, $course_type, $course_name, $course_description, $course_credits, $department_id);
        $ins->execute();
        $ins->close();

        // 4. Insert Prerequisites
        if (!empty($cleanPrereqs)) {
            $pIns = $conn->prepare("INSERT INTO COURSE_PREREQUISITE (Prerequisite_Course_ID, Course_ID) VALUES (?, ?)");
            foreach ($cleanPrereqs as $pid) {
                $pIns->bind_param("ss", $pid, $course_id);
                $pIns->execute();
            }
            $pIns->close();
        }

        logAdminActivity(
            $conn,
            $admin_id,
            'Course',
            $course_id,
            'Create',
            "{$course_name} ({$course_type}, {$course_credits} cr, " . count($cleanPrereqs) . " prereq(s))"
        );

        $conn->commit();
        $inTransaction = false;
        $_SESSION['success_message'] = "Course {$course_id} ({$course_name}) was successfully created with " . count($cleanPrereqs) . " prerequisite(s).";

    } elseif ($action === 'update_course') {
        $course_id          = strtoupper(trim($_POST['course_id'] ?? ''));
        $course_name        = trim($_POST['course_name'] ?? '');
        $course_credits     = filter_var($_POST['course_credits'] ?? null, FILTER_VALIDATE_INT);
        $course_description = trim($_POST['course_description'] ?? '');
        $prerequisite_ids   = $_POST['prerequisite_ids'] ?? [];

        if (empty($course_id)) {
            throw new Exception("Invalid Course ID provided for update.");
        }

        // Lock existing course row; Department_ID and Course_Type remain immutable
        $verStmt = $conn->prepare("SELECT Course_ID, Course_Type, Course_Credits, Department_ID FROM COURSES WHERE Course_ID = ? FOR UPDATE");
        $verStmt->bind_param("s", $course_id);
        $verStmt->execute();
        $courseFound = $verStmt->get_result()->fetch_assoc();
        $verStmt->close();
        if (!$courseFound) {
            throw new Exception("Course '{$course_id}' was not found in the course catalog.");
        }

        $course_type     = (string)$courseFound['Course_Type'];
        $existingCredits = (int)$courseFound['Course_Credits'];
        $department_id   = (int)$courseFound['Department_ID'];
        $currentCourseNum = extractCourseNumber($course_id);

        // Validate mutable inputs
        if (empty($course_name) || strlen($course_name) > 100) {
            throw new Exception("Course Name is required and must not exceed 100 characters.");
        }

        $usage = getCourseUsageCounts($conn, $course_id);
        $isCourseInUse = (
            $usage['sections']
            + $usage['student_history']
            + $usage['faculty_history']
            + $usage['major_req']
            + $usage['minor_req']
        ) > 0;

        if ($isCourseInUse) {
            if ($course_credits === false || $course_credits === null || (int)$course_credits !== $existingCredits) {
                throw new Exception("Cannot modify credits for course '{$course_id}' because it has active or historical records.");
            }

            $upd = $conn->prepare("
                UPDATE COURSES
                SET Course_Name = ?, Course_Description = ?
                WHERE Course_ID = ?
            ");
            $upd->bind_param("sss", $course_name, $course_description, $course_id);
            $upd->execute();
            $upd->close();

            logAdminActivity(
                $conn,
                $admin_id,
                'Course',
                $course_id,
                'Update',
                "{$course_name} ({$course_type}, {$existingCredits} cr; name/description updated while credits & prereqs locked)"
            );

            $conn->commit();
            $inTransaction = false;
            $_SESSION['success_message'] = "Course {$course_id} name and description updated (credits and prerequisites remain locked due to existing records).";
        } else {
            if (!$course_credits || $course_credits < 1 || $course_credits > 6) {
                throw new Exception("Course Credits must be between 1 and 6.");
            }

            // Prerequisite validations
            $cleanPrereqs = validateCoursePrerequisites($conn, $course_id, $course_type, $currentCourseNum, $prerequisite_ids, true);

            // Update mutable course attributes only (Department_ID & Course_Type remain immutable)
            $upd = $conn->prepare("
                UPDATE COURSES
                SET Course_Name = ?, Course_Description = ?, Course_Credits = ?
                WHERE Course_ID = ?
            ");
            $upd->bind_param("ssis", $course_name, $course_description, $course_credits, $course_id);
            $upd->execute();
            $upd->close();

            // Delete existing prerequisites for this course and re-insert
            $delP = $conn->prepare("DELETE FROM COURSE_PREREQUISITE WHERE Course_ID = ?");
            $delP->bind_param("s", $course_id);
            $delP->execute();
            $delP->close();

            if (!empty($cleanPrereqs)) {
                $insP = $conn->prepare("INSERT INTO COURSE_PREREQUISITE (Prerequisite_Course_ID, Course_ID) VALUES (?, ?)");
                foreach ($cleanPrereqs as $pid) {
                    $insP->bind_param("ss", $pid, $course_id);
                    $insP->execute();
                }
                $insP->close();
            }

            logAdminActivity(
                $conn,
                $admin_id,
                'Course',
                $course_id,
                'Update',
                "{$course_name} ({$course_type}, {$course_credits} cr, " . count($cleanPrereqs) . " prereq(s))"
            );

            $conn->commit();
            $inTransaction = false;
            $_SESSION['success_message'] = "Course {$course_id} was successfully updated with " . count($cleanPrereqs) . " prerequisite(s).";
        }

    } elseif ($action === 'delete_course') {
        $course_id = strtoupper(trim($_POST['course_id'] ?? ''));
        if (empty($course_id)) {
            throw new Exception("Invalid Course ID specified for deletion.");
        }

        // Verify course exists
        $verStmt = $conn->prepare("SELECT Course_ID FROM COURSES WHERE Course_ID = ? FOR UPDATE");
        $verStmt->bind_param("s", $course_id);
        $verStmt->execute();
        $courseFound = $verStmt->get_result()->fetch_assoc();
        $verStmt->close();
        if (!$courseFound) {
            throw new Exception("Course '{$course_id}' was not found in the course catalog.");
        }

        $usage = getCourseUsageCounts($conn, $course_id);

        if ($usage['sections'] > 0) {
            throw new Exception("Cannot delete course '{$course_id}': {$usage['sections']} active or historical course section(s) exist for this course in the master schedule.");
        }
        if ($usage['student_history'] > 0) {
            throw new Exception("Cannot delete course '{$course_id}': {$usage['student_history']} student historical transcript grade record(s) reference this course.");
        }
        if ($usage['major_req'] > 0) {
            throw new Exception("Cannot delete course '{$course_id}': It is currently configured as a graduation requirement for {$usage['major_req']} academic major(s).");
        }
        if ($usage['minor_req'] > 0) {
            throw new Exception("Cannot delete course '{$course_id}': It is currently configured as a requirement for {$usage['minor_req']} academic minor(s).");
        }
        if ($usage['faculty_history'] > 0) {
            throw new Exception("Cannot delete course '{$course_id}': {$usage['faculty_history']} faculty teaching history record(s) reference this course.");
        }
        if ($usage['dependent_prereq'] > 0) {
            throw new Exception("Cannot delete course '{$course_id}': {$usage['dependent_prereq']} other course(s) require it as a prerequisite.");
        }

        // Remove only this course's outgoing prerequisites, then delete from COURSES
        $delPrereqs = $conn->prepare("DELETE FROM COURSE_PREREQUISITE WHERE Course_ID = ?");
        $delPrereqs->bind_param("s", $course_id);
        $delPrereqs->execute();
        $delPrereqs->close();

        // Delete from COURSES
        $delC = $conn->prepare("DELETE FROM COURSES WHERE Course_ID = ?");
        $delC->bind_param("s", $course_id);
        $delC->execute();
        $delC->close();

        logAdminActivity($conn, $admin_id, 'Course', $course_id, 'Delete', "Deleted course {$course_id} from catalog");

        $conn->commit();
        $inTransaction = false;
        $_SESSION['success_message'] = "Course '{$course_id}' was successfully deleted from the catalog.";

    } else {
        throw new Exception("Unrecognized action requested.");
    }

} catch (Exception $e) {
    if ($inTransaction) {
        $conn->rollback();
    }
    $_SESSION['error_message'] = $e->getMessage();
}

header("Location: manage_courses.php");
exit;

