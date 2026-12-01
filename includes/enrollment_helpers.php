<?php
/**
 * Lucid University - Shared Student Enrollment & Notice Helpers
 *
 * Single source of truth for student self-service and administrator enrollment actions.
 * Enforces identical academic, hold, prerequisite, credit, seat, and time-overlap rules
 * with zero administrator overrides.
 */

require_once __DIR__ . '/schedule_helpers.php';
require_once __DIR__ . '/audit_helpers.php';
require_once __DIR__ . '/student_helpers.php';

/**
 * Record an unread enrollment or section cancellation notice for a student's dashboard.
 */
function createStudentEnrollmentNotice(
    mysqli $conn,
    int $studentId,
    int $crn,
    string $actionType,
    ?int $adminId = null,
    ?string $reason = null
): void {
    if (!in_array($actionType, ['Added', 'Dropped', 'Section Cancelled', 'Grade Changed'], true)) {
        throw new InvalidArgumentException("Invalid notice Action_Type: {$actionType}");
    }

    $cleanReason = null;
    if ($reason !== null) {
        $trimmed = trim($reason);
        if ($trimmed !== '') {
            $cleanReason = substr($trimmed, 0, 255);
        }
    }

    $stmt = $conn->prepare("
        INSERT INTO STUDENT_ENROLLMENT_NOTICES (Student_ID, Admin_ID, CRN, Action_Type, Reason, Is_Read, Created_At)
        VALUES (?, ?, ?, ?, ?, 0, CURRENT_TIMESTAMP)
    ");
    $stmt->bind_param("iiiss", $studentId, $adminId, $crn, $actionType, $cleanReason);
    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new Exception("Failed to record student enrollment notice: " . $err);
    }
    $stmt->close();
}

/**
 * Fetch unread enrollment and section cancellation notices for a student.
 */
