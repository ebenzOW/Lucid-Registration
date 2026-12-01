<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Department Management Request Processor
 *
 * Processes department creation, updates, deletion, Department Roster assignments,
 * and Department Leadership / Manager positions using server-side validations
 * and authorization checks.
 */

ob_start();
require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/department_helpers.php';
require_once __DIR__ . '/../includes/audit_helpers.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: manage_departments.php");
    exit;
}

$action = (string) ($_POST['action'] ?? '');
$departmentId = filter_var($_POST['department_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$inTransaction = false;

$rosterAndManagerActions = ['add_roster_member', 'remove_roster_member', 'add_manager', 'remove_manager'];

// Return to the department details page for roster/manager actions or edits from details.
$redirectUrl = 'manage_departments.php';
if (
    ($departmentId !== false && $departmentId !== null) &&
    (in_array($action, $rosterAndManagerActions, true) || ($action === 'update' && ($_POST['return_to'] ?? '') === 'details'))
) {
    $redirectUrl = 'admin_department_details.php?department_id=' . (int)$departmentId;
}

try {
    // Enforce administrator write permission (Security Level >= 2).
    requireAdminWriteAccess();

    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    $expectedToken = (string) ($_SESSION['department_admin_csrf'] ?? '');
    if ($expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
        throw new DomainException('Your form expired or the security token was invalid. Refresh the page and try again.');
    }

    $validActions = array_merge(['create', 'update', 'delete'], $rosterAndManagerActions);
    if (!in_array($action, $validActions, true)) {
        throw new DomainException('Invalid department action.');
    }
    if ($departmentId === false || $departmentId === null) {
        throw new DomainException('Please provide a valid positive Department ID.');
    }

    // -------------------------------------------------------------------------
    // 1. CREATE OR UPDATE DEPARTMENT
    // -------------------------------------------------------------------------
    if ($action === 'create' || $action === 'update') {
        $name = trim((string) ($_POST['department_name'] ?? ''));
        $email = trim((string) ($_POST['department_email'] ?? ''));
        $phone = trim((string) ($_POST['department_phone'] ?? ''));
        $office = trim((string) ($_POST['office_id'] ?? ''));
        $chairRaw = trim((string) ($_POST['chair_id'] ?? ''));

        if ($name === '' || strlen($name) > 100) {
            throw new DomainException('Department name must be between 1 and 100 characters.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            throw new DomainException('Enter a valid department email (100 characters maximum).');
        }
        if ($phone === '' || strlen($phone) > 15) {
            throw new DomainException('Phone number must be between 1 and 15 characters.');
        }
        if (strlen($office) > 15) {
            throw new DomainException('Invalid office ID.');
        }
        $officeId = $office === '' ? null : $office;
        $chairId = null;
        if ($chairRaw !== '') {
            $chairId = filter_var($chairRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($chairId === false) {
                throw new DomainException('Invalid faculty ID for department chair.');
            }
        }

        if ($action === 'create') {
            // A brand-new department has no roster members yet; enforce department membership before Chair appointment.
            if ($chairId !== null) {
                throw new DomainException('A Department Chair must already belong to the department roster. Create the department first, add faculty to its Department Roster, and then assign a Chair.');
            }

            $conn->begin_transaction();
            $inTransaction = true;

            $stmt = $conn->prepare('SELECT 1 FROM DEPARTMENT WHERE Department_ID = ? FOR UPDATE');
            $stmt->bind_param('i', $departmentId);
            $stmt->execute();
            $alreadyExists = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            if ($alreadyExists) {
                throw new DomainException('That Department ID is already in use. Choose a different ID.');
            }

            if ($officeId !== null) {
                $officeChk = $conn->prepare('SELECT Office_ID FROM OFFICE WHERE Office_ID = ? FOR UPDATE');
                $officeChk->bind_param('s', $officeId);
                $officeChk->execute();
                $officeExists = $officeChk->get_result()->fetch_assoc();
                $officeChk->close();
                if (!$officeExists) {
                    throw new DomainException("Selected office '{$officeId}' does not exist.");
                }

                $officeUseStmt = $conn->prepare('SELECT Department_Name FROM DEPARTMENT WHERE Office_ID = ? FOR UPDATE');
                $officeUseStmt->bind_param('s', $officeId);
                $officeUseStmt->execute();
                $existingDept = $officeUseStmt->get_result()->fetch_assoc();
                $officeUseStmt->close();
                if ($existingDept) {
                    throw new DomainException("Office {$officeId} is already assigned to {$existingDept['Department_Name']}. Each office may belong to at most one department.");
                }
            }

            $stmt = $conn->prepare('INSERT INTO DEPARTMENT
                (Department_ID, Department_Name, Department_Email, Department_Phone, Office_ID, Chair_ID)
                VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->bind_param('issssi', $departmentId, $name, $email, $phone, $officeId, $chairId);
            $stmt->execute();
            $stmt->close();

            logAdminActivity(
                $conn,
                (int)$userID,
                'DEPARTMENT',
                $departmentId,
                'Create',
                "Created department '{$name}' (Office: " . ($officeId ?? 'None') . ")"
            );

            $conn->commit();
            $inTransaction = false;
            $success = "Department “{$name}” created successfully. Open its details page to assign faculty to the Department Roster.";
        } else {
            $conn->begin_transaction();
            $inTransaction = true;

            // Lock department record first.
            $stmt = $conn->prepare('SELECT Department_Name, Chair_ID FROM DEPARTMENT WHERE Department_ID = ? FOR UPDATE');
            $stmt->bind_param('i', $departmentId);
            $stmt->execute();
            $deptExisting = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$deptExisting) {
                throw new DomainException('That department does not exist.');
            }

            if ($officeId !== null) {
                $officeChk = $conn->prepare('SELECT Office_ID FROM OFFICE WHERE Office_ID = ? FOR UPDATE');
                $officeChk->bind_param('s', $officeId);
                $officeChk->execute();
                $officeExists = $officeChk->get_result()->fetch_assoc();
                $officeChk->close();
                if (!$officeExists) {
                    throw new DomainException("Selected office '{$officeId}' does not exist.");
                }

                $officeUseStmt = $conn->prepare('SELECT Department_Name FROM DEPARTMENT WHERE Office_ID = ? AND Department_ID <> ? FOR UPDATE');
                $officeUseStmt->bind_param('si', $officeId, $departmentId);
                $officeUseStmt->execute();
                $existingDept = $officeUseStmt->get_result()->fetch_assoc();
                $officeUseStmt->close();
                if ($existingDept) {
                    throw new DomainException("Office {$officeId} is already assigned to {$existingDept['Department_Name']}. Each office may belong to at most one department.");
                }
            }

            if ($chairId !== null) {
                // Verify Chair is on this department's roster
                $rosterChk = $conn->prepare('SELECT 1 FROM DEPARTMENT_ROSTER WHERE Department_ID = ? AND Faculty_ID = ? FOR UPDATE');
                $rosterChk->bind_param('ii', $departmentId, $chairId);
                $rosterChk->execute();
                $onRoster = $rosterChk->get_result()->fetch_row() !== null;
                $rosterChk->close();
                if (!$onRoster) {
                    throw new DomainException('Only faculty assigned to this department\'s roster can be appointed as Department Chair. Add them to the Department Roster first.');
                }

                // Verify Full-Time eligibility (FACULTY + FULL_TIME_FACULTY)
                $facStmt = $conn->prepare('
                    SELECT f.Faculty_ID, f.Faculty_Type, ftf.Faculty_ID AS FT_ID,
                           u.User_FName, u.User_LName
                    FROM FACULTY f
                    JOIN `USER` u ON f.Faculty_ID = u.User_ID
                    LEFT JOIN FULL_TIME_FACULTY ftf ON f.Faculty_ID = ftf.Faculty_ID
                    WHERE f.Faculty_ID = ?
                    FOR UPDATE
                ');
                $facStmt->bind_param('i', $chairId);
                $facStmt->execute();
                $facRow = $facStmt->get_result()->fetch_assoc();
                $facStmt->close();
                if (!$facRow) {
                    throw new DomainException('The selected Department Chair faculty record could not be found.');
                }
                if (strcasecmp((string)$facRow['Faculty_Type'], 'Full-Time') !== 0 || $facRow['FT_ID'] === null) {
                    throw new DomainException(
                        "{$facRow['User_FName']} {$facRow['User_LName']} is {$facRow['Faculty_Type']} faculty. Only Full-Time faculty may be appointed as Department Chair."
                    );
                }

                // Verify 1..1 Chair uniqueness across all departments
                $otherChairStmt = $conn->prepare('SELECT Department_Name FROM DEPARTMENT WHERE Chair_ID = ? AND Department_ID <> ? FOR UPDATE');
                $otherChairStmt->bind_param('ii', $chairId, $departmentId);
                $otherChairStmt->execute();
                $otherDept = $otherChairStmt->get_result()->fetch_assoc();
                $otherChairStmt->close();
                if ($otherDept) {
                    throw new DomainException(
                        "{$facRow['User_FName']} {$facRow['User_LName']} is already Chair of {$otherDept['Department_Name']}. A faculty member can chair at most one department at a time."
                    );
                }
            }

            $stmt = $conn->prepare('UPDATE DEPARTMENT
                SET Department_Name = ?, Department_Email = ?, Department_Phone = ?, Office_ID = ?, Chair_ID = ?
                WHERE Department_ID = ?');
            $stmt->bind_param('ssssii', $name, $email, $phone, $officeId, $chairId, $departmentId);
            $stmt->execute();
            $stmt->close();

            // Keep DEPARTMENT.Chair_ID and DEPARTMENT_MANAGERS in sync without violating PK (Department_ID, Faculty_ID)
            $delChairMgr = $conn->prepare("DELETE FROM DEPARTMENT_MANAGERS WHERE Department_ID = ? AND LOWER(Role) IN ('chair', 'department chair')");
            $delChairMgr->bind_param('i', $departmentId);
            $delChairMgr->execute();
            $delChairMgr->close();

            if ($chairId !== null) {
                $chairRole = 'Chair';
                $syncChairMgr = $conn->prepare('
                    INSERT INTO DEPARTMENT_MANAGERS (Department_ID, Faculty_ID, Role)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE Role = VALUES(Role)
                ');
                $syncChairMgr->bind_param('iis', $departmentId, $chairId, $chairRole);
                $syncChairMgr->execute();
                $syncChairMgr->close();
            }

            logAdminActivity(
                $conn,
                (int)$userID,
                'DEPARTMENT',
                $departmentId,
                'Update',
                "Updated department '{$name}' (Office: " . ($officeId ?? 'None') . ", Chair_ID: " . ($chairId !== null ? $chairId : 'None') . ")"
            );

            $conn->commit();
            $inTransaction = false;
            $success = "Department “{$name}” updated successfully.";
        }

    // -------------------------------------------------------------------------
    // 2. ADD FACULTY TO DEPARTMENT ROSTER
    // -------------------------------------------------------------------------
    } elseif ($action === 'add_roster_member') {
        $facultyId = filter_var($_POST['faculty_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $percentRaw = trim((string) ($_POST['percent_time'] ?? '100'));
        $dateRaw = trim((string) ($_POST['date_of_assignment'] ?? date('Y-m-d')));

        if ($facultyId === false || $facultyId === null) {
            throw new DomainException('Please select a valid faculty member to assign.');
        }
        if (!is_numeric($percentRaw) || (float)$percentRaw <= 0 || (float)$percentRaw > 100) {
            throw new DomainException('Percent time must be a number between 1 and 100.');
        }
        $percentTime = round((float)$percentRaw, 2);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw)) {
            $dateRaw = date('Y-m-d');
        }

        $conn->begin_transaction();
        $inTransaction = true;

        // Verify department exists
        $deptStmt = $conn->prepare('SELECT Department_Name FROM DEPARTMENT WHERE Department_ID = ? FOR UPDATE');
        $deptStmt->bind_param('i', $departmentId);
        $deptStmt->execute();
        $deptRow = $deptStmt->get_result()->fetch_assoc();
        $deptStmt->close();
        if (!$deptRow) {
            throw new DomainException('The selected department does not exist.');
        }

        // Verify faculty exists and check Faculty_Type for institutional department cap
        $facStmt = $conn->prepare('
            SELECT f.Faculty_ID, f.Faculty_Type, u.User_FName, u.User_LName
            FROM FACULTY f
            JOIN `USER` u ON f.Faculty_ID = u.User_ID
            WHERE f.Faculty_ID = ?
            FOR UPDATE
        ');
        $facStmt->bind_param('i', $facultyId);
        $facStmt->execute();
        $facRow = $facStmt->get_result()->fetch_assoc();
        $facStmt->close();
        if (!$facRow) {
            throw new DomainException('The selected faculty member could not be found.');
        }

        if (isFacultyInDepartmentRoster($conn, (int)$departmentId, (int)$facultyId)) {
            throw new DomainException($facRow['User_FName'] . ' ' . $facRow['User_LName'] . ' is already assigned to this department\'s roster.');
        }

        // Enforce institutional cap: Part-Time max 1 department; Full-Time max 3 departments.
        $cntStmt = $conn->prepare('SELECT COUNT(*) AS dept_count FROM DEPARTMENT_ROSTER WHERE Faculty_ID = ? FOR UPDATE');
        $cntStmt->bind_param('i', $facultyId);
        $cntStmt->execute();
        $currentDeptCount = (int)($cntStmt->get_result()->fetch_assoc()['dept_count'] ?? 0);
        $cntStmt->close();

        $isPartTime = (stripos((string)$facRow['Faculty_Type'], 'Part') !== false);
        $maxDepts = $isPartTime ? 1 : 3;
        if ($currentDeptCount >= $maxDepts) {
            $typeLabel = $isPartTime ? 'Part-Time' : 'Full-Time';
            throw new DomainException(
                "Cannot assign {$facRow['User_FName']} {$facRow['User_LName']}: {$typeLabel} faculty may belong to at most {$maxDepts} department(s) (currently assigned to {$currentDeptCount})."
            );
        }

        // Enforce total Percent_Time <= 100% across all departments
        $pctStmt = $conn->prepare('SELECT COALESCE(SUM(Percent_Time), 0) AS total_pct FROM DEPARTMENT_ROSTER WHERE Faculty_ID = ? FOR UPDATE');
        $pctStmt->bind_param('i', $facultyId);
        $pctStmt->execute();
        $currentTotalPct = (float)($pctStmt->get_result()->fetch_assoc()['total_pct'] ?? 0);
        $pctStmt->close();

        if (round($currentTotalPct + $percentTime, 2) > 100.0) {
            $remainingPct = max(0.0, round(100.0 - $currentTotalPct, 2));
            throw new DomainException(
                "Cannot assign {$facRow['User_FName']} {$facRow['User_LName']} at {$percentTime}%: already allocated {$currentTotalPct}% across departments ({$remainingPct}% remaining)."
            );
        }

        $insStmt = $conn->prepare('
            INSERT INTO DEPARTMENT_ROSTER (Department_ID, Faculty_ID, Date_of_Assignment, Percent_Time)
            VALUES (?, ?, ?, ?)
        ');
        $insStmt->bind_param('iisd', $departmentId, $facultyId, $dateRaw, $percentTime);
        $insStmt->execute();
        $insStmt->close();

        logAdminActivity(
            $conn,
            (int)$userID,
            'DEPARTMENT',
            $departmentId,
            'Add Roster Member',
            "Assigned Faculty #{$facultyId} ({$facRow['User_FName']} {$facRow['User_LName']}) at {$percentTime}% to {$deptRow['Department_Name']}"
        );

        $conn->commit();
        $inTransaction = false;
        $success = "{$facRow['User_FName']} {$facRow['User_LName']} has been assigned to the {$deptRow['Department_Name']} roster.";

    // -------------------------------------------------------------------------
    // 3. REMOVE FACULTY FROM DEPARTMENT ROSTER
    // -------------------------------------------------------------------------
    } elseif ($action === 'remove_roster_member') {
        $facultyId = filter_var($_POST['faculty_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($facultyId === false || $facultyId === null) {
            throw new DomainException('Invalid faculty member specified for removal.');
        }

        $conn->begin_transaction();
        $inTransaction = true;

        // Prevent removing current Department Chair while still appointed as Chair.
        $chairChk = $conn->prepare('SELECT Department_Name, Chair_ID FROM DEPARTMENT WHERE Department_ID = ? FOR UPDATE');
        $chairChk->bind_param('i', $departmentId);
        $chairChk->execute();
        $deptChairRow = $chairChk->get_result()->fetch_assoc();
        $chairChk->close();
        if (!$deptChairRow) {
            throw new DomainException('The selected department does not exist.');
        }
        if ((int)($deptChairRow['Chair_ID'] ?? 0) === (int)$facultyId) {
            throw new DomainException('Cannot remove the current Department Chair from the roster. Unassign or replace the Department Chair first.');
        }

        // Prevent removing faculty who currently hold a position in DEPARTMENT_MANAGERS.
        $mgrChk = $conn->prepare('SELECT Role FROM DEPARTMENT_MANAGERS WHERE Department_ID = ? AND Faculty_ID = ? FOR UPDATE');
        $mgrChk->bind_param('ii', $departmentId, $facultyId);
        $mgrChk->execute();
        $mgrRow = $mgrChk->get_result()->fetch_assoc();
        $mgrChk->close();
        if ($mgrRow) {
            throw new DomainException('Cannot remove this faculty member while they hold the department position "' . $mgrRow['Role'] . '". Remove their position first.');
        }

        $delStmt = $conn->prepare('DELETE FROM DEPARTMENT_ROSTER WHERE Department_ID = ? AND Faculty_ID = ?');
        $delStmt->bind_param('ii', $departmentId, $facultyId);
        $delStmt->execute();
        $affected = $delStmt->affected_rows;
        $delStmt->close();

        if ($affected === 0) {
            throw new DomainException('That faculty member is not currently on this department\'s roster.');
        }

        logAdminActivity(
            $conn,
            (int)$userID,
            'DEPARTMENT',
            $departmentId,
            'Remove Roster Member',
            "Removed Faculty #{$facultyId} from {$deptChairRow['Department_Name']} roster"
        );

        $conn->commit();
        $inTransaction = false;
        $success = 'Faculty member removed from the department roster.';

    // -------------------------------------------------------------------------
    // 4. ASSIGN OTHER DEPARTMENT POSITION (DEPARTMENT_MANAGERS)
    // -------------------------------------------------------------------------
    } elseif ($action === 'add_manager') {
        $facultyId = filter_var($_POST['faculty_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $role = trim((string) ($_POST['role'] ?? ''));

        if ($facultyId === false || $facultyId === null) {
            throw new DomainException('Please select a valid faculty member from the department roster.');
        }
        if ($role === '' || strlen($role) > 50) {
            throw new DomainException('Position title must be between 1 and 50 characters.');
        }
        if (strcasecmp($role, 'Chair') === 0 || strcasecmp($role, 'Department Chair') === 0) {
            throw new DomainException('Department Chair must be appointed via the "Edit Department & Chair" dialog rather than the positions form.');
        }

        $conn->begin_transaction();
        $inTransaction = true;

        $deptChk = $conn->prepare('SELECT Department_Name, Chair_ID FROM DEPARTMENT WHERE Department_ID = ? FOR UPDATE');
        $deptChk->bind_param('i', $departmentId);
        $deptChk->execute();
        $deptRow = $deptChk->get_result()->fetch_assoc();
        $deptChk->close();
        if (!$deptRow) {
            throw new DomainException('The selected department does not exist.');
        }
        if ((int)($deptRow['Chair_ID'] ?? 0) === (int)$facultyId) {
            throw new DomainException('This faculty member is already appointed as Department Chair. Change the Department Chair first before assigning a different position.');
        }

        // Strictly enforce department roster membership before assigning any position.
        if (!isFacultyInDepartmentRoster($conn, (int)$departmentId, (int)$facultyId)) {
            throw new DomainException('Only faculty assigned to this department\'s roster can be assigned to a department position. Add them to the Department Roster first.');
        }

        $stmt = $conn->prepare('
            INSERT INTO DEPARTMENT_MANAGERS (Department_ID, Faculty_ID, Role)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE Role = VALUES(Role)
        ');
        $stmt->bind_param('iis', $departmentId, $facultyId, $role);
        $stmt->execute();
        $stmt->close();

        logAdminActivity(
            $conn,
            (int)$userID,
            'DEPARTMENT',
            $departmentId,
            'Add Manager',
            "Assigned Faculty #{$facultyId} as '{$role}' in {$deptRow['Department_Name']}"
        );

        $conn->commit();
        $inTransaction = false;
        $success = "Department position “{$role}” saved successfully.";

    // -------------------------------------------------------------------------
    // 5. REMOVE OTHER DEPARTMENT POSITION (DEPARTMENT_MANAGERS)
    // -------------------------------------------------------------------------
    } elseif ($action === 'remove_manager') {
        $facultyId = filter_var($_POST['faculty_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($facultyId === false || $facultyId === null) {
            throw new DomainException('Invalid faculty member specified.');
        }

        $conn->begin_transaction();
        $inTransaction = true;

        $deptChk = $conn->prepare('SELECT Department_Name, Chair_ID FROM DEPARTMENT WHERE Department_ID = ? FOR UPDATE');
        $deptChk->bind_param('i', $departmentId);
        $deptChk->execute();
        $deptRow = $deptChk->get_result()->fetch_assoc();
        $deptChk->close();
        if (!$deptRow) {
            throw new DomainException('The selected department does not exist.');
        }
        if ((int)($deptRow['Chair_ID'] ?? 0) === (int)$facultyId) {
            throw new DomainException('Cannot remove the active Department Chair here. Use "Edit Department & Chair" to unassign or change the Chair.');
        }

        $mgrChk = $conn->prepare('SELECT Role FROM DEPARTMENT_MANAGERS WHERE Department_ID = ? AND Faculty_ID = ? FOR UPDATE');
        $mgrChk->bind_param('ii', $departmentId, $facultyId);
        $mgrChk->execute();
        $mgrRow = $mgrChk->get_result()->fetch_assoc();
        $mgrChk->close();
        if (!$mgrRow) {
            throw new DomainException('That department position assignment was not found.');
        }
        if (in_array(strtolower(trim((string)$mgrRow['Role'])), ['chair', 'department chair'], true)) {
            throw new DomainException('Cannot remove the active Department Chair here. Use "Edit Department & Chair" to unassign or change the Chair.');
        }

        $stmt = $conn->prepare('DELETE FROM DEPARTMENT_MANAGERS WHERE Department_ID = ? AND Faculty_ID = ?');
        $stmt->bind_param('ii', $departmentId, $facultyId);
        $stmt->execute();
        $stmt->close();

        logAdminActivity(
            $conn,
            (int)$userID,
            'DEPARTMENT',
            $departmentId,
            'Remove Manager',
            "Removed '{$mgrRow['Role']}' position for Faculty #{$facultyId} in {$deptRow['Department_Name']}"
        );

        $conn->commit();
        $inTransaction = false;
        $success = 'Department position removed successfully.';

    // -------------------------------------------------------------------------
    // 6. DELETE DEPARTMENT
    // -------------------------------------------------------------------------
    } else {
        if (($_POST['delete_confirmation'] ?? '') !== 'DELETE') {
            throw new DomainException('To delete a department, type DELETE exactly as shown.');
        }

        // Lock the department before checking for dependent records.
        $conn->begin_transaction();
        $inTransaction = true;
        $stmt = $conn->prepare('SELECT Department_Name FROM DEPARTMENT WHERE Department_ID = ? FOR UPDATE');
        $stmt->bind_param('i', $departmentId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            throw new DomainException('The selected department no longer exists.');
        }

        // Prevent cascading deletes of related academic and personnel records.
        $dependencies = [
            'majors' => ['MAJORS', 'Department_ID'],
            'minors' => ['MINORS', 'Department_ID'],
            'courses' => ['COURSES', 'Department_ID'],
            'student assignments' => ['STUDENT', 'Dept_ID'],
            'faculty assignments' => ['DEPARTMENT_ROSTER', 'Department_ID'],
            'department managers' => ['DEPARTMENT_MANAGERS', 'Department_ID'],
        ];
        $blocking = [];
        foreach ($dependencies as $label => [$table, $column]) {
            $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM `$table` WHERE `$column` = ?");
            $stmt->bind_param('i', $departmentId);
            $stmt->execute();
            $count = (int)$stmt->get_result()->fetch_assoc()['total'];
            $stmt->close();
            if ($count > 0) {
                $blocking[] = "$label ($count)";
            }
        }
        if ($blocking) {
            throw new DomainException('Cannot delete this department while it has linked records: ' . implode(', ', $blocking) . '. Reassign or remove those records first.');
        }

        $stmt = $conn->prepare('DELETE FROM DEPARTMENT WHERE Department_ID = ?');
        $stmt->bind_param('i', $departmentId);
        $stmt->execute();
        $stmt->close();

        logAdminActivity(
            $conn,
            (int)$userID,
            'DEPARTMENT',
            $departmentId,
            'Delete',
            "Deleted department '{$row['Department_Name']}'"
        );

        $conn->commit();
        $inTransaction = false;
        $success = 'Department “' . $row['Department_Name'] . '” deleted successfully.';
    }

    $_SESSION['department_admin_flash'] = ['type' => 'success', 'message' => $success];
} catch (Throwable $e) {
    if ($inTransaction) {
        try {
            $conn->rollback();
            $inTransaction = false;
        } catch (Throwable $ignored) {
            error_log('Failed rolling back department transaction: ' . $ignored->getMessage());
        }
    }
    if ($e instanceof DomainException) {
        $error = $e->getMessage();
    } else {
        error_log('Department CRUD failed: ' . $e->getMessage());
        $error = 'The operation could not be completed. Check that the department information is valid and any selected office or faculty member exists.';
    }
    $_SESSION['department_admin_flash'] = ['type' => 'danger', 'message' => $error];
}

header("Location: " . $redirectUrl, true, 303);
exit;
