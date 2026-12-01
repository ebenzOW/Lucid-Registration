<?php
/**
 * Read-only public department catalog helpers.
 * Uses the DEPARTMENT, MAJORS, and MINORS tables.
 */

require_once __DIR__ . '/ui_helpers.php';

function getAllDepartments(mysqli $conn): array
{
    $stmt = $conn->prepare(
        'SELECT Department_ID, Department_Name, Course_Prefix
         FROM DEPARTMENT
         ORDER BY Department_Name ASC'
    );
    $stmt->execute();
    $departments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $departments;
}

function getDepartmentById(mysqli $conn, int $departmentId): ?array
{
    $stmt = $conn->prepare(
        'SELECT Department_ID, Department_Name, Course_Prefix, Department_Email, Department_Phone
         FROM DEPARTMENT
         WHERE Department_ID = ?'
    );
    $stmt->bind_param('i', $departmentId);
    $stmt->execute();
    $department = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $department ?: null;
}

function getMajorsByDepartment(mysqli $conn, int $departmentId): array
{
    $stmt = $conn->prepare(
        'SELECT Major_ID, Major_Name, No_Credits_Required
         FROM MAJORS
         WHERE Department_ID = ?
         ORDER BY Major_Name ASC'
    );
    $stmt->bind_param('i', $departmentId);
    $stmt->execute();
    $majors = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $majors;
}

function getMinorsByDepartment(mysqli $conn, int $departmentId): array
{
    $stmt = $conn->prepare(
        'SELECT Minor_ID, Minor_Name, No_Credits_Required
         FROM MINORS
         WHERE Department_ID = ?
         ORDER BY Minor_Name ASC'
    );
    $stmt->bind_param('i', $departmentId);
    $stmt->execute();
    $minors = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $minors;
}

/**
 * Courses offered by this department.
 */
function getCoursesByDepartment(mysqli $conn, int $departmentId): array
{
    $stmt = $conn->prepare(
        'SELECT Course_ID, Course_Name, Course_Description, Course_Credits, Course_Type
         FROM COURSES
         WHERE Department_ID = ?
         ORDER BY Course_ID ASC'
    );
    $stmt->bind_param('i', $departmentId);
    $stmt->execute();
    $courses = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $courses;
}

/**
 * Map each major in a department to its explicitly required courses.
 * Returns [Major_ID => [course rows...]].
 */
function getMajorRequiredCoursesByDepartment(mysqli $conn, int $departmentId): array
{
    $stmt = $conn->prepare(
        'SELECT mr.Major_ID, mr.Min_Grade,
                c.Course_ID, c.Course_Name, c.Course_Description,
                c.Course_Credits, c.Course_Type, d.Department_Name AS Course_Department_Name
         FROM MAJORS AS m
         JOIN MAJOR_REQUIREMENTS AS mr ON mr.Major_ID = m.Major_ID
         JOIN COURSES AS c ON c.Course_ID = mr.Course_ID
         JOIN DEPARTMENT AS d ON d.Department_ID = c.Department_ID
         WHERE m.Department_ID = ?
         ORDER BY mr.Major_ID ASC, c.Course_ID ASC'
    );
    $stmt->bind_param('i', $departmentId);
    $stmt->execute();
    $coursesByMajor = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $course) {
        $coursesByMajor[(int) $course['Major_ID']][] = $course;
    }
    $stmt->close();

    return $coursesByMajor;
}

/**
 * Map each minor in a department to its explicitly required courses.
 * Returns [Minor_ID => [course rows...]].
 */