function getUnreadStudentEnrollmentNotices(mysqli $conn, int $studentId): array {
    $stmt = $conn->prepare("
        SELECT n.Notice_ID, n.Admin_ID, n.CRN, c.Course_ID, c.Course_Name, cs.Section_Number,
               s.Semester_Name, s.Semester_Year, n.Action_Type, n.Reason, n.Created_At
        FROM STUDENT_ENROLLMENT_NOTICES n
        JOIN COURSE_SECTIONS cs ON n.CRN = cs.CRN
        JOIN COURSES c ON cs.Course_ID = c.Course_ID
        JOIN SEMESTER s ON cs.Semester_ID = s.Semester_ID
        WHERE n.Student_ID = ?
          AND n.Is_Read = 0
        ORDER BY n.Created_At DESC, n.Notice_ID DESC
    ");
    $stmt->bind_param("i", $studentId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Mark one unread notice (or all unread notices when $noticeId is null) as read for a student.
 */
function dismissStudentEnrollmentNotice(mysqli $conn, int $studentId, ?int $noticeId = null): int {
    if ($noticeId !== null) {
        $stmt = $conn->prepare("
            UPDATE STUDENT_ENROLLMENT_NOTICES
            SET Is_Read = 1
            WHERE Student_ID = ? AND Is_Read = 0 AND Notice_ID = ?
        ");
        $stmt->bind_param("ii", $studentId, $noticeId);
    } else {
        $stmt = $conn->prepare("
            UPDATE STUDENT_ENROLLMENT_NOTICES
            SET Is_Read = 1
            WHERE Student_ID = ? AND Is_Read = 0
        ");
        $stmt->bind_param("i", $studentId);
    }
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    return $affected;
}

/**
 * Enroll a student into a course section using full business rules and pessimistic locks.
 * When $adminId !== null, records a student notice plus USER_UPDATE_LOG and ADMIN_ACTIVITY_LOG entries.
 */
function enrollStudentInSection(
    mysqli $conn,
    int $studentId,
    int $crn,
    ?int $adminId = null,
    bool $manageTransaction = true
): array {
    if ($studentId <= 0 || $crn <= 0) {
        throw new Exception("Valid Student ID and CRN are required.");
    }

    $isAdmin = ($adminId !== null);
    $inTransaction = false;

    try {
        if ($manageTransaction) {
            $conn->begin_transaction();
            $inTransaction = true;
        }

        // 1. Lock target section row alongside course, semester, and registration window
        $secStmt = $conn->prepare("
            SELECT cs.CRN, cs.Course_ID, cs.Section_Number, cs.Semester_ID, cs.Available_seats,
                   COALESCE(cs.Status, 'Active') AS Status, cs.Time_Slot_ID,
                   ts.Period_ID, c.Course_Type, c.Course_Credits, c.Course_Name,
                   s.Semester_Name, s.Semester_Year, s.End_Date,
                   ir.Last_Day_Of_Registration,
                   (s.End_Date < CURRENT_DATE()) AS is_past_dates,
                   (ir.Last_Day_Of_Registration IS NOT NULL AND CURRENT_DATE() <= ir.Last_Day_Of_Registration) AS is_reg_open
            FROM COURSE_SECTIONS cs
            JOIN COURSES c ON cs.Course_ID = c.Course_ID
            JOIN TIME_SLOT ts ON cs.Time_Slot_ID = ts.Time_Slot_ID
            JOIN SEMESTER s ON cs.Semester_ID = s.Semester_ID
            LEFT JOIN INFORMATION_RELATION ir ON cs.Semester_ID = ir.Semester_ID
            WHERE cs.CRN = ?
            FOR UPDATE
        ");
        $secStmt->bind_param("i", $crn);
        $secStmt->execute();
        $sec = $secStmt->get_result()->fetch_assoc();
        $secStmt->close();

        if (!$sec) {
            throw new Exception("Course section not found.");
        }

        $semesterId     = (int)$sec['Semester_ID'];
        $courseId       = (string)$sec['Course_ID'];
        $courseName     = (string)$sec['Course_Name'];
        $courseType     = trim((string)$sec['Course_Type']);
        $courseCredits  = (int)$sec['Course_Credits'];
        $timeSlotId     = (int)$sec['Time_Slot_ID'];
        $availableSeats = (int)$sec['Available_seats'];
        $semLabel       = trim($sec['Semester_Name'] . ' ' . $sec['Semester_Year']);

        if (($sec['Status'] ?? 'Active') !== 'Active' || !empty($sec['is_past_dates'])) {
            throw new Exception("This course section is not active for registration.");
        }

        // 2. Enforce open registration deadline (zero override)
        if (empty($sec['is_reg_open'])) {
            throw new Exception("Registration for " . $semLabel . " is currently closed.");
        }

        // 3. Enforce student account holds (zero override)
        $holdStmt = $conn->prepare("
            SELECT h.Hold_Type
            FROM STUDENT_HOLDS sh
            JOIN HOLDS h ON sh.Hold_ID = h.Hold_ID
            WHERE sh.Student_ID = ?
            FOR UPDATE
        ");
        $holdStmt->bind_param("i", $studentId);
        $holdStmt->execute();
        $holdRes = $holdStmt->get_result();
        $activeHolds = [];
        while ($hRow = $holdRes->fetch_assoc()) {
            $activeHolds[] = $hRow['Hold_Type'];
        }
        $holdStmt->close();

        if (!empty($activeHolds)) {
            $prefix = $isAdmin ? "Registration blocked. Student has active account holds: " : "Registration blocked. You have active account holds: ";
            throw new Exception($prefix . implode(', ', $activeHolds) . ".");
        }

        // 4. Enforce seat availability (zero override; never allow < 0)
        if ($availableSeats <= 0) {
            throw new Exception("Course section is full (0 available seats).");
        }

        // 5. Verify student profile & level match (zero override)
        $stuStmt = $conn->prepare("
            SELECT s.Student_Type,
                   COALESCE(u.Undergrad_Type, g.Grad_Type, 'Full-Time') AS Attendance_Type
            FROM STUDENT s
            LEFT JOIN UNDERGRADUATE_STUDENT u ON s.Student_ID = u.Student_ID
            LEFT JOIN GRADUATE_STUDENT g ON s.Student_ID = g.Student_ID
            WHERE s.Student_ID = ?
            FOR UPDATE
        ");
        $stuStmt->bind_param("i", $studentId);
        $stuStmt->execute();
        $studentRow = $stuStmt->get_result()->fetch_assoc();
        $stuStmt->close();

        if (!$studentRow) {
            throw new Exception("Student record not found.");
        }

        $studentType    = trim((string)$studentRow['Student_Type']);
        $attendanceType = trim((string)($studentRow['Attendance_Type'] ?? 'Full-Time'));

        if (strcasecmp($studentType, 'Undergraduate') === 0 && strcasecmp($courseType, 'Graduate') === 0) {
            throw new Exception("Undergraduate students cannot register for graduate courses.");
        }
        if (strcasecmp($studentType, 'Graduate') === 0 && strcasecmp($courseType, 'Undergraduate') === 0) {
            throw new Exception("Graduate students cannot register for undergraduate courses.");
        }

        // 6. Repeat / duplicate / already passed prevention
        $alreadyCrnStmt = $conn->prepare("SELECT 1 FROM ENROLLMENT WHERE CRN = ? AND Student_ID = ? FOR UPDATE");
        $alreadyCrnStmt->bind_param("ii", $crn, $studentId);
        $alreadyCrnStmt->execute();
        $alreadyInCrn = (bool)$alreadyCrnStmt->get_result()->fetch_row();
        $alreadyCrnStmt->close();

        if ($alreadyInCrn) {
            throw new Exception($isAdmin ? "Student is already registered for this section." : "You are already registered for this section.");
        }

        $alreadyCourseStmt = $conn->prepare("
            SELECT cs.CRN
            FROM ENROLLMENT e
            JOIN COURSE_SECTIONS cs ON e.CRN = cs.CRN
            WHERE e.Student_ID = ? AND cs.Course_ID = ? AND cs.Semester_ID = ?
              AND COALESCE(cs.Status, 'Active') <> 'Cancelled'
            LIMIT 1
        ");
        $alreadyCourseStmt->bind_param("isi", $studentId, $courseId, $semesterId);
        $alreadyCourseStmt->execute();
        $alreadyInCourse = $alreadyCourseStmt->get_result()->fetch_assoc();
        $alreadyCourseStmt->close();

        if ($alreadyInCourse) {
            $who = $isAdmin ? "Student is already enrolled" : "You are already enrolled";
            throw new Exception("{$who} in a section of {$courseId} for this semester (CRN: {$alreadyInCourse['CRN']}).");
        }

        $req = getRequiredPassingGradeForStudentCourse($conn, $studentId, $courseId);

        $historyStmt = $conn->prepare("
            SELECT Grade FROM (
                SELECT Grade FROM STUDENT_HISTORY WHERE Student_ID = ? AND Course_ID = ?
                UNION ALL
                SELECT Grade FROM ENROLLMENT e JOIN COURSE_SECTIONS cs ON e.CRN = cs.CRN
                WHERE e.Student_ID = ? AND cs.Course_ID = ? AND e.Grade IS NOT NULL
            ) t
        ");
        $historyStmt->bind_param("isis", $studentId, $courseId, $studentId, $courseId);
        $historyStmt->execute();
        $histRes = $historyStmt->get_result();
        $metRequirementPrior = false;
        while ($hRow = $histRes->fetch_assoc()) {
            $g = (string)($hRow['Grade'] ?? '');
            $pt = getGradePoint($g);
            if (strtoupper(trim($g)) === 'P' || ($pt !== null && $pt >= $req['points'])) {
                $metRequirementPrior = true;
                break;
            }
        }
        $historyStmt->close();

        if ($metRequirementPrior) {
            $who = $isAdmin ? "Student has" : "You have";
            throw new Exception("{$who} already completed and met the minimum required grade ({$req['grade']}) for this course.");
        }

        // 7. Department / Major / Minor curriculum eligibility (zero override)
        $allowedStmt = $conn->prepare("
            SELECT 1
            FROM COURSES c
            WHERE c.Course_ID = ?
            AND (
                c.Department_ID IN (
                    SELECT m.Department_ID
                    FROM STUDENT_MAJORS sm
                    JOIN MAJORS m ON sm.Major_ID = m.Major_ID
                    WHERE sm.Student_ID = ?
                )
                OR c.Department_ID IN (
                    SELECT mn.Department_ID
                    FROM STUDENT_MINORS smn
                    JOIN MINORS mn ON smn.Minor_ID = mn.Minor_ID
                    WHERE smn.Student_ID = ?
                )
                OR c.Course_ID IN (
                    SELECT mr.Course_ID
                    FROM STUDENT_MAJORS sm
                    JOIN MAJOR_REQUIREMENTS mr ON sm.Major_ID = mr.Major_ID
                    WHERE sm.Student_ID = ?
                )
                OR c.Course_ID IN (
                    SELECT mnr.Course_ID
                    FROM STUDENT_MINORS smn
                    JOIN MINOR_REQUIREMENTS mnr ON smn.Minor_ID = mnr.Minor_ID
                    WHERE smn.Student_ID = ?
                )
            )
            LIMIT 1
        ");
        $allowedStmt->bind_param("siiii", $courseId, $studentId, $studentId, $studentId, $studentId);
        $allowedStmt->execute();
        $isAllowed = (bool)$allowedStmt->get_result()->fetch_row();
        $allowedStmt->close();

        if (!$isAllowed) {
            $who = $isAdmin ? "Student may only register for courses" : "You may only register for courses";
            throw new Exception("Registration blocked: {$who} within declared major(s) or minor, or required for their curriculum.");
        }

        // 8. Prerequisites check (historical passing grade or currently in progress)
        $prereqStmt = $conn->prepare("SELECT Prerequisite_Course_ID FROM COURSE_PREREQUISITE WHERE Course_ID = ?");
        $prereqStmt->bind_param("s", $courseId);
        $prereqStmt->execute();
        $prereqRes = $prereqStmt->get_result();
        $prerequisites = [];
        while ($pRow = $prereqRes->fetch_assoc()) {
            $prerequisites[] = $pRow['Prerequisite_Course_ID'];
        }
        $prereqStmt->close();

        if (!empty($prerequisites)) {
            $hCheckStmt = $conn->prepare("
                SELECT Grade FROM (
                    SELECT Grade FROM STUDENT_HISTORY WHERE Student_ID = ? AND Course_ID = ?
                    UNION ALL
                    SELECT Grade FROM ENROLLMENT e JOIN COURSE_SECTIONS cs ON e.CRN = cs.CRN
                    WHERE e.Student_ID = ? AND cs.Course_ID = ? AND e.Grade IS NOT NULL
                ) t
            ");
            $ipCheckStmt = $conn->prepare("
                SELECT 1
                FROM ENROLLMENT e
                JOIN COURSE_SECTIONS cs ON e.CRN = cs.CRN
                WHERE e.Student_ID = ? AND cs.Course_ID = ? AND e.Grade IS NULL
                  AND COALESCE(cs.Status, 'Active') <> 'Cancelled'
                  AND cs.Semester_ID < ?
                LIMIT 1
            ");

            foreach ($prerequisites as $prereqId) {
                $preReq = getRequiredPassingGradeForStudentCourse($conn, $studentId, $prereqId);
                $satisfied = false;

                $hCheckStmt->bind_param("isis", $studentId, $prereqId, $studentId, $prereqId);
                $hCheckStmt->execute();
                $hCheckRes = $hCheckStmt->get_result();
                while ($pGradeRow = $hCheckRes->fetch_assoc()) {
                    $g = (string)($pGradeRow['Grade'] ?? '');
                    $pt = getGradePoint($g);
                    if (strtoupper(trim($g)) === 'P' || ($pt !== null && $pt >= $preReq['points'])) {
                        $satisfied = true;
                        break;
                    }
                }

                if (!$satisfied) {
                    $ipCheckStmt->bind_param("isi", $studentId, $prereqId, $semesterId);
                    $ipCheckStmt->execute();
                    if ($ipCheckStmt->get_result()->num_rows > 0) {
                        $satisfied = true;
                    }
                }

                if (!$satisfied) {
                    $hCheckStmt->close();
                    $ipCheckStmt->close();
                    throw new Exception("Prerequisite not met: {$prereqId} requires a minimum grade of {$preReq['grade']}.");
                }
            }
            $hCheckStmt->close();
            $ipCheckStmt->close();
        }

        // 9. Semester credit cap check (FT <= 16, PT <= 8, zero override)
        $maxAllowed = (strcasecmp($attendanceType, 'Part-Time') === 0) ? 8 : 16;

        $credStmt = $conn->prepare("
            SELECT COALESCE(SUM(c.Course_Credits), 0) AS total_enrolled
            FROM ENROLLMENT e
            JOIN COURSE_SECTIONS cs ON e.CRN = cs.CRN
            JOIN COURSES c ON cs.Course_ID = c.Course_ID
            WHERE e.Student_ID = ? AND cs.Semester_ID = ?
              AND COALESCE(cs.Status, 'Active') <> 'Cancelled'
        ");
        $credStmt->bind_param("ii", $studentId, $semesterId);
        $credStmt->execute();
        $totalEnrolled = (int)($credStmt->get_result()->fetch_assoc()['total_enrolled'] ?? 0);
        $credStmt->close();

        if ($totalEnrolled + $courseCredits > $maxAllowed) {
            throw new Exception("Adding this course exceeds the limit of {$maxAllowed} credits (Current: {$totalEnrolled}, Course: {$courseCredits}).");
        }

        // 10. True-overlap time-slot conflict check (shared Day_ID + overlapping Start/End clock range)
        $conflict = hasStudentTimeConflict($conn, $studentId, $semesterId, $timeSlotId);
        if ($conflict) {
            throw new Exception("Schedule conflict: Overlaps with " . $conflict['Course_Name'] . " (CRN: " . $conflict['CRN'] . ").");
        }

        // 11. Atomic enrollment insert + seat decrement
        $enrollStmt = $conn->prepare("INSERT INTO ENROLLMENT (CRN, Student_ID, Grade) VALUES (?, ?, NULL)");
        $enrollStmt->bind_param("ii", $crn, $studentId);
        $enrollStmt->execute();
        $enrollStmt->close();

        $updateStmt = $conn->prepare("
            UPDATE COURSE_SECTIONS
            SET Available_seats = Available_seats - 1
            WHERE CRN = ? AND Available_seats > 0
        ");
        $updateStmt->bind_param("i", $crn);
        $updateStmt->execute();
        $seatsUpdated = $updateStmt->affected_rows;
        $updateStmt->close();

        if ($seatsUpdated !== 1) {
            throw new Exception("Course section is full (0 available seats).");
        }

        // 12. Admin notice + audit logging inside same transaction
        if ($isAdmin) {
            createStudentEnrollmentNotice($conn, $studentId, $crn, 'Added', $adminId, null);
            logUserUpdate($conn, $adminId, $studentId, 'Enrollment Added');
            logAdminActivity(
                $conn,
                $adminId,
                'Enrollment',
                "{$studentId}:{$crn}",
                'Add',
                "Enrolled student {$studentId} in {$courseId} (CRN {$crn}, {$semLabel})"
            );
        }

        if ($manageTransaction) {
            $conn->commit();
            $inTransaction = false;
        }

        return [
            'crn'            => $crn,
            'course_id'      => $courseId,
            'course_name'    => $courseName,
            'semester_id'    => $semesterId,
            'semester_label' => $semLabel,
        ];
    } catch (Exception $e) {
        if ($manageTransaction && $inTransaction) {
            $conn->rollback();
            $inTransaction = false;
        }
        throw $e;
    }
}

/**
 * Drop a student from an active course section within the academic drop deadline.
 * Atomically deletes ATTENDANCE and ENROLLMENT rows and restores Available_seats.
 * Hold policy matches student/drop_action.php (holds do NOT block course drops).
 */
function dropStudentFromSection(
    mysqli $conn,
    int $studentId,
    int $crn,
    ?int $adminId = null,
    bool $manageTransaction = true
): array {
    if ($studentId <= 0 || $crn <= 0) {
        throw new Exception("Valid Student ID and CRN are required.");
    }

    $isAdmin = ($adminId !== null);
    $inTransaction = false;

    try {
        if ($manageTransaction) {
            $conn->begin_transaction();
            $inTransaction = true;
        }

        // 1. Lock enrollment and course section rows
        $stmt = $conn->prepare("
            SELECT cs.Course_ID, c.Course_Name, cs.Semester_ID, cs.Available_seats,
                   COALESCE(cs.Status, 'Active') AS Status,
                   s.Semester_Name, s.Semester_Year,
                   (ir.Last_Day_Of_Dropping_Course IS NOT NULL AND CURRENT_DATE() <= ir.Last_Day_Of_Dropping_Course) AS can_drop,
                   (s.Start_Date <= CURRENT_DATE() AND s.End_Date >= CURRENT_DATE()) AS is_active_semester
            FROM ENROLLMENT e
            JOIN COURSE_SECTIONS cs ON e.CRN = cs.CRN
            JOIN COURSES c ON cs.Course_ID = c.Course_ID
            JOIN SEMESTER s ON cs.Semester_ID = s.Semester_ID
            LEFT JOIN INFORMATION_RELATION ir ON cs.Semester_ID = ir.Semester_ID
            WHERE e.Student_ID = ? AND e.CRN = ?
            FOR UPDATE
        ");
        $stmt->bind_param("ii", $studentId, $crn);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new Exception($isAdmin ? "Student is not currently registered for CRN {$crn}." : "You are not currently registered for this course section.");
        }

        $courseId   = (string)$row['Course_ID'];
        $courseName = (string)$row['Course_Name'];
        $semesterId = (int)$row['Semester_ID'];
        $semLabel   = trim($row['Semester_Name'] . ' ' . $row['Semester_Year']);

        if (($row['Status'] ?? 'Active') !== 'Active') {
            throw new Exception("Only active course sections can be dropped.");
        }

        // 2. Enforce semester drop deadline (zero override)
        if (empty($row['can_drop'])) {
            throw new Exception("The deadline to drop courses for {$semLabel} has passed.");
        }

        // 2b. Prevent dropping the last remaining active course in an active semester
        if (!empty($row['is_active_semester'])) {
            $cntStmt = $conn->prepare("
                SELECT COUNT(*) AS active_cnt
                FROM ENROLLMENT e
                JOIN COURSE_SECTIONS cs ON e.CRN = cs.CRN
                WHERE e.Student_ID = ?
                  AND cs.Semester_ID = ?
                  AND COALESCE(cs.Status, 'Active') = 'Active'
                FOR UPDATE
            ");
            $cntStmt->bind_param("ii", $studentId, $semesterId);
            $cntStmt->execute();
            $cntRow = $cntStmt->get_result()->fetch_assoc();
            $cntStmt->close();

            $activeCnt = (int)($cntRow['active_cnt'] ?? 0);
            if ($activeCnt <= 1) {
                throw new Exception("Cannot drop the last remaining course in an active semester ({$semLabel}). Dropping to 0 credits requires a formal term withdrawal through the Registrar.");
            }
        }

        // 3. Delete attendance records for this dropped section first, then delete enrollment & restore seat
        $attDel = $conn->prepare("DELETE FROM ATTENDANCE WHERE CRN = ? AND Student_ID = ?");
        $attDel->bind_param("ii", $crn, $studentId);
        $attDel->execute();
        $attDel->close();

        $enrDel = $conn->prepare("DELETE FROM ENROLLMENT WHERE CRN = ? AND Student_ID = ?");
        $enrDel->bind_param("ii", $crn, $studentId);
        $enrDel->execute();
        $deleted = $enrDel->affected_rows;
        $enrDel->close();

        if ($deleted !== 1) {
            throw new Exception("Course drop could not be processed.");
        }

        $upd = $conn->prepare("UPDATE COURSE_SECTIONS SET Available_seats = Available_seats + 1 WHERE CRN = ?");
        $upd->bind_param("i", $crn);
        $upd->execute();
        $upd->close();

        // 4. Admin notice + audit logging inside same transaction
        if ($isAdmin) {
            createStudentEnrollmentNotice(
                $conn,
                $studentId,
                $crn,
                'Dropped',
                $adminId,
                'Dropped by an administrator; any attendance and grade records for this section were removed.'
            );
            logUserUpdate($conn, $adminId, $studentId, 'Enrollment Dropped');
            logAdminActivity(
                $conn,
                $adminId,
                'Enrollment',
                "{$studentId}:{$crn}",
                'Drop',
                "Dropped student {$studentId} from {$courseId} (CRN {$crn}, {$semLabel}); attendance & grades cleared"
            );
        }

        if ($manageTransaction) {
            $conn->commit();
            $inTransaction = false;
        }

        return [
            'crn'            => $crn,
            'course_id'      => $courseId,
            'course_name'    => $courseName,
            'semester_id'    => $semesterId,
            'semester_label' => $semLabel,
        ];
    } catch (Exception $e) {
        if ($manageTransaction && $inTransaction) {
            $conn->rollback();
            $inTransaction = false;
        }
        throw $e;
    }
}
