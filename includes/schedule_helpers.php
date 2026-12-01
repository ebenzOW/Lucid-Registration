<?php
/**
 * Lucid University - Master Schedule & Course Helpers
 */

require_once __DIR__ . '/audit_helpers.php';

/**
 * Resolve the current and upcoming semesters dynamically from SEMESTER and INFORMATION_RELATION.
 */
function getActiveSemesters(mysqli $conn, bool $majorTermsOnly = true): array {
    static $cache = [];
    $cacheKey = (int)$majorTermsOnly;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $useMajorFilter = false;
    if ($majorTermsOnly) {
        $chkStmt = $conn->prepare("SELECT 1 FROM SEMESTER WHERE Semester_Name IN ('Fall', 'Spring') LIMIT 1");
        $chkStmt->execute();
        $useMajorFilter = (bool)$chkStmt->get_result()->fetch_row();
        $chkStmt->close();
    }

    $majorWhere = $useMajorFilter ? "s.Semester_Name IN ('Fall', 'Spring')" : "1 = 1";
    $baseSelect = "
        SELECT s.Semester_ID, s.Semester_Name, s.Semester_Year, s.Start_Date, s.End_Date,
               ir.Last_Day_Of_Registration, ir.Last_Day_Of_Dropping_Course,
               ir.Date_Of_Midterm_Grade_Recording, ir.Date_Of_Final_Grades_Recording,
               (CURRENT_DATE() <= ir.Last_Day_Of_Registration) AS is_reg_open,
               (CURRENT_DATE() <= ir.Last_Day_Of_Dropping_Course) AS is_drop_open
        FROM SEMESTER s
        LEFT JOIN INFORMATION_RELATION ir ON s.Semester_ID = ir.Semester_ID
    ";

    // 1. Term currently in progress
    $curStmt = $conn->prepare($baseSelect . " WHERE {$majorWhere} AND s.Start_Date <= CURRENT_DATE() AND s.End_Date >= CURRENT_DATE() ORDER BY s.Start_Date DESC LIMIT 1");
    $curStmt->execute();
    $current = $curStmt->get_result()->fetch_assoc() ?: null;
    $curStmt->close();

    // 2. Fallback: most recently started term (e.g. between terms)
    if (!$current) {
        $prevStmt = $conn->prepare($baseSelect . " WHERE {$majorWhere} AND s.Start_Date <= CURRENT_DATE() ORDER BY s.Start_Date DESC LIMIT 1");
        $prevStmt->execute();
        $current = $prevStmt->get_result()->fetch_assoc() ?: null;
        $prevStmt->close();
    }

    // 3. Fallback: earliest term if all configured terms are in the future
    if (!$current) {
        $futStmt = $conn->prepare($baseSelect . " WHERE {$majorWhere} ORDER BY s.Start_Date ASC LIMIT 1");
        $futStmt->execute();
        $current = $futStmt->get_result()->fetch_assoc() ?: null;
        $futStmt->close();
    }

    // Resolve next chronological term after $current
    $upcoming = null;
    if ($current && !empty($current['Start_Date'])) {
        $upcStmt = $conn->prepare($baseSelect . " WHERE {$majorWhere} AND s.Start_Date > ? ORDER BY s.Start_Date ASC LIMIT 1");
        $upcStmt->bind_param("s", $current['Start_Date']);
        $upcStmt->execute();
        $upcoming = $upcStmt->get_result()->fetch_assoc() ?: null;
        $upcStmt->close();
    } else {
        $upcStmt = $conn->prepare($baseSelect . " WHERE {$majorWhere} AND s.Start_Date > CURRENT_DATE() ORDER BY s.Start_Date ASC LIMIT 1");
        $upcStmt->execute();
        $upcoming = $upcStmt->get_result()->fetch_assoc() ?: null;
        $upcStmt->close();
    }

    $result = [
        'current'        => $current,
        'upcoming'       => $upcoming,
        'current_id'     => $current ? (int)$current['Semester_ID'] : null,
        'upcoming_id'    => $upcoming ? (int)$upcoming['Semester_ID'] : null,
        'current_label'  => $current ? trim($current['Semester_Name'] . ' ' . $current['Semester_Year']) : 'Current Term',
        'upcoming_label' => $upcoming ? trim($upcoming['Semester_Name'] . ' ' . $upcoming['Semester_Year']) : 'Upcoming Term',
    ];
    $cache[$cacheKey] = $result;
    return $result;
}

/**
 * Convenience wrapper returning the active current Semester_ID (or null if none configured).
 */
function getCurrentSemesterId(mysqli $conn, bool $majorTermsOnly = true): ?int {
    return getActiveSemesters($conn, $majorTermsOnly)['current_id'];
}

/**
 * Convenience wrapper returning the upcoming Semester_ID (or null if none configured).
 */
function getUpcomingSemesterId(mysqli $conn, bool $majorTermsOnly = true): ?int {
    return getActiveSemesters($conn, $majorTermsOnly)['upcoming_id'];
}

/**
 * Return true when the semester's End_Date has already passed.
 */
function isPastSemester(?array $semInfo): bool {
    return !empty($semInfo['End_Date']) && $semInfo['End_Date'] < date('Y-m-d');
}

/**
 * Classify a semester array as 'Current', 'Past', or 'Upcoming'.
 */
function classifySemester(?array $semInfo, ?int $currentSemId = null): string {
    if (empty($semInfo)) {
        return 'Upcoming';
    }
    $today = date('Y-m-d');
    $semId = isset($semInfo['Semester_ID']) ? (int)$semInfo['Semester_ID'] : null;
    if ($currentSemId !== null && $semId !== null && $semId === $currentSemId) {
        return 'Current';
    }
    $start = $semInfo['Start_Date'] ?? '';
    $end   = $semInfo['End_Date'] ?? '';
    if ($start !== '' && $end !== '' && $start <= $today && $today <= $end) {
        return 'Current';
    }
    if ($end !== '' && $end < $today) {
        return 'Past';
    }
    return 'Upcoming';
}

/**
 * Fetch detailed semester metadata including registration and drop windows.
 */