function getMinorRequiredCoursesByDepartment(mysqli $conn, int $departmentId): array
{
    $stmt = $conn->prepare(
        'SELECT mr.Minor_ID, mr.Min_Grade,
                c.Course_ID, c.Course_Name, c.Course_Description,
                c.Course_Credits, c.Course_Type, d.Department_Name AS Course_Department_Name
         FROM MINORS AS m
         JOIN MINOR_REQUIREMENTS AS mr ON mr.Minor_ID = m.Minor_ID
         JOIN COURSES AS c ON c.Course_ID = mr.Course_ID
         JOIN DEPARTMENT AS d ON d.Department_ID = c.Department_ID
         WHERE m.Department_ID = ?
         ORDER BY mr.Minor_ID ASC, c.Course_ID ASC'
    );
    $stmt->bind_param('i', $departmentId);
    $stmt->execute();
    $coursesByMinor = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $course) {
        $coursesByMinor[(int) $course['Minor_ID']][] = $course;
    }
    $stmt->close();

    return $coursesByMinor;
}

/**
 * Verify whether a faculty member belongs to the specified department's roster.
 */
function isFacultyInDepartmentRoster(mysqli $conn, int $departmentId, int $facultyId): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM DEPARTMENT_ROSTER WHERE Department_ID = ? AND Faculty_ID = ?');
    $stmt->bind_param('ii', $departmentId, $facultyId);
    $stmt->execute();
    $found = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();

    return $found;
}

/**
 * Fetch detailed department record including assigned office and Chair name.
 */
function getDepartmentDetailsById(mysqli $conn, int $departmentId): ?array
{
    $stmt = $conn->prepare(
        "SELECT d.Department_ID, d.Department_Name, d.Course_Prefix, d.Department_Email,
                d.Department_Phone, d.Office_ID, d.Chair_ID,
                b.Building_Name AS Office_Building, r.Room_NO AS Office_Room,
                CONCAT(cu.User_FName, ' ', cu.User_LName) AS Chair_Name
         FROM DEPARTMENT d
         LEFT JOIN OFFICE o ON d.Office_ID = o.Office_ID
         LEFT JOIN ROOM r ON o.Office_ID = r.Room_ID
         LEFT JOIN BUILDING b ON r.Building_ID = b.Building_ID
         LEFT JOIN `USER` cu ON d.Chair_ID = cu.User_ID
         WHERE d.Department_ID = ?"
    );
    $stmt->bind_param('i', $departmentId);
    $stmt->execute();
    $department = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $department ?: null;
}

/**
 * Fetch all faculty currently assigned to a department's roster with Chair eligibility metadata.
 */
function getDepartmentRoster(mysqli $conn, int $departmentId): array
{
    $stmt = $conn->prepare(
        'SELECT dr.Faculty_ID, dr.Date_of_Assignment, dr.Percent_Time,
                f.Faculty_Type, f.Rank, f.Specialty,
                ftf.Faculty_ID AS FT_ID,
                u.User_FName, u.User_LName, l.User_Email,
                dm.Role AS Manager_Role,
                other_d.Department_Name AS Other_Chair_Dept
         FROM DEPARTMENT_ROSTER dr
         JOIN FACULTY f ON dr.Faculty_ID = f.Faculty_ID
         LEFT JOIN FULL_TIME_FACULTY ftf ON f.Faculty_ID = ftf.Faculty_ID
         JOIN `USER` u ON f.Faculty_ID = u.User_ID
         LEFT JOIN LOGIN l ON u.User_ID = l.User_ID
         LEFT JOIN DEPARTMENT_MANAGERS dm
             ON dm.Department_ID = dr.Department_ID AND dm.Faculty_ID = dr.Faculty_ID
         LEFT JOIN DEPARTMENT other_d
             ON other_d.Chair_ID = f.Faculty_ID AND other_d.Department_ID <> dr.Department_ID
         WHERE dr.Department_ID = ?
         ORDER BY u.User_LName ASC, u.User_FName ASC'
    );
    $stmt->bind_param('i', $departmentId);
    $stmt->execute();
    $roster = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $roster;
}

/**
 * Fetch non-Chair department positions from DEPARTMENT_MANAGERS.
 */
