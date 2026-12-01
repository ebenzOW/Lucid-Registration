<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Process Semester & Calendar Deadlines Update
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/auth_helpers.php';
require_once __DIR__ . '/../includes/audit_helpers.php';

$admin_id = (int)$userID;

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: semesters.php");
    exit;
}

$isNew = !empty($_POST['is_new']) && $_POST['is_new'] === '1';
$semester_id = isset($_POST['semester_id']) ? (int)$_POST['semester_id'] : 0;
$inTransaction = false;

/**
 * Validate strict YYYY-MM-DD calendar date.
 */
function parseStrictIsoDate(string $value, string $label): DateTimeImmutable
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$dt || $dt->format('Y-m-d') !== $value) {
        throw new Exception("{$label} must be a valid date in YYYY-MM-DD format.");
    }
    return $dt;
}

try {
    // 1. Enforce admin write permission (Security Level >= 2)
    requireAdminWriteAccess();

    $start_date    = trim($_POST['start_date'] ?? '');
    $end_date      = trim($_POST['end_date'] ?? '');

    $last_day_reg   = trim($_POST['last_day_registration'] ?? '');
    $last_day_drop  = trim($_POST['last_day_dropping'] ?? '');
    $midterm_grades = trim($_POST['date_midterm_grades'] ?? '');
    $final_grades   = trim($_POST['date_final_grades'] ?? '');

    if (empty($start_date) || empty($end_date)) {
        throw new Exception("Please specify Term Start Date and Term End Date.");
    }
    if (empty($last_day_reg) || empty($last_day_drop) || empty($midterm_grades) || empty($final_grades)) {
        throw new Exception("Please specify all academic calendar deadlines for this term.");
    }

    $startDt = parseStrictIsoDate($start_date, 'Term Start Date');
    $endDt   = parseStrictIsoDate($end_date, 'Term End Date');
    $regDt   = parseStrictIsoDate($last_day_reg, 'Last Day of Registration');
    $dropDt  = parseStrictIsoDate($last_day_drop, 'Last Day to Drop Courses');
    $midDt   = parseStrictIsoDate($midterm_grades, 'Date of Midterm Grade Recording');
    $finalDt = parseStrictIsoDate($final_grades, 'Date of Final Grade Recording');

    // Term codes mapping: Spring => 01, Summer => 05, Fall => 08, Winter => 12
    $termCodes = [
        'Spring' => '01',
        'Summer' => '05',
        'Fall'   => '08',
        'Winter' => '12',
    ];

    $today = date('Y-m-d');

    $conn->begin_transaction();
    $inTransaction = true;

    if ($isNew) {
        $semester_name = trim($_POST['semester_name'] ?? '');
        $semester_year = isset($_POST['semester_year']) ? (int)$_POST['semester_year'] : 0;

        if (empty($semester_name) || $semester_year <= 0) {
            throw new Exception("Please specify Term Name and Academic Year.");
        }
        if ($semester_year < 2000 || $semester_year > 2100) {
            throw new Exception("Academic year must be between 2000 and 2100.");
        }
        if (!isset($termCodes[$semester_name])) {
            throw new Exception("Invalid semester term selected: '{$semester_name}'.");
        }

        $semester_id = (int)($semester_year . $termCodes[$semester_name]);

        $dupStmt = $conn->prepare("SELECT Semester_ID FROM SEMESTER WHERE Semester_ID = ? FOR UPDATE");
        $dupStmt->bind_param("i", $semester_id);
        $dupStmt->execute();
        if ($dupStmt->get_result()->num_rows > 0) {
            $dupStmt->close();
            throw new Exception("A semester with ID {$semester_id} ({$semester_name} {$semester_year}) already exists in the system.");
        }
        $dupStmt->close();
    } else {
        if ($semester_id <= 0) {
            throw new Exception("Invalid Semester ID provided.");
        }

        $checkStmt = $conn->prepare("
            SELECT Semester_ID, Semester_Name, Semester_Year, End_Date
            FROM SEMESTER
            WHERE Semester_ID = ?
            FOR UPDATE
        ");
        $checkStmt->bind_param("i", $semester_id);
        $checkStmt->execute();
        $existing = $checkStmt->get_result()->fetch_assoc();
        $checkStmt->close();

        if (!$existing) {
            throw new Exception("Semester ID {$semester_id} was not found.");
        }
        if ($today > $existing['End_Date']) {
            throw new Exception("Cannot modify past semester schedules per university policy.");
        }

        // Load immutable term identity directly from the locked database row
        $semester_name = (string)$existing['Semester_Name'];
        $semester_year = (int)$existing['Semester_Year'];
    }

    // 2. Fetch all other semesters (FOR UPDATE) for overlap, buffer, and Spring anchor checks
    $excludeId = $isNew ? 0 : $semester_id;
    $othersStmt = $conn->prepare("
        SELECT s.Semester_ID, s.Semester_Name, s.Semester_Year, s.Start_Date, s.End_Date,
               ir.Date_Of_Final_Grades_Recording
        FROM SEMESTER s
        LEFT JOIN INFORMATION_RELATION ir ON s.Semester_ID = ir.Semester_ID
        WHERE s.Semester_ID <> ?
        ORDER BY s.Start_Date ASC
        FOR UPDATE
    ");
    $othersStmt->bind_param("i", $excludeId);
    $othersStmt->execute();
    $otherSemesters = $othersStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $othersStmt->close();

    // 3. Within-term date ordering checks
    if ($start_date >= $end_date) {
        throw new Exception("Term Start Date ({$start_date}) must precede Term End Date ({$end_date}).");
    }
    $minRegDate = $startDt->modify('-60 days')->format('Y-m-d');
    if ($last_day_reg < $minRegDate) {
        throw new Exception("Last Day of Registration ({$last_day_reg}) cannot be more than 60 days before Term Start Date ({$start_date}).");
    }
    if ($last_day_reg > $last_day_drop) {
        throw new Exception("Registration cutoff ({$last_day_reg}) cannot be after the add/drop deadline ({$last_day_drop}).");
    }
    if ($start_date > $last_day_drop) {
        throw new Exception("Term Start Date ({$start_date}) cannot be after the add/drop deadline ({$last_day_drop}).");
    }
    if ($last_day_drop > $midterm_grades) {
        throw new Exception("Last day to drop courses ({$last_day_drop}) cannot be after the midterm grade recording date ({$midterm_grades}).");
    }
    if ($midterm_grades >= $final_grades) {
        throw new Exception("Midterm grading recording date ({$midterm_grades}) must precede final grading date ({$final_grades}).");
    }
    if ($final_grades > $end_date) {
        throw new Exception("Final grades deadline ({$final_grades}) cannot be after term end date ({$end_date}).");
    }

    // 4. Strict cross-semester non-overlap check (check overlap first for clearest feedback)
    $prevSem = null;
    $nextSem = null;
    foreach ($otherSemesters as $other) {
        if ($start_date <= (string)$other['End_Date'] && $end_date >= (string)$other['Start_Date']) {
            throw new Exception(
                "Dates ({$start_date} to {$end_date}) overlap with existing semester {$other['Semester_Name']} {$other['Semester_Year']} ({$other['Start_Date']} to {$other['End_Date']})."
            );
        }
        if ((string)$other['End_Date'] < $start_date) {
            if ($prevSem === null || (string)$other['End_Date'] > (string)$prevSem['End_Date']) {
                $prevSem = $other;
            }
        } elseif ((string)$other['Start_Date'] > $end_date) {
            if ($nextSem === null || (string)$other['Start_Date'] < (string)$nextSem['Start_Date']) {
                $nextSem = $other;
            }
        }
    }

    // 5. Dynamic term start window & duration bounds
    $y = $semester_year;
    $durationDays = (int)$startDt->diff($endDt)->days;

    switch ($semester_name) {
        case 'Fall':
            $sMin = "{$y}-07-01";
            $sMax = "{$y}-10-31";
            $durMin = 90;
            $durMax = 135;
            break;
        case 'Spring':
            $prevFallId = ($y - 1) * 100 + 8;
            $anchorFall = null;
            foreach ($otherSemesters as $o) {
                if ((int)$o['Semester_ID'] === $prevFallId) {
                    $anchorFall = $o;
                    break;
                }
            }
            if ($anchorFall !== null) {
                $anchorEnd = !empty($anchorFall['Date_Of_Final_Grades_Recording'])
                    ? (string)$anchorFall['Date_Of_Final_Grades_Recording']
                    : (string)$anchorFall['End_Date'];
                $sMin = (new DateTimeImmutable($anchorEnd))->modify('+5 days')->format('Y-m-d');
            } else {
                $sMin = "{$y}-01-01";
            }
            $sMax = "{$y}-03-31";
            $durMin = 90;
            $durMax = 135;
            break;
        case 'Summer':
            $sMin = "{$y}-05-01";
            $sMax = "{$y}-07-31";
            $durMin = 30;
            $durMax = 95;
            break;
        case 'Winter':
            $sMin = "{$y}-12-01";
            $sMax = "{$y}-12-31";
            $durMin = 14;
            $durMax = 45;
            break;
        default:
            throw new Exception("Invalid semester term selected.");
    }

    if ($start_date < $sMin || $start_date > $sMax) {
        throw new Exception("Term Start Date ({$start_date}) is outside the permitted window ({$sMin} to {$sMax}) for {$semester_name} {$y}.");
    }
    if ($durationDays < $durMin || $durationDays > $durMax) {
        throw new Exception("{$semester_name} term duration ({$durationDays} days) must be between {$durMin} and {$durMax} days.");
    }

    // 6. 5-day post-grades turnaround buffer across adjacent terms
    if ($prevSem !== null) {
        $prevCutoff = !empty($prevSem['Date_Of_Final_Grades_Recording'])
            ? (string)$prevSem['Date_Of_Final_Grades_Recording']
            : (string)$prevSem['End_Date'];
        $earliestStart = (new DateTimeImmutable($prevCutoff))->modify('+5 days')->format('Y-m-d');
        if ($start_date < $earliestStart) {
            throw new Exception(
                "Term Start Date ({$start_date}) must be at least 5 days after {$prevSem['Semester_Name']} {$prevSem['Semester_Year']} final grades ({$prevCutoff}; earliest start: {$earliestStart})."
            );
        }
    }

    if ($nextSem !== null) {
        $earliestNextStart = $finalDt->modify('+5 days')->format('Y-m-d');
        if ((string)$nextSem['Start_Date'] < $earliestNextStart) {
            $latestFinalAllowed = (new DateTimeImmutable((string)$nextSem['Start_Date']))->modify('-5 days')->format('Y-m-d');
            throw new Exception(
                "Final grades deadline ({$final_grades}) violates the 5-day buffer before {$nextSem['Semester_Name']} {$nextSem['Semester_Year']} starts on {$nextSem['Start_Date']} (latest allowed final grades: {$latestFinalAllowed})."
            );
        }
    }

    if ($isNew) {
        // Insert into SEMESTER
        $insStmt = $conn->prepare("
            INSERT INTO SEMESTER (Semester_ID, Semester_Name, Semester_Year, Start_Date, End_Date)
            VALUES (?, ?, ?, ?, ?)
        ");
        $insStmt->bind_param("isiss", $semester_id, $semester_name, $semester_year, $start_date, $end_date);
        if (!$insStmt->execute()) {
            throw new Exception("Failed to insert semester: " . $insStmt->error);
        }
        $insStmt->close();

        // Insert into INFORMATION_RELATION
        $irStmt = $conn->prepare("
            INSERT INTO INFORMATION_RELATION (
                Semester_ID, Last_Day_Of_Registration, Last_Day_Of_Dropping_Course,
                Date_Of_Midterm_Grade_Recording, Date_Of_Final_Grades_Recording
            ) VALUES (?, ?, ?, ?, ?)
        ");
        $irStmt->bind_param("issss", $semester_id, $last_day_reg, $last_day_drop, $midterm_grades, $final_grades);
        if (!$irStmt->execute()) {
            throw new Exception("Failed to insert academic deadlines: " . $irStmt->error);
        }
        $irStmt->close();

        logAdminActivity($conn, $admin_id, 'Semester', $semester_id, 'Create', "{$semester_name} {$semester_year} ({$start_date} to {$end_date})");

        $conn->commit();
        $inTransaction = false;

        $_SESSION['success_message'] = "Academic Semester {$semester_name} {$semester_year} (ID: {$semester_id}) and calendar deadlines successfully configured!";
    } else {
        // Update SEMESTER dates only (Semester_ID, Semester_Name, Semester_Year remain immutable)
        $updStmt = $conn->prepare("
            UPDATE SEMESTER
            SET Start_Date = ?, End_Date = ?
            WHERE Semester_ID = ?
        ");
        $updStmt->bind_param("ssi", $start_date, $end_date, $semester_id);
        if (!$updStmt->execute()) {
            throw new Exception("Failed to update semester: " . $updStmt->error);
        }
        $updStmt->close();

        // Update or Insert into INFORMATION_RELATION
        $irUpdStmt = $conn->prepare("
            INSERT INTO INFORMATION_RELATION (
                Semester_ID, Last_Day_Of_Registration, Last_Day_Of_Dropping_Course,
                Date_Of_Midterm_Grade_Recording, Date_Of_Final_Grades_Recording
            ) VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                Last_Day_Of_Registration = VALUES(Last_Day_Of_Registration),
                Last_Day_Of_Dropping_Course = VALUES(Last_Day_Of_Dropping_Course),
                Date_Of_Midterm_Grade_Recording = VALUES(Date_Of_Midterm_Grade_Recording),
                Date_Of_Final_Grades_Recording = VALUES(Date_Of_Final_Grades_Recording)
        ");
        $irUpdStmt->bind_param("issss", $semester_id, $last_day_reg, $last_day_drop, $midterm_grades, $final_grades);
        if (!$irUpdStmt->execute()) {
            throw new Exception("Failed to update calendar deadlines: " . $irUpdStmt->error);
        }
        $irUpdStmt->close();

        logAdminActivity($conn, $admin_id, 'Semester', $semester_id, 'Update', "{$semester_name} {$semester_year} ({$start_date} to {$end_date})");

        $conn->commit();
        $inTransaction = false;

        $_SESSION['success_message'] = "Academic Semester {$semester_name} {$semester_year} (ID: {$semester_id}) dates and deadlines successfully updated!";
    }

    header("Location: semesters.php");
    exit;

} catch (Exception $e) {
    if ($inTransaction) {
        $conn->rollback();
    }
    $_SESSION['error_message'] = $e->getMessage();
    if ($semester_id > 0 && !$isNew) {
        header("Location: edit_semester.php?id=" . $semester_id);
    } else {
        header("Location: edit_semester.php");
    }
    exit;
}