function getSemesterInfo(mysqli $conn, int $semester_id): ?array {
    $stmt = $conn->prepare("
        SELECT s.Semester_ID, s.Semester_Name, s.Semester_Year, s.Start_Date, s.End_Date,
               ir.Last_Day_Of_Registration, ir.Last_Day_Of_Dropping_Course,
               ir.Date_Of_Midterm_Grade_Recording, ir.Date_Of_Final_Grades_Recording,
               (CURRENT_DATE() <= ir.Last_Day_Of_Registration) AS is_reg_open,
               (CURRENT_DATE() <= ir.Last_Day_Of_Dropping_Course) AS is_drop_open
        FROM SEMESTER s
        LEFT JOIN INFORMATION_RELATION ir ON s.Semester_ID = ir.Semester_ID
        WHERE s.Semester_ID = ?
    ");
    $stmt->bind_param("i", $semester_id);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $info;
}

/**
 * Fetch dropdown options for Master Schedule search: semesters, departments, and time slots.
 */
function getMasterScheduleFilterOptions(mysqli $conn): array {
    // 1. Semesters with existing course sections
    $semStmt = $conn->prepare("
        SELECT DISTINCT s.Semester_ID, s.Semester_Name, s.Semester_Year, s.Start_Date, s.End_Date
        FROM SEMESTER s
        JOIN COURSE_SECTIONS cs ON s.Semester_ID = cs.Semester_ID
        ORDER BY s.Semester_ID DESC
    ");
    $semStmt->execute();
    $semRes = $semStmt->get_result();
    $semesters = [];
    while ($row = $semRes->fetch_assoc()) {
        $semesters[] = $row;
    }
    $semStmt->close();

    // 2. All academic departments
    $deptStmt = $conn->prepare("SELECT Department_ID, Department_Name FROM DEPARTMENT ORDER BY Department_Name ASC");
    $deptStmt->execute();
    $deptRes = $deptStmt->get_result();
    $departments = [];
    while ($row = $deptRes->fetch_assoc()) {
        $departments[] = $row;
    }
    $deptStmt->close();

    // 3. Time slots actively used in COURSE_SECTIONS
    $tsStmt = $conn->prepare("
        SELECT DISTINCT ts.Time_Slot_ID, ts.Time_Slot_Day, p.Start_Time, p.End_Time
        FROM TIME_SLOT ts
        JOIN PERIOD p ON ts.Period_ID = p.Period_ID
        JOIN COURSE_SECTIONS cs ON ts.Time_Slot_ID = cs.Time_Slot_ID
        ORDER BY p.Start_Time ASC, ts.Time_Slot_Day ASC, ts.Time_Slot_ID ASC
    ");
    $tsStmt->execute();
    $tsRes = $tsStmt->get_result();
    $timeSlots = [];
    while ($row = $tsRes->fetch_assoc()) {
        $timeSlots[] = $row;
    }
    $tsStmt->close();

    return [
        'semesters'   => $semesters,
        'departments' => $departments,
        'time_slots'  => $timeSlots,
    ];
}

/**
 * Return an associative array of course prerequisites keyed by Course_ID for the given list of course IDs.
 */
function getPrerequisitesForCourses(mysqli $conn, array $courseIds): array {
    $uniqueCourseIds = array_values(array_unique(array_filter($courseIds)));
    if (empty($uniqueCourseIds)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($uniqueCourseIds), '?'));
    $prereqTypes = str_repeat('s', count($uniqueCourseIds));
    $pStmt = $conn->prepare("
        SELECT cp.Course_ID, cp.Prerequisite_Course_ID, c.Course_Name AS Prerequisite_Course_Name
        FROM COURSE_PREREQUISITE cp
        JOIN COURSES c ON cp.Prerequisite_Course_ID = c.Course_ID
        WHERE cp.Course_ID IN ($placeholders)
        ORDER BY cp.Course_ID ASC, cp.Prerequisite_Course_ID ASC
    ");
    $pStmt->bind_param($prereqTypes, ...$uniqueCourseIds);
    $pStmt->execute();
    $pRes = $pStmt->get_result();
    $prereqMap = [];
    while ($row = $pRes->fetch_assoc()) {
        $cid = $row['Course_ID'];
        if (!isset($prereqMap[$cid])) {
            $prereqMap[$cid] = [];
        }
        $prereqMap[$cid][] = [
            'Course_ID'   => $row['Prerequisite_Course_ID'],
            'Course_Name' => $row['Prerequisite_Course_Name']
        ];
    }
    $pStmt->close();

    return $prereqMap;
}

/**
 * Iterative BFS over COURSE_PREREQUISITE starting at $candidate_prereq_id
 * to check if $course_id is reachable (prevents both direct and transitive circular prerequisites).
 */
function hasPrerequisiteCycle(mysqli $conn, string $course_id, string $candidate_prereq_id): bool {
    $course_id = trim($course_id);
    $candidate_prereq_id = trim($candidate_prereq_id);

    if ($course_id === '' || $candidate_prereq_id === '') {
        return false;
    }
    if ($course_id === $candidate_prereq_id) {
        return true;
    }

    $queue = [$candidate_prereq_id];
    $visited = [$candidate_prereq_id => true];

    $stmt = $conn->prepare("SELECT Prerequisite_Course_ID FROM COURSE_PREREQUISITE WHERE Course_ID = ?");

    while (!empty($queue)) {
        $curr = array_shift($queue);
        $stmt->bind_param("s", $curr);
        $stmt->execute();
        $res = $stmt->get_result();

        while ($row = $res->fetch_assoc()) {
            $next = trim($row['Prerequisite_Course_ID']);
            if ($next === $course_id) {
                $stmt->close();
                return true;
            }
            if (!isset($visited[$next])) {
                $visited[$next] = true;
                $queue[] = $next;
            }
        }
    }
    $stmt->close();

    return false;
}

/**
 * Extract the trailing 3-digit course number from a Course_ID (e.g. 'CS375' -> 375).
 */
function extractCourseNumber(string $courseId): ?int {
    if (preg_match('/(\d{3})$/', trim($courseId), $m)) {
        return (int)$m[1];
    }
    return null;
}

/**
 * Validate and deduplicate prerequisite Course_IDs for create/update course operations.
 */
function validateCoursePrerequisites(
    mysqli $conn,
    string $courseId,
    string $courseType,
    ?int $courseNum,
    mixed $rawPrereqIds,
    bool $checkCycle = false
): array {
    if (!is_array($rawPrereqIds)) {
        return [];
    }

    $chkStmt = $conn->prepare("SELECT Course_ID, Course_Type FROM COURSES WHERE Course_ID = ?");
    $cleanPrereqs = [];

    try {
        foreach ($rawPrereqIds as $pidRaw) {
            $pid = strtoupper(trim((string)$pidRaw));
            if ($pid === '') {
                continue;
            }
            if ($pid === $courseId) {
                throw new Exception("A course cannot have itself as a prerequisite.");
            }

            $chkStmt->bind_param("s", $pid);
            $chkStmt->execute();
            $pRow = $chkStmt->get_result()->fetch_assoc();

            if (!$pRow) {
                throw new Exception("Prerequisite course '{$pid}' was not found in the catalog.");
            }
            if ($courseType === 'Undergraduate' && $pRow['Course_Type'] === 'Graduate') {
                throw new Exception("An Undergraduate course cannot require a Graduate prerequisite course ({$pid}).");
            }

            $prereqNum = extractCourseNumber($pid);
            if ($courseNum !== null && ($prereqNum === null || $prereqNum >= $courseNum)) {
                throw new Exception("Prerequisite '{$pid}' (#" . ($prereqNum ?? '?') . ") must have a lower course number than '{$courseId}' (#{$courseNum}).");
            }

            if ($checkCycle && hasPrerequisiteCycle($conn, $courseId, $pid)) {
                throw new Exception("Prerequisite dependency cycle detected: adding '{$pid}' would create a circular dependency involving '{$courseId}'.");
            }

            $cleanPrereqs[] = $pid;
        }
    } finally {
        $chkStmt->close();
    }

    return array_values(array_unique($cleanPrereqs));
}

/**
 * Search course sections in COURSE_SECTIONS using dynamic parameterized filters.
 */
function searchMasterSchedule(mysqli $conn, array $filters = []): array {
    $where = [];
    $params = [];
    $types = "";

    // 1. semester_id
    $semesterId = !empty($filters['semester_id']) ? (int)$filters['semester_id'] : (getCurrentSemesterId($conn) ?? 0);
    $where[] = "cs.Semester_ID = ?";
    $params[] = $semesterId;
    $types .= "i";

    // 2. crn
    if (!empty($filters['crn'])) {
        $where[] = "cs.CRN = ?";
        $params[] = (int)$filters['crn'];
        $types .= "i";
    }

    // 3. dept
    if (!empty($filters['dept'])) {
        $where[] = "c.Department_ID = ?";
        $params[] = (int)$filters['dept'];
        $types .= "i";
    }

    // 4. search
    if (isset($filters['search']) && trim($filters['search']) !== '') {
        $where[] = "(c.Course_ID LIKE ? OR c.Course_Name LIKE ?)";
        $term = '%' . trim($filters['search']) . '%';
        $params[] = $term;
        $params[] = $term;
        $types .= "ss";
    }

    // 5. section
    if (isset($filters['section']) && $filters['section'] !== '' && is_numeric($filters['section'])) {
        $where[] = "cs.Section_Number = ?";
        $params[] = (int)$filters['section'];
        $types .= "i";
    }

    // 6. time_slot_id
    if (!empty($filters['time_slot_id'])) {
        $where[] = "cs.Time_Slot_ID = ?";
        $params[] = (int)$filters['time_slot_id'];
        $types .= "i";
    }

    // 7. instructor
    if (isset($filters['instructor']) && trim($filters['instructor']) !== '') {
        $where[] = "(CONCAT(u_fac.User_FName, ' ', u_fac.User_LName) LIKE ? OR u_fac.User_LName LIKE ?)";
        $term = '%' . trim($filters['instructor']) . '%';
        $params[] = $term;
        $params[] = $term;
        $types .= "ss";
    }

    // 8. room
    if (isset($filters['room']) && trim($filters['room']) !== '') {
        $where[] = "(CONCAT(b.Building_Name, ' ', r.Room_NO) LIKE ? OR cs.Room_ID LIKE ?)";
        $term = '%' . trim($filters['room']) . '%';
        $params[] = $term;
        $params[] = $term;
        $types .= "ss";
    }

    // 9. credits
    if (isset($filters['credits']) && $filters['credits'] !== '' && is_numeric($filters['credits'])) {
        $where[] = "c.Course_Credits = ?";
        $params[] = (int)$filters['credits'];
        $types .= "i";
    }

    // 10. min_open_seats / open_only
    if (isset($filters['min_open_seats']) && $filters['min_open_seats'] !== '' && is_numeric($filters['min_open_seats']) && (int)$filters['min_open_seats'] > 0) {
        $where[] = "cs.Available_seats >= ?";
        $params[] = (int)$filters['min_open_seats'];
        $types .= "i";
    } elseif (!empty($filters['open_only'])) {
        $where[] = "cs.Available_seats > 0";
    }

    // 10b. course_type (Undergraduate vs Graduate)
    if (!empty($filters['course_type']) && in_array($filters['course_type'], ['Undergraduate', 'Graduate'], true)) {
        $where[] = "c.Course_Type = ?";
        $params[] = $filters['course_type'];
        $types .= "s";
    }

    // 11. status filtering:
    // If !empty($filters['status']) && $filters['status'] !== 'All' ('Active', 'Past', 'Cancelled'), filter COALESCE(cs.Status, 'Active') = ?
    // Else if empty($filters['include_cancelled']), filter COALESCE(cs.Status, 'Active') <> 'Cancelled'
    // Admins pass 'include_cancelled' => true so 'All' shows 'Active', 'Past', and 'Cancelled'
    if (!empty($filters['status']) && $filters['status'] !== 'All') {
        $where[] = "COALESCE(cs.Status, 'Active') = ?";
        $params[] = $filters['status'];
        $types .= "s";
    } elseif (empty($filters['include_cancelled'])) {
        $where[] = "COALESCE(cs.Status, 'Active') <> 'Cancelled'";
    }

    $sql = "
        SELECT cs.CRN, cs.Course_ID, cs.Section_Number, cs.Available_seats, cs.Semester_ID,
               COALESCE(cs.Status, 'Active') AS Status, cs.Faculty_ID,
               c.Course_Name, c.Course_Credits, c.Course_Type, c.Course_Description, c.Department_ID,
               dept.Department_Name,
               cs.Time_Slot_ID, ts.Time_Slot_Day, p.Start_Time, p.End_Time,
               cs.Room_ID, b.Building_Name, r.Room_NO, r.Room_Type,
               s.Semester_Name, s.Semester_Year, s.Start_Date, s.End_Date,
               f.Rank AS Instructor_Rank, l_fac.User_Email AS Instructor_Email,
               COALESCE(CONCAT(u_fac.User_FName, ' ', u_fac.User_LName), 'Staff') AS Instructor_Name,
               CASE 
                   WHEN (s.End_Date < CURRENT_DATE() OR COALESCE(cs.Status, 'Active') = 'Past') THEN (SELECT COUNT(*) FROM STUDENT_HISTORY sh WHERE sh.CRN = cs.CRN)
                   ELSE (SELECT COUNT(*) FROM ENROLLMENT e WHERE e.CRN = cs.CRN)
               END AS Enrolled_Count
        FROM COURSE_SECTIONS cs
        JOIN COURSES c ON cs.Course_ID = c.Course_ID
        LEFT JOIN DEPARTMENT dept ON c.Department_ID = dept.Department_ID
        JOIN TIME_SLOT ts ON cs.Time_Slot_ID = ts.Time_Slot_ID
        JOIN PERIOD p ON ts.Period_ID = p.Period_ID
        JOIN ROOM r ON cs.Room_ID = r.Room_ID
        JOIN BUILDING b ON r.Building_ID = b.Building_ID
        LEFT JOIN SEMESTER s ON cs.Semester_ID = s.Semester_ID
        LEFT JOIN FACULTY f ON cs.Faculty_ID = f.Faculty_ID
        LEFT JOIN `USER` u_fac ON f.Faculty_ID = u_fac.User_ID
        LEFT JOIN LOGIN l_fac ON u_fac.User_ID = l_fac.User_ID
        WHERE " . implode(" AND ", $where) . "
        ORDER BY c.Course_ID ASC, cs.Section_Number ASC
    ";

    $stmt = $conn->prepare($sql);
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();

    $results = [];
    while ($row = $res->fetch_assoc()) {
        $row['Allowed_Seats'] = (int)$row['Enrolled_Count'] + (int)$row['Available_seats'];
        $results[] = $row;
    }
    $stmt->close();

    if (empty($results)) {
        return [];
    }

    $uniqueCourseIds = array_values(array_unique(array_column($results, 'Course_ID')));
    $prereqMap = getPrerequisitesForCourses($conn, $uniqueCourseIds);

    foreach ($results as &$secRow) {
        $cid = $secRow['Course_ID'];
        $secRow['prerequisites'] = $prereqMap[$cid] ?? [];
    }
    unset($secRow);

    return $results;
}

/**
 * Check if the current time falls within the grade submission window (default 72 hours).
 */
function isWithinGradeWindow($targetDateStr, $hours = 72): bool {
    if (empty($targetDateStr)) {
        return false;
    }
    $datePart = substr(trim((string)$targetDateStr), 0, 10);
    $startTs = strtotime($datePart . ' 00:00:00');
    if ($startTs === false) {
        return false;
    }
    $endTs = $startTs + ((int)$hours * 3600);
    $now = time();
    return ($now >= $startTs && $now <= $endTs);
}

/**
 * Return true only after the grade submission window (start date + hours) has expired.
 */
function isGradeWindowExpired(?string $targetDateStr, int $hours = 72): bool {
    if (empty($targetDateStr)) {
        return false;
    }
    $datePart = substr(trim((string)$targetDateStr), 0, 10);
    $startTs = strtotime($datePart . ' 00:00:00');
    if ($startTs === false) {
        return false;
    }
    $endTs = $startTs + ((int)$hours * 3600);
    return time() > $endTs;
}

/**
 * Return true while today's date is strictly before the chronologically next semester's Start_Date.
 */
function isBeforeNextSemesterStart(mysqli $conn, int $currentSemId): bool {
    $curStmt = $conn->prepare("SELECT Start_Date FROM SEMESTER WHERE Semester_ID = ?");
    $curStmt->bind_param("i", $currentSemId);
    $curStmt->execute();
    $curRow = $curStmt->get_result()->fetch_assoc();
    $curStmt->close();

    if (!$curRow || empty($curRow['Start_Date'])) {
        return false;
    }

    $nextStmt = $conn->prepare("SELECT MIN(Start_Date) AS next_start FROM SEMESTER WHERE Start_Date > ?");
    $nextStmt->bind_param("s", $curRow['Start_Date']);
    $nextStmt->execute();
    $nextRow = $nextStmt->get_result()->fetch_assoc();
    $nextStmt->close();

    $nextStart = $nextRow['next_start'] ?? null;
    if (empty($nextStart)) {
        return true;
    }
    return date('Y-m-d') < $nextStart;
}

/**
 * Monitor upcoming semesters currently within the final 10-day low-enrollment cancellation window.
 */
function getLowEnrollmentCancellationMonitor(mysqli $conn): array {
    $winStmt = $conn->prepare("
        SELECT s.Semester_ID, s.Semester_Name, s.Semester_Year, s.Start_Date, s.End_Date,
               DATEDIFF(s.Start_Date, CURRENT_DATE()) AS days_until_start
        FROM SEMESTER s
        WHERE s.Start_Date > CURRENT_DATE()
          AND CURRENT_DATE() >= DATE_SUB(s.Start_Date, INTERVAL 10 DAY)
        ORDER BY s.Start_Date ASC
    ");
    $winStmt->execute();
    $activeWindows = $winStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $winStmt->close();

    foreach ($activeWindows as &$win) {
        $win['Semester_ID'] = (int)$win['Semester_ID'];
        $win['Semester_Year'] = (int)$win['Semester_Year'];
        $win['days_until_start'] = (int)$win['days_until_start'];
    }
    unset($win);

    $cancellableCount = 0;
    if (!empty($activeWindows)) {
        $cntStmt = $conn->prepare("
            SELECT COUNT(*) AS cnt
            FROM COURSE_SECTIONS cs
            JOIN SEMESTER s ON cs.Semester_ID = s.Semester_ID
            LEFT JOIN (
                SELECT CRN, COUNT(*) AS enrolled_cnt
                FROM ENROLLMENT
                GROUP BY CRN
            ) ec ON ec.CRN = cs.CRN
            WHERE s.Start_Date > CURRENT_DATE()
              AND CURRENT_DATE() >= DATE_SUB(s.Start_Date, INTERVAL 10 DAY)
              AND COALESCE(cs.Status, 'Active') = 'Active'
              AND COALESCE(ec.enrolled_cnt, 0) < 5
        ");
        $cntStmt->execute();
        $cancellableCount = (int)($cntStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        $cntStmt->close();
    }

    $nextStmt = $conn->prepare("
        SELECT s.Semester_ID, s.Semester_Name, s.Semester_Year, s.Start_Date,
               DATE_SUB(s.Start_Date, INTERVAL 10 DAY) AS window_open_date,
               DATEDIFF(s.Start_Date, CURRENT_DATE()) AS days_until_start
        FROM SEMESTER s
        WHERE s.Start_Date > CURRENT_DATE()
        ORDER BY s.Start_Date ASC
        LIMIT 1
    ");
    $nextStmt->execute();
    $nextUpcoming = $nextStmt->get_result()->fetch_assoc() ?: null;
    $nextStmt->close();

    if ($nextUpcoming) {
        $nextUpcoming['Semester_ID'] = (int)$nextUpcoming['Semester_ID'];
        $nextUpcoming['Semester_Year'] = (int)$nextUpcoming['Semester_Year'];
        $nextUpcoming['days_until_start'] = (int)$nextUpcoming['days_until_start'];
    }

    return [
        'active_windows'    => $activeWindows,
        'cancellable_count' => $cancellableCount,
        'next_upcoming'     => $nextUpcoming,
    ];
}

/**
 * Fetch active upcoming-semester sections inside the final 10-day window with fewer than 5 enrolled students.
 */
function getCancellableLowEnrollmentSections(mysqli $conn, ?int $semesterId = null): array {
    $sql = "
        SELECT cs.CRN, cs.Course_ID, cs.Section_Number,
               c.Course_Name, c.Course_Type, c.Course_Credits,
               dept.Department_Name,
               cs.Faculty_ID,
               COALESCE(CONCAT(u_fac.User_FName, ' ', u_fac.User_LName), 'Staff') AS Instructor_Name,
               ts.Time_Slot_Day, p.Start_Time, p.End_Time,
               b.Building_Name, r.Room_NO, r.Room_Type,
               cs.Available_seats,
               COALESCE(ec.enrolled_cnt, 0) AS Enrolled_Count,
               (COALESCE(ec.enrolled_cnt, 0) + cs.Available_seats) AS Allowed_Seats,
               s.Semester_ID, s.Semester_Name, s.Semester_Year, s.Start_Date,
               DATEDIFF(s.Start_Date, CURRENT_DATE()) AS days_until_start
        FROM COURSE_SECTIONS cs
        JOIN COURSES c ON cs.Course_ID = c.Course_ID
        LEFT JOIN DEPARTMENT dept ON c.Department_ID = dept.Department_ID
        JOIN TIME_SLOT ts ON cs.Time_Slot_ID = ts.Time_Slot_ID
        JOIN PERIOD p ON ts.Period_ID = p.Period_ID
        JOIN ROOM r ON cs.Room_ID = r.Room_ID
        JOIN BUILDING b ON r.Building_ID = b.Building_ID
        JOIN SEMESTER s ON cs.Semester_ID = s.Semester_ID
        LEFT JOIN FACULTY f ON cs.Faculty_ID = f.Faculty_ID
        LEFT JOIN `USER` u_fac ON f.Faculty_ID = u_fac.User_ID
        LEFT JOIN (
            SELECT CRN, COUNT(*) AS enrolled_cnt
            FROM ENROLLMENT
            GROUP BY CRN
        ) ec ON ec.CRN = cs.CRN
        WHERE s.Start_Date > CURRENT_DATE()
          AND CURRENT_DATE() >= DATE_SUB(s.Start_Date, INTERVAL 10 DAY)
          AND COALESCE(cs.Status, 'Active') = 'Active'
          AND COALESCE(ec.enrolled_cnt, 0) < 5
    ";
    if ($semesterId !== null) {
        $sql .= " AND cs.Semester_ID = ?";
    }
    $sql .= " ORDER BY s.Start_Date ASC, Enrolled_Count ASC, c.Course_ID ASC, cs.Section_Number ASC";

    $stmt = $conn->prepare($sql);
    if ($semesterId !== null) {
        $stmt->bind_param("i", $semesterId);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($rows as &$row) {
        $row['CRN'] = (int)$row['CRN'];
        $row['Section_Number'] = (int)$row['Section_Number'];
        $row['Course_Credits'] = (int)$row['Course_Credits'];
        $row['Faculty_ID'] = (int)$row['Faculty_ID'];
        $row['Available_seats'] = (int)$row['Available_seats'];
        $row['Enrolled_Count'] = (int)$row['Enrolled_Count'];
        $row['Allowed_Seats'] = (int)$row['Allowed_Seats'];
        $row['Semester_ID'] = (int)$row['Semester_ID'];
        $row['Semester_Year'] = (int)$row['Semester_Year'];
        $row['days_until_start'] = (int)$row['days_until_start'];
    }
    unset($row);

    return $rows;
}

/**
 * Retrieve scheduled class meeting dates and live session status for a course section.
 */
function getSectionMeetingDates(mysqli $conn, int $crn): array {
    $crn = (int)$crn;
    $stmt = $conn->prepare("
        SELECT s.Start_Date, s.End_Date, p.Start_Time, p.End_Time, d.Weekday
        FROM COURSE_SECTIONS cs
        JOIN SEMESTER s ON cs.Semester_ID = s.Semester_ID
        JOIN TIME_SLOT ts ON cs.Time_Slot_ID = ts.Time_Slot_ID
        JOIN PERIOD p ON ts.Period_ID = p.Period_ID
        JOIN TIME_SLOT_DAY tsd ON ts.Time_Slot_ID = tsd.Time_Slot_ID
        JOIN DAY d ON tsd.Day_ID = d.Day_ID
        WHERE cs.CRN = ?
    ");
    $stmt->bind_param("i", $crn);
    $stmt->execute();
    $res = $stmt->get_result();

    $startDateStr = null;
    $endDateStr = null;
    $startTime = null;
    $endTime = null;
    $weekdays = [];

    while ($row = $res->fetch_assoc()) {
        $startDateStr = $row['Start_Date'];
        $endDateStr = $row['End_Date'];
        $startTime = $row['Start_Time'];
        $endTime = $row['End_Time'];
        $weekdays[] = ucfirst(strtolower(trim($row['Weekday'])));
    }
    $stmt->close();

    $weekdays = array_unique($weekdays);

    if (empty($startDateStr) || empty($endDateStr) || empty($weekdays)) {
        return [
            'dates'       => [],
            'start_time'  => $startTime,
            'end_time'    => $endTime,
            'is_live_now' => false,
        ];
    }

    $dates = [];
    $today = date('Y-m-d');
    $nowTime = date('H:i:s');
    $isTodayInDates = false;

    try {
        $startDate = new DateTime($startDateStr);
        $endDate = new DateTime($endDateStr);
        $endDate->modify('+1 day'); // inclusive
        $interval = new DateInterval('P1D');
        $period = new DatePeriod($startDate, $interval, $endDate);

        foreach ($period as $dt) {
            $weekday = $dt->format('l'); // Monday, Tuesday, etc.
            if (in_array($weekday, $weekdays, true)) {
                $dateStr = $dt->format('Y-m-d');
                if ($dateStr === $today) {
                    $isTodayInDates = true;
                }
                $dates[] = [
                    'date'    => $dateStr,
                    'label'   => $dt->format('M/d (D)'),
                    'weekday' => $weekday,
                ];
            }
        }
    } catch (Exception $e) {
        // Fallback on date parse failure
    }

    $isLiveNow = false;
    if ($isTodayInDates && !empty($startTime) && !empty($endTime)) {
        if ($nowTime >= $startTime && $nowTime <= $endTime) {
            $isLiveNow = true;
        }
    }

    return [
        'dates'       => $dates,
        'start_time'  => $startTime,
        'end_time'    => $endTime,
        'is_live_now' => $isLiveNow,
    ];
}

/**
 * Fetch all university bell time slots with their period start/end times.
 */
function getAllTimeSlots(mysqli $conn): array {
    $stmt = $conn->prepare("
        SELECT ts.Time_Slot_ID, ts.Time_Slot_Day, ts.Period_ID, p.Start_Time, p.End_Time
        FROM TIME_SLOT ts
        JOIN PERIOD p ON ts.Period_ID = p.Period_ID
        ORDER BY p.Start_Time ASC, ts.Time_Slot_Day ASC, ts.Time_Slot_ID ASC
    ");
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Format a concise, uniform option label for time-slot dropdowns.
 */
function formatTimeSlotOptionLabel(array $ts): string {
    $day = trim((string)($ts['Time_Slot_Day'] ?? ''));
    $st = !empty($ts['Start_Time']) ? date('g:i A', strtotime((string)$ts['Start_Time'])) : '';
    $et = !empty($ts['End_Time']) ? date('g:i A', strtotime((string)$ts['End_Time'])) : '';
    $id = (int)($ts['Time_Slot_ID'] ?? 0);
    $range = ($st !== '' && $et !== '') ? ($st . ' – ' . $et) : '';
    return trim($day . ($range !== '' ? ' ' . $range : '')) . ' (Slot #' . $id . ')';
}

/**
 * Generate a canonical Time_Slot_Day string guaranteed <= 15 chars from ordered weekday names.
 */
function buildTimeSlotDayLabel(array $orderedWeekdays): string {
    $clean = [];
    foreach ($orderedWeekdays as $w) {
        $name = ucfirst(strtolower(trim((string)$w)));
        if ($name !== '' && !in_array($name, $clean, true)) {
            $clean[] = $name;
        }
    }
    if (empty($clean)) {
        return '';
    }
    if (count($clean) === 1) {
        return substr($clean[0], 0, 15);
    }

    $codeMap = [
        'Monday'    => 'M',
        'Tuesday'   => 'T',
        'Wednesday' => 'W',
        'Thursday'  => 'Th',
        'Friday'    => 'F',
        'Saturday'  => 'Sa',
        'Sunday'    => 'Su',
    ];
    $codes = [];
    foreach ($clean as $dayName) {
        $codes[] = $codeMap[$dayName] ?? substr($dayName, 0, 2);
    }
    $label = implode('/', $codes);
    if (strlen($label) > 15) {
        $label = implode('', $codes);
    }
    return substr($label, 0, 15);
}

/**
 * Check whether two TIME_SLOT IDs overlap on at least one shared weekday and overlapping clock range.
 */
function doTimeSlotsConflict(mysqli $conn, int $slotIdA, int $slotIdB): bool {
    if ($slotIdA <= 0 || $slotIdB <= 0) {
        return false;
    }
    $stmt = $conn->prepare("
        SELECT 1
        FROM TIME_SLOT ts1
        JOIN PERIOD p1 ON ts1.Period_ID = p1.Period_ID
        JOIN TIME_SLOT_DAY tsd1 ON ts1.Time_Slot_ID = tsd1.Time_Slot_ID
        JOIN TIME_SLOT_DAY tsd2 ON tsd1.Day_ID = tsd2.Day_ID
        JOIN TIME_SLOT ts2 ON tsd2.Time_Slot_ID = ts2.Time_Slot_ID
        JOIN PERIOD p2 ON ts2.Period_ID = p2.Period_ID
        WHERE ts1.Time_Slot_ID = ?
          AND ts2.Time_Slot_ID = ?
          AND p1.Start_Time < p2.End_Time
          AND p1.End_Time > p2.Start_Time
        LIMIT 1
    ");
    $stmt->bind_param("ii", $slotIdA, $slotIdB);
    $stmt->execute();
    $conflict = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $conflict;
}

/**
 * Build an adjacency map [Time_Slot_ID => [conflicting Time_Slot_IDs...]] via one SQL self-join.
 */
function getTimeSlotConflictMap(mysqli $conn): array {
    $stmt = $conn->prepare("
        SELECT DISTINCT ts1.Time_Slot_ID AS slot_a, ts2.Time_Slot_ID AS slot_b
        FROM TIME_SLOT ts1
        JOIN PERIOD p1 ON ts1.Period_ID = p1.Period_ID
        JOIN TIME_SLOT_DAY tsd1 ON ts1.Time_Slot_ID = tsd1.Time_Slot_ID
        JOIN TIME_SLOT_DAY tsd2 ON tsd1.Day_ID = tsd2.Day_ID
        JOIN TIME_SLOT ts2 ON tsd2.Time_Slot_ID = ts2.Time_Slot_ID
        JOIN PERIOD p2 ON ts2.Period_ID = p2.Period_ID
        WHERE p1.Start_Time < p2.End_Time
          AND p1.End_Time > p2.Start_Time
        ORDER BY ts1.Time_Slot_ID ASC, ts2.Time_Slot_ID ASC
    ");
    $stmt->execute();
    $res = $stmt->get_result();

    $map = [];
    while ($row = $res->fetch_assoc()) {
        $a = (int)$row['slot_a'];
        $b = (int)$row['slot_b'];
        if (!isset($map[$a])) {
            $map[$a] = [$a];
        }
        if (!in_array($b, $map[$a], true)) {
            $map[$a][] = $b;
        }
    }
    $stmt->close();
    return $map;
}

/**
 * Check if a faculty member has an overlapping active section in the same semester.
 */
function hasFacultyTimeConflict(
    mysqli $conn,
    int $facultyId,
    int $semesterId,
    int $timeSlotId,
    ?int $excludeCrn = null,
    bool $forUpdate = false
): bool {
    $sql = "
        SELECT 1
        FROM COURSE_SECTIONS cs
        JOIN TIME_SLOT ts_exist ON cs.Time_Slot_ID = ts_exist.Time_Slot_ID
        JOIN PERIOD p_exist ON ts_exist.Period_ID = p_exist.Period_ID
        JOIN TIME_SLOT_DAY tsd_exist ON ts_exist.Time_Slot_ID = tsd_exist.Time_Slot_ID
        JOIN TIME_SLOT ts_new ON ts_new.Time_Slot_ID = ?
        JOIN PERIOD p_new ON ts_new.Period_ID = p_new.Period_ID
        JOIN TIME_SLOT_DAY tsd_new ON ts_new.Time_Slot_ID = tsd_new.Time_Slot_ID
        WHERE cs.Semester_ID = ?
          AND cs.Faculty_ID = ?
          AND COALESCE(cs.Status, 'Active') <> 'Cancelled'
          AND tsd_exist.Day_ID = tsd_new.Day_ID
          AND p_exist.Start_Time < p_new.End_Time
          AND p_exist.End_Time > p_new.Start_Time
    ";
    if ($excludeCrn !== null) {
        $sql .= " AND cs.CRN <> ?";
    }
    $sql .= " LIMIT 1" . ($forUpdate ? " FOR UPDATE" : "");

    $stmt = $conn->prepare($sql);
    if ($excludeCrn !== null) {
        $stmt->bind_param("iiii", $timeSlotId, $semesterId, $facultyId, $excludeCrn);
    } else {
        $stmt->bind_param("iii", $timeSlotId, $semesterId, $facultyId);
    }
    $stmt->execute();
    $conflict = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $conflict;
}

/**
 * Check if a classroom has an overlapping active section in the same semester.
 */
function hasRoomTimeConflict(
    mysqli $conn,
    string $roomId,
    int $semesterId,
    int $timeSlotId,
    ?int $excludeCrn = null,
    bool $forUpdate = false
): bool {
    $sql = "
        SELECT 1
        FROM COURSE_SECTIONS cs
        JOIN TIME_SLOT ts_exist ON cs.Time_Slot_ID = ts_exist.Time_Slot_ID
        JOIN PERIOD p_exist ON ts_exist.Period_ID = p_exist.Period_ID
        JOIN TIME_SLOT_DAY tsd_exist ON ts_exist.Time_Slot_ID = tsd_exist.Time_Slot_ID
        JOIN TIME_SLOT ts_new ON ts_new.Time_Slot_ID = ?
        JOIN PERIOD p_new ON ts_new.Period_ID = p_new.Period_ID
        JOIN TIME_SLOT_DAY tsd_new ON ts_new.Time_Slot_ID = tsd_new.Time_Slot_ID
        WHERE cs.Semester_ID = ?
          AND cs.Room_ID = ?
          AND COALESCE(cs.Status, 'Active') <> 'Cancelled'
          AND tsd_exist.Day_ID = tsd_new.Day_ID
          AND p_exist.Start_Time < p_new.End_Time
          AND p_exist.End_Time > p_new.Start_Time
    ";
    if ($excludeCrn !== null) {
        $sql .= " AND cs.CRN <> ?";
    }
    $sql .= " LIMIT 1" . ($forUpdate ? " FOR UPDATE" : "");

    $stmt = $conn->prepare($sql);
    if ($excludeCrn !== null) {
        $stmt->bind_param("iisi", $timeSlotId, $semesterId, $roomId, $excludeCrn);
    } else {
        $stmt->bind_param("iis", $timeSlotId, $semesterId, $roomId);
    }
    $stmt->execute();
    $conflict = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $conflict;
}

/**
 * Check if a student is already enrolled in an overlapping section for the same semester.
 * Returns [CRN, Course_ID, Course_Name, Time_Slot_Day, Start_Time, End_Time] or null.
 */
function hasStudentTimeConflict(
    mysqli $conn,
    int $studentId,
    int $semesterId,
    int $timeSlotId,
    ?int $excludeCrn = null
): ?array {
    $sql = "
        SELECT cs.CRN, cs.Course_ID, c.Course_Name,
               ts_exist.Time_Slot_Day, p_exist.Start_Time, p_exist.End_Time
        FROM ENROLLMENT e
        JOIN COURSE_SECTIONS cs ON e.CRN = cs.CRN
        JOIN COURSES c ON cs.Course_ID = c.Course_ID
        JOIN TIME_SLOT ts_exist ON cs.Time_Slot_ID = ts_exist.Time_Slot_ID
        JOIN PERIOD p_exist ON ts_exist.Period_ID = p_exist.Period_ID
        JOIN TIME_SLOT_DAY tsd_exist ON ts_exist.Time_Slot_ID = tsd_exist.Time_Slot_ID
        JOIN TIME_SLOT ts_new ON ts_new.Time_Slot_ID = ?
        JOIN PERIOD p_new ON ts_new.Period_ID = p_new.Period_ID
        JOIN TIME_SLOT_DAY tsd_new ON ts_new.Time_Slot_ID = tsd_new.Time_Slot_ID
        WHERE e.Student_ID = ?
          AND cs.Semester_ID = ?
          AND COALESCE(cs.Status, 'Active') <> 'Cancelled'
          AND tsd_exist.Day_ID = tsd_new.Day_ID
          AND p_exist.Start_Time < p_new.End_Time
          AND p_exist.End_Time > p_new.Start_Time
    ";
    if ($excludeCrn !== null) {
        $sql .= " AND cs.CRN <> ?";
    }
    $sql .= " LIMIT 1";

    $stmt = $conn->prepare($sql);
    if ($excludeCrn !== null) {
        $stmt->bind_param("iiii", $timeSlotId, $studentId, $semesterId, $excludeCrn);
    } else {
        $stmt->bind_param("iii", $timeSlotId, $studentId, $semesterId);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Fetch fixed reference rows from DAY ordered by Day_ID.
 */
function getAllDays(mysqli $conn): array {
    $stmt = $conn->prepare("SELECT Day_ID, Weekday FROM DAY ORDER BY Day_ID ASC");
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Fetch all PERIOD rows along with TIME_SLOT and COURSE_SECTIONS usage counts.
 */
function getAllPeriodsWithUsage(mysqli $conn): array {
    $stmt = $conn->prepare("
        SELECT p.Period_ID, p.Start_Time, p.End_Time,
               TIMESTAMPDIFF(MINUTE, p.Start_Time, p.End_Time) AS duration_minutes,
               COUNT(DISTINCT ts.Time_Slot_ID) AS slot_count,
               COUNT(DISTINCT cs.CRN) AS section_count
        FROM PERIOD p
        LEFT JOIN TIME_SLOT ts ON p.Period_ID = ts.Period_ID
        LEFT JOIN COURSE_SECTIONS cs ON ts.Time_Slot_ID = cs.Time_Slot_ID
        GROUP BY p.Period_ID, p.Start_Time, p.End_Time
        ORDER BY p.Start_Time ASC, p.End_Time ASC, p.Period_ID ASC
    ");
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Fetch all TIME_SLOT rows along with joined weekdays, period times, and COURSE_SECTIONS usage count.
 */
function getAllTimeSlotsWithUsage(mysqli $conn): array {
    $stmt = $conn->prepare("
        SELECT ts.Time_Slot_ID, ts.Time_Slot_Day, ts.Period_ID,
               p.Start_Time, p.End_Time,
               GROUP_CONCAT(DISTINCT d.Weekday ORDER BY d.Day_ID ASC SEPARATOR ', ') AS weekdays_list,
               GROUP_CONCAT(DISTINCT d.Day_ID ORDER BY d.Day_ID ASC SEPARATOR ',') AS day_ids_csv,
               COUNT(DISTINCT cs.CRN) AS section_count
        FROM TIME_SLOT ts
        JOIN PERIOD p ON ts.Period_ID = p.Period_ID
        LEFT JOIN TIME_SLOT_DAY tsd ON ts.Time_Slot_ID = tsd.Time_Slot_ID
        LEFT JOIN DAY d ON tsd.Day_ID = d.Day_ID
        LEFT JOIN COURSE_SECTIONS cs ON ts.Time_Slot_ID = cs.Time_Slot_ID
        GROUP BY ts.Time_Slot_ID, ts.Time_Slot_Day, ts.Period_ID, p.Start_Time, p.End_Time
        ORDER BY p.Start_Time ASC, ts.Time_Slot_Day ASC, ts.Time_Slot_ID ASC
    ");
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Validate and normalize an HH:MM or HH:MM:SS string to H:i:s.
 */
function normalizePeriodTimeInput(string $raw): string {
    $trimmed = trim($raw);
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $trimmed, $m)) {
        throw new Exception("Invalid time format provided. Use HH:MM (24-hour).");
    }
    $sec = isset($m[3]) && $m[3] !== '' ? $m[3] : '00';
    return "{$m[1]}:{$m[2]}:{$sec}";
}

/**
 * Find any existing TIME_SLOT ID having the exact same Period_ID and sorted Day_ID set.
 */
function findDuplicateTimeSlot(
    mysqli $conn,
    array $sortedDayIds,
    int $periodId,
    ?int $excludeSlotId = null
): ?int {
    $sql = "SELECT Time_Slot_ID FROM TIME_SLOT WHERE Period_ID = ?";
    if ($excludeSlotId !== null) {
        $sql .= " AND Time_Slot_ID <> ?";
    }
    $sql .= " FOR UPDATE";

    $stmt = $conn->prepare($sql);
    if ($excludeSlotId !== null) {
        $stmt->bind_param("ii", $periodId, $excludeSlotId);
    } else {
        $stmt->bind_param("i", $periodId);
    }
    $stmt->execute();
    $candIds = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (empty($candIds)) {
        return null;
    }

    $dayStmt = $conn->prepare("SELECT Day_ID FROM TIME_SLOT_DAY WHERE Time_Slot_ID = ? ORDER BY Day_ID ASC");
    foreach ($candIds as $row) {
        $cid = (int)$row['Time_Slot_ID'];
        $dayStmt->bind_param("i", $cid);
        $dayStmt->execute();
        $res = $dayStmt->get_result();
        $candDays = [];
        while ($dRow = $res->fetch_assoc()) {
            $candDays[] = (int)$dRow['Day_ID'];
        }
        if ($candDays === $sortedDayIds) {
            $dayStmt->close();
            return $cid;
        }
    }
    $dayStmt->close();
    return null;
}

/**
 * Create a new class period in PERIOD. Overlapping periods are permitted; exact duplicates are rejected.
 */
function createPeriod(
    mysqli $conn,
    string $startRaw,
    string $endRaw,
    int $adminId,
    bool $manageTransaction = true
): int {
    $startTime = normalizePeriodTimeInput($startRaw);
    $endTime   = normalizePeriodTimeInput($endRaw);
    if ($startTime >= $endTime) {
        throw new Exception("Start time must be strictly earlier than end time.");
    }

    $inTransaction = false;
    try {
        if ($manageTransaction) {
            $conn->begin_transaction();
            $inTransaction = true;
        }

        $dupStmt = $conn->prepare("SELECT Period_ID FROM PERIOD WHERE Start_Time = ? AND End_Time = ? FOR UPDATE");
        $dupStmt->bind_param("ss", $startTime, $endTime);
        $dupStmt->execute();
        $dupRow = $dupStmt->get_result()->fetch_assoc();
        $dupStmt->close();
        if ($dupRow) {
            throw new Exception("A period with that exact start and end time already exists (Period #{$dupRow['Period_ID']}).");
        }

        $maxStmt = $conn->prepare("SELECT Period_ID FROM PERIOD ORDER BY Period_ID DESC LIMIT 1 FOR UPDATE");
        $maxStmt->execute();
        $maxRow = $maxStmt->get_result()->fetch_assoc();
        $maxStmt->close();
        $newPeriodId = $maxRow ? ((int)$maxRow['Period_ID'] + 1) : 1;

        $insStmt = $conn->prepare("INSERT INTO PERIOD (Period_ID, Start_Time, End_Time) VALUES (?, ?, ?)");
        $insStmt->bind_param("iss", $newPeriodId, $startTime, $endTime);
        $insStmt->execute();
        $insStmt->close();

        logAdminActivity($conn, $adminId, 'Period', $newPeriodId, 'Create', "Created Period #{$newPeriodId} ({$startTime} - {$endTime})");

        if ($manageTransaction) {
            $conn->commit();
            $inTransaction = false;
        }
        return $newPeriodId;
    } catch (Exception $e) {
        if ($manageTransaction && $inTransaction) {
            $conn->rollback();
            $inTransaction = false;
        }
        throw $e;
    }
}

/**
 * Update an unused class period (strictly blocked if any COURSE_SECTIONS row uses it).
 */
function updatePeriod(
    mysqli $conn,
    int $periodId,
    string $startRaw,
    string $endRaw,
    int $adminId,
    bool $manageTransaction = true
): void {
    if ($periodId <= 0) {
        throw new Exception("Valid Period ID required.");
    }
    $startTime = normalizePeriodTimeInput($startRaw);
    $endTime   = normalizePeriodTimeInput($endRaw);
    if ($startTime >= $endTime) {
        throw new Exception("Start time must be strictly earlier than end time.");
    }

    $inTransaction = false;
    try {
        if ($manageTransaction) {
            $conn->begin_transaction();
            $inTransaction = true;
        }

        $lockStmt = $conn->prepare("SELECT Period_ID FROM PERIOD WHERE Period_ID = ? FOR UPDATE");
        $lockStmt->bind_param("i", $periodId);
        $lockStmt->execute();
        $exists = (bool)$lockStmt->get_result()->fetch_row();
        $lockStmt->close();
        if (!$exists) {
            throw new Exception("Period #{$periodId} was not found.");
        }

        $secChk = $conn->prepare("
            SELECT cs.CRN
            FROM TIME_SLOT ts
            JOIN COURSE_SECTIONS cs ON ts.Time_Slot_ID = cs.Time_Slot_ID
            WHERE ts.Period_ID = ?
            LIMIT 1
            FOR UPDATE
        ");
        $secChk->bind_param("i", $periodId);
        $secChk->execute();
        $hasSec = (bool)$secChk->get_result()->fetch_row();
        $secChk->close();
        if ($hasSec) {
            $cntStmt = $conn->prepare("
                SELECT COUNT(DISTINCT cs.CRN) AS cnt
                FROM TIME_SLOT ts
                JOIN COURSE_SECTIONS cs ON ts.Time_Slot_ID = cs.Time_Slot_ID
                WHERE ts.Period_ID = ?
            ");
            $cntStmt->bind_param("i", $periodId);
            $cntStmt->execute();
            $cnt = (int)($cntStmt->get_result()->fetch_assoc()['cnt'] ?? 1);
            $cntStmt->close();
            throw new Exception("Cannot edit Period #{$periodId}: referenced by {$cnt} course section(s) across semesters.");
        }

        $dupStmt = $conn->prepare("SELECT Period_ID FROM PERIOD WHERE Start_Time = ? AND End_Time = ? AND Period_ID <> ? FOR UPDATE");
        $dupStmt->bind_param("ssi", $startTime, $endTime, $periodId);
        $dupStmt->execute();
        $dupRow = $dupStmt->get_result()->fetch_assoc();
        $dupStmt->close();
        if ($dupRow) {
            throw new Exception("Another period already exists with that exact start and end time (Period #{$dupRow['Period_ID']}).");
        }

        $updStmt = $conn->prepare("UPDATE PERIOD SET Start_Time = ?, End_Time = ? WHERE Period_ID = ?");
        $updStmt->bind_param("ssi", $startTime, $endTime, $periodId);
        $updStmt->execute();
        $updStmt->close();

        logAdminActivity($conn, $adminId, 'Period', $periodId, 'Update', "Updated Period #{$periodId} to {$startTime} - {$endTime}");

        if ($manageTransaction) {
            $conn->commit();
            $inTransaction = false;
        }
    } catch (Exception $e) {
        if ($manageTransaction && $inTransaction) {
            $conn->rollback();
            $inTransaction = false;
        }
        throw $e;
    }
}

/**
 * Delete an unused class period (strictly blocked if any TIME_SLOT or COURSE_SECTIONS references it).
 */
function deletePeriod(
    mysqli $conn,
    int $periodId,
    int $adminId,
    bool $manageTransaction = true
): void {
    if ($periodId <= 0) {
        throw new Exception("Valid Period ID required.");
    }

    $inTransaction = false;
    try {
        if ($manageTransaction) {
            $conn->begin_transaction();
            $inTransaction = true;
        }

        $lockStmt = $conn->prepare("SELECT Start_Time, End_Time FROM PERIOD WHERE Period_ID = ? FOR UPDATE");
        $lockStmt->bind_param("i", $periodId);
        $lockStmt->execute();
        $pRow = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();
        if (!$pRow) {
            throw new Exception("Period #{$periodId} was not found.");
        }

        $slotChk = $conn->prepare("SELECT Time_Slot_ID FROM TIME_SLOT WHERE Period_ID = ? LIMIT 1 FOR UPDATE");
        $slotChk->bind_param("i", $periodId);
        $slotChk->execute();
        $hasSlot = (bool)$slotChk->get_result()->fetch_row();
        $slotChk->close();

        $secChk = $conn->prepare("
            SELECT cs.CRN
            FROM TIME_SLOT ts
            JOIN COURSE_SECTIONS cs ON ts.Time_Slot_ID = cs.Time_Slot_ID
            WHERE ts.Period_ID = ?
            LIMIT 1
            FOR UPDATE
        ");
        $secChk->bind_param("i", $periodId);
        $secChk->execute();
        $hasSec = (bool)$secChk->get_result()->fetch_row();
        $secChk->close();

        if ($hasSlot || $hasSec) {
            $cntStmt = $conn->prepare("
                SELECT COUNT(DISTINCT ts.Time_Slot_ID) AS slot_cnt,
                       COUNT(DISTINCT cs.CRN) AS sec_cnt
                FROM TIME_SLOT ts
                LEFT JOIN COURSE_SECTIONS cs ON ts.Time_Slot_ID = cs.Time_Slot_ID
                WHERE ts.Period_ID = ?
            ");
            $cntStmt->bind_param("i", $periodId);
            $cntStmt->execute();
            $cnts = $cntStmt->get_result()->fetch_assoc();
            $cntStmt->close();
            throw new Exception("Cannot delete Period #{$periodId}: referenced by {$cnts['slot_cnt']} time slot(s) and {$cnts['sec_cnt']} course section(s).");
        }

        $delStmt = $conn->prepare("DELETE FROM PERIOD WHERE Period_ID = ?");
        $delStmt->bind_param("i", $periodId);
        $delStmt->execute();
        $delStmt->close();

        logAdminActivity($conn, $adminId, 'Period', $periodId, 'Delete', "Deleted unused Period #{$periodId} ({$pRow['Start_Time']} - {$pRow['End_Time']})");

        if ($manageTransaction) {
            $conn->commit();
            $inTransaction = false;
        }
    } catch (Exception $e) {
        if ($manageTransaction && $inTransaction) {
            $conn->rollback();
            $inTransaction = false;
        }
        throw $e;
    }
}

/**
 * Validate day IDs against DAY table and return ordered Day_IDs + Weekday names.
 */
function resolveOrderedDaysFromIds(mysqli $conn, array $rawDayIds): array {
    $dayIds = array_values(array_unique(array_filter(array_map('intval', $rawDayIds), fn($d) => $d > 0)));
    sort($dayIds, SORT_NUMERIC);
    if (empty($dayIds)) {
        throw new Exception("Please select at least one university day.");
    }

    $placeholders = implode(',', array_fill(0, count($dayIds), '?'));
    $types = str_repeat('i', count($dayIds));
    $stmt = $conn->prepare("SELECT Day_ID, Weekday FROM DAY WHERE Day_ID IN ({$placeholders}) ORDER BY Day_ID ASC");
    $stmt->bind_param($types, ...$dayIds);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (count($rows) !== count($dayIds)) {
        throw new Exception("One or more selected days do not exist.");
    }

    $orderedIds = [];
    $orderedWeekdays = [];
    foreach ($rows as $r) {
        $orderedIds[] = (int)$r['Day_ID'];
        $orderedWeekdays[] = (string)$r['Weekday'];
    }
    return ['day_ids' => $orderedIds, 'weekdays' => $orderedWeekdays];
}

/**
 * Create a new TIME_SLOT with canonical Time_Slot_Day and atomic TIME_SLOT_DAY rows.
 */
function createTimeSlot(
    mysqli $conn,
    array $rawDayIds,
    int $periodId,
    int $adminId,
    bool $manageTransaction = true
): array {
    if ($periodId <= 0) {
        throw new Exception("Please select a valid class period.");
    }
    $resolved = resolveOrderedDaysFromIds($conn, $rawDayIds);
    $dayIds   = $resolved['day_ids'];
    $weekdays = $resolved['weekdays'];

    $inTransaction = false;
    try {
        if ($manageTransaction) {
            $conn->begin_transaction();
            $inTransaction = true;
        }

        $pStmt = $conn->prepare("SELECT Start_Time, End_Time FROM PERIOD WHERE Period_ID = ? FOR UPDATE");
        $pStmt->bind_param("i", $periodId);
        $pStmt->execute();
        $pRow = $pStmt->get_result()->fetch_assoc();
        $pStmt->close();
        if (!$pRow) {
            throw new Exception("Selected class period does not exist.");
        }

        $dupSlotId = findDuplicateTimeSlot($conn, $dayIds, $periodId, null);
        if ($dupSlotId !== null) {
            throw new Exception("A time slot with that exact day combination and period already exists (Slot #{$dupSlotId}).");
        }

        $label = buildTimeSlotDayLabel($weekdays);

        $maxStmt = $conn->prepare("SELECT Time_Slot_ID FROM TIME_SLOT ORDER BY Time_Slot_ID DESC LIMIT 1 FOR UPDATE");
        $maxStmt->execute();
        $maxRow = $maxStmt->get_result()->fetch_assoc();
        $maxStmt->close();
        $newSlotId = $maxRow ? ((int)$maxRow['Time_Slot_ID'] + 1) : 1;

        $insSlot = $conn->prepare("INSERT INTO TIME_SLOT (Time_Slot_ID, Time_Slot_Day, Period_ID) VALUES (?, ?, ?)");
        $insSlot->bind_param("isi", $newSlotId, $label, $periodId);
        $insSlot->execute();
        $insSlot->close();

        $insDay = $conn->prepare("INSERT INTO TIME_SLOT_DAY (Time_Slot_ID, Day_ID) VALUES (?, ?)");
        foreach ($dayIds as $dId) {
            $insDay->bind_param("ii", $newSlotId, $dId);
            $insDay->execute();
        }
        $insDay->close();

        logAdminActivity(
            $conn,
            $adminId,
            'Time Slot',
            $newSlotId,
            'Create',
            "Created Slot #{$newSlotId}: {$label} ({$pRow['Start_Time']} - {$pRow['End_Time']})"
        );

        if ($manageTransaction) {
            $conn->commit();
            $inTransaction = false;
        }

        return ['time_slot_id' => $newSlotId, 'time_slot_day' => $label];
    } catch (Exception $e) {
        if ($manageTransaction && $inTransaction) {
            $conn->rollback();
            $inTransaction = false;
        }
        throw $e;
    }
}

/**
 * Update an unused TIME_SLOT and atomically replace its TIME_SLOT_DAY rows.
 */
function updateTimeSlot(
    mysqli $conn,
    int $timeSlotId,
    array $rawDayIds,
    int $periodId,
    int $adminId,
    bool $manageTransaction = true
): array {
    if ($timeSlotId <= 0 || $periodId <= 0) {
        throw new Exception("Valid Time Slot ID and Period ID are required.");
    }
    $resolved = resolveOrderedDaysFromIds($conn, $rawDayIds);
    $dayIds   = $resolved['day_ids'];
    $weekdays = $resolved['weekdays'];

    $inTransaction = false;
    try {
        if ($manageTransaction) {
            $conn->begin_transaction();
            $inTransaction = true;
        }

        $lockStmt = $conn->prepare("SELECT Time_Slot_ID FROM TIME_SLOT WHERE Time_Slot_ID = ? FOR UPDATE");
        $lockStmt->bind_param("i", $timeSlotId);
        $lockStmt->execute();
        $exists = (bool)$lockStmt->get_result()->fetch_row();
        $lockStmt->close();
        if (!$exists) {
            throw new Exception("Time Slot #{$timeSlotId} was not found.");
        }

        $secChk = $conn->prepare("SELECT CRN FROM COURSE_SECTIONS WHERE Time_Slot_ID = ? LIMIT 1 FOR UPDATE");
        $secChk->bind_param("i", $timeSlotId);
        $secChk->execute();
        $hasSec = (bool)$secChk->get_result()->fetch_row();
        $secChk->close();
        if ($hasSec) {
            $cntStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM COURSE_SECTIONS WHERE Time_Slot_ID = ?");
            $cntStmt->bind_param("i", $timeSlotId);
            $cntStmt->execute();
            $cnt = (int)($cntStmt->get_result()->fetch_assoc()['cnt'] ?? 1);
            $cntStmt->close();
            throw new Exception("Cannot edit Time Slot #{$timeSlotId}: referenced by {$cnt} course section(s) across semesters.");
        }

        $pStmt = $conn->prepare("SELECT Start_Time, End_Time FROM PERIOD WHERE Period_ID = ? FOR UPDATE");
        $pStmt->bind_param("i", $periodId);
        $pStmt->execute();
        $pRow = $pStmt->get_result()->fetch_assoc();
        $pStmt->close();
        if (!$pRow) {
            throw new Exception("Selected class period does not exist.");
        }

        $dupSlotId = findDuplicateTimeSlot($conn, $dayIds, $periodId, $timeSlotId);
        if ($dupSlotId !== null) {
            throw new Exception("Another time slot already has that exact day combination and period (Slot #{$dupSlotId}).");
        }

        $label = buildTimeSlotDayLabel($weekdays);

        $updSlot = $conn->prepare("UPDATE TIME_SLOT SET Time_Slot_Day = ?, Period_ID = ? WHERE Time_Slot_ID = ?");
        $updSlot->bind_param("sii", $label, $periodId, $timeSlotId);
        $updSlot->execute();
        $updSlot->close();

        $delDays = $conn->prepare("DELETE FROM TIME_SLOT_DAY WHERE Time_Slot_ID = ?");
        $delDays->bind_param("i", $timeSlotId);
        $delDays->execute();
        $delDays->close();

        $insDay = $conn->prepare("INSERT INTO TIME_SLOT_DAY (Time_Slot_ID, Day_ID) VALUES (?, ?)");
        foreach ($dayIds as $dId) {
            $insDay->bind_param("ii", $timeSlotId, $dId);
            $insDay->execute();
        }
        $insDay->close();

        logAdminActivity(
            $conn,
            $adminId,
            'Time Slot',
            $timeSlotId,
            'Update',
            "Updated Slot #{$timeSlotId}: {$label} ({$pRow['Start_Time']} - {$pRow['End_Time']})"
        );

        if ($manageTransaction) {
            $conn->commit();
            $inTransaction = false;
        }

        return ['time_slot_id' => $timeSlotId, 'time_slot_day' => $label];
    } catch (Exception $e) {
        if ($manageTransaction && $inTransaction) {
            $conn->rollback();
            $inTransaction = false;
        }
        throw $e;
    }
}

/**
 * Delete an unused TIME_SLOT (strictly blocked if any COURSE_SECTIONS row uses it).
 */
function deleteTimeSlot(
    mysqli $conn,
    int $timeSlotId,
    int $adminId,
    bool $manageTransaction = true
): void {
    if ($timeSlotId <= 0) {
        throw new Exception("Valid Time Slot ID required.");
    }

    $inTransaction = false;
    try {
        if ($manageTransaction) {
            $conn->begin_transaction();
            $inTransaction = true;
        }

        $lockStmt = $conn->prepare("SELECT Time_Slot_Day, Period_ID FROM TIME_SLOT WHERE Time_Slot_ID = ? FOR UPDATE");
        $lockStmt->bind_param("i", $timeSlotId);
        $lockStmt->execute();
        $tsRow = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();
        if (!$tsRow) {
            throw new Exception("Time Slot #{$timeSlotId} was not found.");
        }

        $secChk = $conn->prepare("SELECT CRN FROM COURSE_SECTIONS WHERE Time_Slot_ID = ? LIMIT 1 FOR UPDATE");
        $secChk->bind_param("i", $timeSlotId);
        $secChk->execute();
        $hasSec = (bool)$secChk->get_result()->fetch_row();
        $secChk->close();
        if ($hasSec) {
            $cntStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM COURSE_SECTIONS WHERE Time_Slot_ID = ?");
            $cntStmt->bind_param("i", $timeSlotId);
            $cntStmt->execute();
            $cnt = (int)($cntStmt->get_result()->fetch_assoc()['cnt'] ?? 1);
            $cntStmt->close();
            throw new Exception("Cannot delete Time Slot #{$timeSlotId}: referenced by {$cnt} course section(s) across semesters.");
        }

        $delDays = $conn->prepare("DELETE FROM TIME_SLOT_DAY WHERE Time_Slot_ID = ?");
        $delDays->bind_param("i", $timeSlotId);
        $delDays->execute();
        $delDays->close();

        $delSlot = $conn->prepare("DELETE FROM TIME_SLOT WHERE Time_Slot_ID = ?");
        $delSlot->bind_param("i", $timeSlotId);
        $delSlot->execute();
        $delSlot->close();

        logAdminActivity(
            $conn,
            $adminId,
            'Time Slot',
            $timeSlotId,
            'Delete',
            "Deleted unused Slot #{$timeSlotId} ({$tsRow['Time_Slot_Day']}, Period #{$tsRow['Period_ID']})"
        );

        if ($manageTransaction) {
            $conn->commit();
            $inTransaction = false;
        }
    } catch (Exception $e) {
        if ($manageTransaction && $inTransaction) {
            $conn->rollback();
            $inTransaction = false;
        }
        throw $e;
    }
}