function getDepartmentOtherManagers(mysqli $conn, int $departmentId): array
{
    $stmt = $conn->prepare(
        "SELECT dm.Faculty_ID, dm.Role, f.Rank, f.Faculty_Type,
                u.User_FName, u.User_LName
         FROM DEPARTMENT_MANAGERS dm
         JOIN FACULTY f ON dm.Faculty_ID = f.Faculty_ID
         JOIN `USER` u ON f.Faculty_ID = u.User_ID
         WHERE dm.Department_ID = ?
           AND LOWER(dm.Role) NOT IN ('chair', 'department chair')
         ORDER BY dm.Role ASC, u.User_LName ASC"
    );
    $stmt->bind_param('i', $departmentId);
    $stmt->execute();
    $managers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $managers;
}

/**
 * Fetch all campus offices alongside any department currently assigned to each office.
 */
function getAllOfficesWithDepartmentUsage(mysqli $conn): array
{
    $stmt = $conn->prepare(
        'SELECT o.Office_ID, b.Building_Name, r.Room_NO,
                (SELECT d.Department_ID FROM DEPARTMENT d WHERE d.Office_ID = o.Office_ID ORDER BY d.Department_ID ASC LIMIT 1) AS Assigned_Department_ID,
                (SELECT d.Department_Name FROM DEPARTMENT d WHERE d.Office_ID = o.Office_ID ORDER BY d.Department_ID ASC LIMIT 1) AS Assigned_Department_Name
         FROM OFFICE o
         JOIN ROOM r ON o.Office_ID = r.Room_ID
         JOIN BUILDING b ON r.Building_ID = b.Building_ID
         ORDER BY b.Building_Name ASC, r.Room_NO ASC'
    );
    $stmt->execute();
    $offices = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $offices;
}

/**
 * Format a stored Percent_Time decimal cleanly (e.g., 100%, 50%, 33.33%).
 */
function formatPercentTime(float|string|null $pct): string
{
    if ($pct === null || $pct === '') {
        return '0%';
    }
    $formatted = number_format((float)$pct, 2, '.', '');
    $trimmed = rtrim(rtrim($formatted, '0'), '.');
    return ($trimmed === '' ? '0' : $trimmed) . '%';
}

/**
 * Automatically split a faculty member's DEPARTMENT_ROSTER Percent_Time equally across assigned departments.
 * Must be invoked inside the caller's active transaction.
 */
function rebalanceFacultyDepartmentPercentages(mysqli $conn, int $facultyId): void
{
    $cntStmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM DEPARTMENT_ROSTER WHERE Faculty_ID = ? FOR UPDATE');
    $cntStmt->bind_param('i', $facultyId);
    $cntStmt->execute();
    $cnt = (int)($cntStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $cntStmt->close();

    if ($cnt > 0) {
        $pct = round(100.0 / $cnt, 2);
        $updStmt = $conn->prepare('UPDATE DEPARTMENT_ROSTER SET Percent_Time = ? WHERE Faculty_ID = ?');
        $updStmt->bind_param('di', $pct, $facultyId);
        $updStmt->execute();
        $updStmt->close();
    }
}

/**
 * Fetch faculty members not yet on the specified department's roster alongside current department count.
 */
function getAvailableFacultyForDepartment(mysqli $conn, int $departmentId): array
{
    $stmt = $conn->prepare(
        'SELECT f.Faculty_ID, f.Faculty_Type, f.Rank, u.User_FName, u.User_LName,
                (SELECT COUNT(*) FROM DEPARTMENT_ROSTER dr2 WHERE dr2.Faculty_ID = f.Faculty_ID) AS Current_Dept_Count
         FROM FACULTY f
         JOIN `USER` u ON f.Faculty_ID = u.User_ID
         WHERE f.Faculty_ID NOT IN (
             SELECT Faculty_ID FROM DEPARTMENT_ROSTER WHERE Department_ID = ?
         )
         ORDER BY u.User_LName ASC, u.User_FName ASC'
    );
    $stmt->bind_param('i', $departmentId);
    $stmt->execute();
    $faculty = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $faculty;
}
