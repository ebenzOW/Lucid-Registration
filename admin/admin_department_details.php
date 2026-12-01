<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Academic Department Details
 *
 * Displays department info, Department Roster management card,
 * Department Leadership & Positions card (restricted to department roster members),
 * and Majors / Minors.
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/department_helpers.php';
require_once __DIR__ . '/../includes/ui_helpers.php';

$admin_id = (int)$userID;
$canWrite = ((int)($_SESSION['Security_Level'] ?? 1) >= 2);

// Use the same security token and flash messages as the department management page.
if (empty($_SESSION['department_admin_csrf'])) {
    $_SESSION['department_admin_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['department_admin_csrf'];
$flash = $_SESSION['department_admin_flash'] ?? null;
unset($_SESSION['department_admin_flash']);

$offices = [];
$rosterMembers = [];
$departmentManagers = [];
$availableFaculty = [];

$department = null;
$majors = [];
$minors = [];
$departmentCourses = [];
$majorRequiredCourses = [];
$minorRequiredCourses = [];
$errorMessage = null;

$departmentId = filter_input(INPUT_GET, 'department_id', FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]);

if ($departmentId === false || $departmentId === null) {
    http_response_code(400);
    $errorMessage = 'Please choose a valid department.';
} else {
    try {
        // Fetch department information including office and chair name.
        $deptStmt = $conn->prepare("
            SELECT d.Department_ID, d.Department_Name, d.Department_Email,
                   d.Department_Phone, d.Office_ID, d.Chair_ID,
                   b.Building_Name AS Office_Building, r.Room_NO AS Office_Room,
                   CONCAT(cu.User_FName, ' ', cu.User_LName) AS Chair_Name
            FROM DEPARTMENT d
            LEFT JOIN OFFICE o ON d.Office_ID = o.Office_ID
            LEFT JOIN ROOM r ON o.Office_ID = r.Room_ID
            LEFT JOIN BUILDING b ON r.Building_ID = b.Building_ID
            LEFT JOIN `USER` cu ON d.Chair_ID = cu.User_ID
            WHERE d.Department_ID = ?
        ");
        $deptStmt->bind_param('i', $departmentId);
        $deptStmt->execute();
        $department = $deptStmt->get_result()->fetch_assoc();
        $deptStmt->close();

        if (!$department) {
            http_response_code(404);
            $errorMessage = 'This department could not be found.';
        } else {
            $majors = getMajorsByDepartment($conn, $departmentId);
            $minors = getMinorsByDepartment($conn, $departmentId);
            $departmentCourses = getCoursesByDepartment($conn, $departmentId);
            $majorRequiredCourses = getMajorRequiredCoursesByDepartment($conn, $departmentId);
            $minorRequiredCourses = getMinorRequiredCoursesByDepartment($conn, $departmentId);

            // Fetch current Department Roster members (used for Roster Card AND Chair/Position dropdowns).
            $rosterStmt = $conn->prepare("
                SELECT dr.Faculty_ID, dr.Date_of_Assignment, dr.Percent_Time,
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
                ORDER BY u.User_LName ASC, u.User_FName ASC
            ");
            $rosterStmt->bind_param('i', $departmentId);
            $rosterStmt->execute();
            $rosterMembers = $rosterStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $rosterStmt->close();

            // Fetch other Department Positions (DEPARTMENT_MANAGERS, excluding synced Chair role).
            $mgrStmt = $conn->prepare("
                SELECT dm.Faculty_ID, dm.Role, f.Rank, f.Faculty_Type,
                       u.User_FName, u.User_LName
                FROM DEPARTMENT_MANAGERS dm
                JOIN FACULTY f ON dm.Faculty_ID = f.Faculty_ID
                JOIN `USER` u ON f.Faculty_ID = u.User_ID
                WHERE dm.Department_ID = ?
                  AND LOWER(dm.Role) NOT IN ('chair', 'department chair')
                ORDER BY dm.Role ASC, u.User_LName ASC
            ");
            $mgrStmt->bind_param('i', $departmentId);
            $mgrStmt->execute();
            $departmentManagers = $mgrStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $mgrStmt->close();

            if ($canWrite) {
                // Dropdown options for offices.
                $officeStmt = $conn->prepare("
                    SELECT o.Office_ID, b.Building_Name, r.Room_NO
                    FROM OFFICE o
                    JOIN ROOM r ON o.Office_ID = r.Room_ID
                    JOIN BUILDING b ON r.Building_ID = b.Building_ID
                    ORDER BY b.Building_Name ASC, r.Room_NO ASC
                ");
                $officeStmt->execute();
                $offices = $officeStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $officeStmt->close();

                // Faculty NOT yet assigned to this department (for the Department Roster assignment card).
                $availStmt = $conn->prepare("
                    SELECT f.Faculty_ID, f.Faculty_Type, f.Rank, u.User_FName, u.User_LName,
                           (SELECT COUNT(*) FROM DEPARTMENT_ROSTER dr2 WHERE dr2.Faculty_ID = f.Faculty_ID) AS Current_Dept_Count,
                           (SELECT COALESCE(SUM(dr3.Percent_Time), 0) FROM DEPARTMENT_ROSTER dr3 WHERE dr3.Faculty_ID = f.Faculty_ID) AS Current_Total_Percent
                    FROM FACULTY f
                    JOIN `USER` u ON f.Faculty_ID = u.User_ID
                    WHERE f.Faculty_ID NOT IN (
                        SELECT Faculty_ID FROM DEPARTMENT_ROSTER WHERE Department_ID = ?
                    )
                    ORDER BY u.User_LName ASC, u.User_FName ASC
                ");
                $availStmt->bind_param('i', $departmentId);
                $availStmt->execute();
                $availableFaculty = $availStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $availStmt->close();
            }
        }
    } catch (Throwable $e) {
        error_log('Admin department details error: ' . $e->getMessage());
        http_response_code(503);
        $errorMessage = 'Unable to load department information right now.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $department ? escapeHtml($department['Department_Name']) : 'Department Details' ?> | Lucid University Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light d-flex flex-column min-vh-100">
   <!-- Why: Passing 'manage_departments.php' keeps the "Departments" nav tab active while viewing an individual department detail page.-->
    <?= renderAdminNavbar($conn, $admin_id, 'manage_departments.php') ?>

    <main class="container-fluid px-lg-5 mb-5 flex-grow-1">
        <?php if ($flash): ?>
            <div class="alert alert-<?= ($flash['type'] ?? '') === 'success' ? 'success' : 'danger' ?> alert-dismissible fade show" role="alert">
                <?= escapeHtml($flash['message'] ?? '') ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>
        <?php if ($errorMessage): ?>
            <div class="d-flex justify-content-end mb-4">
                <a href="manage_departments.php" class="btn btn-outline-secondary btn-sm">&larr; Back to Departments</a>
            </div>
            <div class="alert alert-warning"><?= escapeHtml($errorMessage) ?></div>
        <?php else: ?>
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
                <div>
                    <h1 class="display-6 fw-bold text-dark mb-2"><?= escapeHtml($department['Department_Name']) ?></h1>
                    <div class="d-flex flex-wrap gap-3 text-secondary small">
                        <span><strong>Email:</strong>
                            <a href="mailto:<?= escapeHtml($department['Department_Email']) ?>"><?= escapeHtml($department['Department_Email']) ?></a>
                        </span>
                        <span><strong>Phone:</strong> <?= escapeHtml($department['Department_Phone']) ?></span>
                        <span><strong>Office:</strong>
                            <?= !empty($department['Office_ID'])
                                ? escapeHtml(trim(($department['Office_Building'] ?? '') . ' ' . ($department['Office_Room'] ?? '')) . ' (' . $department['Office_ID'] . ')')
                                : 'Unassigned' ?>
                        </span>
                        <span><strong>Chair:</strong>
                            <?php if (!empty($department['Chair_ID'])): ?>
                                <a href="../user_profile.php?user_id=<?= (int)$department['Chair_ID'] ?>" class="text-decoration-none fw-semibold">
                                    <?= escapeHtml($department['Chair_Name'] ?? ('Faculty #' . $department['Chair_ID'])) ?>
                                </a>
                            <?php else: ?>
                                <span class="text-muted">Unassigned</span>
                            <?php endif; ?>
                        </span>
                    </div>
                </div>
                <div class="d-flex gap-2">
                    <?php if ($canWrite): ?>
                        <button type="button" class="btn btn-outline-primary btn-sm"
                                data-bs-toggle="modal" data-bs-target="#editDepartmentModal">
                            Edit Department &amp; Chair
                        </button>
                    <?php endif; ?>
                    <a href="manage_departments.php" class="btn btn-outline-secondary btn-sm">&larr; Back to Departments</a>
                </div>
            </div>

            <!-- Department Roster & Leadership Section -->
            <div class="row g-4 mb-4">
                <!-- Department Roster Card -->
                <section class="col-lg-8" aria-labelledby="roster-heading">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white p-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <h2 class="h4 mb-0 fw-bold" id="roster-heading">Department Roster</h2>
                                <small class="text-muted">Assign faculty to this department before appointing them as Chair or other department positions.</small>
                            </div>
                            <span class="badge text-bg-primary fs-6"><?= count($rosterMembers) ?> Faculty</span>
                        </div>
                        <div class="card-body p-4">
                            <?php if ($canWrite): ?>
                                <form action="manage_departments_process.php" method="POST" class="row g-2 align-items-end bg-light border rounded p-3 mb-4">
                                    <input type="hidden" name="action" value="add_roster_member">
                                    <input type="hidden" name="department_id" value="<?= (int)$department['Department_ID'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">

                                    <div class="col-md-5">
                                        <label for="assign-faculty-id" class="form-label small fw-semibold mb-1">Assign Faculty Member</label>
                                        <select id="assign-faculty-id" name="faculty_id" class="form-select form-select-sm" required>
                                            <option value="">-- Select Faculty --</option>
                                            <?php foreach ($availableFaculty as $af):
                                                $isPT = (stripos((string)$af['Faculty_Type'], 'Part') !== false);
                                                $cap = $isPT ? 1 : 3;
                                                $cnt = (int)$af['Current_Dept_Count'];
                                                $totalPct = (float)$af['Current_Total_Percent'];
                                                $remainingPct = max(0.0, round(100.0 - $totalPct, 2));
                                                $atCap = ($cnt >= $cap);
                                                $atPctCap = ($remainingPct <= 0);
                                                $isOptDisabled = ($atCap || $atPctCap);
                                                $capNote = $atCap ? ' - At Cap' : ($atPctCap ? ' - 0% Remaining' : '');
                                            ?>
                                                <option value="<?= (int)$af['Faculty_ID'] ?>"
                                                        data-remaining-pct="<?= escapeHtml((string)$remainingPct) ?>"
                                                        <?= $isOptDisabled ? 'disabled' : '' ?>>
                                                    <?= escapeHtml($af['User_LName'] . ', ' . $af['User_FName']) ?>
                                                    (<?= escapeHtml($af['Faculty_Type']) ?>, <?= $cnt ?>/<?= $cap ?> depts, <?= $remainingPct ?>% remaining<?= $capNote ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-2">
                                        <label for="assign-percent-time" class="form-label small fw-semibold mb-1">% Time</label>
                                        <input type="number" id="assign-percent-time" name="percent_time" class="form-control form-control-sm"
                                               min="1" max="100" step="0.5" value="100" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label for="assign-date" class="form-label small fw-semibold mb-1">Assignment Date</label>
                                        <input type="date" id="assign-date" name="date_of_assignment" class="form-control form-control-sm"
                                               value="<?= date('Y-m-d') ?>" required>
                                    </div>
                                    <div class="col-md-2 d-grid">
                                        <button type="submit" class="btn btn-primary btn-sm fw-semibold">Add to Roster</button>
                                    </div>
                                </form>
                            <?php endif; ?>

                            <?php if (empty($rosterMembers)): ?>
                                <p class="text-secondary mb-0">No faculty members are currently assigned to this department's roster.</p>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Faculty</th>
                                                <th>Rank &amp; Type</th>
                                                <th class="text-center">% Time</th>
                                                <th>Position(s)</th>
                                                <?php if ($canWrite): ?>
                                                    <th class="text-end">Action</th>
                                                <?php endif; ?>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($rosterMembers as $member):
                                                $isChair = ((int)($department['Chair_ID'] ?? 0) === (int)$member['Faculty_ID']);
                                                $mgrRoleStr = trim((string)($member['Manager_Role'] ?? ''));
                                                $hasNonChairRole = ($mgrRoleStr !== '' && !in_array(strtolower($mgrRoleStr), ['chair', 'department chair'], true));
                                                $lockedRemoval = ($isChair || $mgrRoleStr !== '');
                                            ?>
                                                <tr>
                                                    <td>
                                                        <a href="../user_profile.php?user_id=<?= (int)$member['Faculty_ID'] ?>" class="fw-semibold text-decoration-none">
                                                            <?= escapeHtml($member['User_FName'] . ' ' . $member['User_LName']) ?>
                                                        </a>
                                                        <div class="small text-muted">ID #<?= (int)$member['Faculty_ID'] ?> &bull; Since <?= escapeHtml($member['Date_of_Assignment']) ?></div>
                                                    </td>
                                                    <td class="small">
                                                        <div><?= escapeHtml($member['Rank'] ?? 'Faculty') ?></div>
                                                        <span class="badge bg-secondary-subtle text-secondary"><?= escapeHtml($member['Faculty_Type']) ?></span>
                                                    </td>
                                                    <td class="text-center small fw-semibold"><?= number_format((float)$member['Percent_Time'], 0) ?>%</td>
                                                    <td>
                                                        <?php if ($isChair): ?>
                                                            <span class="badge bg-primary">Department Chair</span>
                                                        <?php endif; ?>
                                                        <?php if ($hasNonChairRole): ?>
                                                            <span class="badge bg-info text-dark"><?= escapeHtml($mgrRoleStr) ?></span>
                                                        <?php endif; ?>
                                                        <?php if (!$isChair && !$hasNonChairRole): ?>
                                                            <span class="small text-muted">Faculty Member</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <?php if ($canWrite): ?>
                                                        <td class="text-end">
                                                            <form action="manage_departments_process.php" method="POST" class="d-inline"
                                                                  onsubmit="return confirm('Remove this faculty member from the department roster?');">
                                                                <input type="hidden" name="action" value="remove_roster_member">
                                                                <input type="hidden" name="department_id" value="<?= (int)$department['Department_ID'] ?>">
                                                                <input type="hidden" name="faculty_id" value="<?= (int)$member['Faculty_ID'] ?>">
                                                                <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                                                                <button type="submit" class="btn btn-outline-danger btn-sm"
                                                                        <?= $lockedRemoval ? 'disabled title="Unassign Chair/Position before removing from roster"' : '' ?>>
                                                                    Remove
                                                                </button>
                                                            </form>
                                                        </td>
                                                    <?php endif; ?>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>

                <!-- Department Leadership & Positions Card -->
                <section class="col-lg-4" aria-labelledby="positions-heading">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white p-4 d-flex justify-content-between align-items-center">
                            <div>
                                <h2 class="h5 mb-0 fw-bold" id="positions-heading">Department Positions</h2>
                                <small class="text-muted">Restricted to roster faculty</small>
                            </div>
                            <span class="badge text-bg-secondary"><?= count($departmentManagers) + (!empty($department['Chair_ID']) ? 1 : 0) ?></span>
                        </div>
                        <div class="card-body p-4">
                            <div class="mb-3 pb-3 border-bottom">
                                <div class="small text-muted fw-semibold text-uppercase">Department Chair</div>
                                <?php if (!empty($department['Chair_ID'])): ?>
                                    <div class="fw-semibold mt-1">
                                        <a href="../user_profile.php?user_id=<?= (int)$department['Chair_ID'] ?>" class="text-decoration-none">
                                            <?= escapeHtml($department['Chair_Name'] ?? ('Faculty #' . $department['Chair_ID'])) ?>
                                        </a>
                                    </div>
                                <?php else: ?>
                                    <div class="small text-muted mt-1">No chair assigned. Use <em>Edit Department &amp; Chair</em> to appoint a roster member.</div>
                                <?php endif; ?>
                            </div>

                            <div class="mb-3">
                                <div class="small text-muted fw-semibold text-uppercase mb-2">Other Department Positions</div>
                                <?php if (empty($departmentManagers)): ?>
                                    <p class="small text-muted mb-0">No additional department positions assigned.</p>
                                <?php else: ?>
                                    <ul class="list-group list-group-flush">
                                        <?php foreach ($departmentManagers as $mgr): ?>
                                            <li class="list-group-item px-0 py-2 d-flex justify-content-between align-items-center gap-2">
                                                <div>
                                                    <div class="fw-semibold small"><?= escapeHtml($mgr['Role']) ?></div>
                                                    <a href="../user_profile.php?user_id=<?= (int)$mgr['Faculty_ID'] ?>" class="small text-decoration-none">
                                                        <?= escapeHtml($mgr['User_FName'] . ' ' . $mgr['User_LName']) ?>
                                                    </a>
                                                </div>
                                                <?php if ($canWrite): ?>
                                                    <form action="manage_departments_process.php" method="POST" class="m-0">
                                                        <input type="hidden" name="action" value="remove_manager">
                                                        <input type="hidden" name="department_id" value="<?= (int)$department['Department_ID'] ?>">
                                                        <input type="hidden" name="faculty_id" value="<?= (int)$mgr['Faculty_ID'] ?>">
                                                        <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                                                        <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2">Remove</button>
                                                    </form>
                                                <?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </div>

                            <?php if ($canWrite): ?>
                                <form action="manage_departments_process.php" method="POST" class="bg-light border rounded p-3 mt-3">
                                    <input type="hidden" name="action" value="add_manager">
                                    <input type="hidden" name="department_id" value="<?= (int)$department['Department_ID'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                                    <div class="small fw-semibold mb-2">Assign Roster Member to Position</div>
                                    <div class="mb-2">
                                        <select name="faculty_id" class="form-select form-select-sm" required <?= empty($rosterMembers) ? 'disabled' : '' ?>>
                                            <option value="">-- Select Department Faculty --</option>
                                            <?php foreach ($rosterMembers as $rm):
                                                $isCurrentDeptChair = ((int)($department['Chair_ID'] ?? 0) === (int)$rm['Faculty_ID']);
                                            ?>
                                                <option value="<?= (int)$rm['Faculty_ID'] ?>" <?= $isCurrentDeptChair ? 'disabled' : '' ?>>
                                                    <?= escapeHtml($rm['User_FName'] . ' ' . $rm['User_LName']) ?><?= $isCurrentDeptChair ? ' (Current Chair)' : '' ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="mb-2">
                                        <input type="text" name="role" class="form-control form-control-sm" maxlength="50"
                                               placeholder="e.g. Vice Chair, Graduate Director, Secretary" required <?= empty($rosterMembers) ? 'disabled' : '' ?>>
                                    </div>
                                    <div class="d-grid">
                                        <button type="submit" class="btn btn-outline-primary btn-sm fw-semibold" <?= empty($rosterMembers) ? 'disabled' : '' ?>>
                                            Save Position
                                        </button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>
            </div>

            <!-- Majors & Minors -->
            <div class="row g-4">
                <section class="col-lg-6" aria-labelledby="majors-heading">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white p-4 d-flex justify-content-between align-items-center">
                            <h2 class="h4 mb-0" id="majors-heading">Majors</h2>
                            <span class="badge text-bg-primary"><?= count($majors) ?></span>
                        </div>
                        <div class="card-body p-4">
                            <?php if (!$majors): ?>
                                <p class="text-secondary mb-0">No majors are currently listed for this department.</p>
                            <?php else: ?>
                                <ul class="list-group list-group-flush">
                                    <?php foreach ($majors as $major): ?>
                                        <li class="list-group-item px-0 py-3">
                                            <button type="button" class="btn btn-link text-start text-decoration-none fw-semibold p-0"
                                                    data-bs-toggle="modal" data-bs-target="#majorCoursesModal-<?= (int)$major['Major_ID'] ?>">
                                                <?= escapeHtml($major['Major_Name']) ?>
                                            </button>
                                            <div class="small text-secondary"><?= (int)$major['No_Credits_Required'] ?> credits required</div>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>

                <section class="col-lg-6" aria-labelledby="minors-heading">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white p-4 d-flex justify-content-between align-items-center">
                            <h2 class="h4 mb-0" id="minors-heading">Minors</h2>
                            <span class="badge text-bg-primary"><?= count($minors) ?></span>
                        </div>
                        <div class="card-body p-4">
                            <?php if (!$minors): ?>
                                <p class="text-secondary mb-0">No minors are currently listed for this department.</p>
                            <?php else: ?>
                                <ul class="list-group list-group-flush">
                                    <?php foreach ($minors as $minor): ?>
                                        <li class="list-group-item px-0 py-3">
                                            <button type="button" class="btn btn-link text-start text-decoration-none fw-semibold p-0"
                                                    data-bs-toggle="modal" data-bs-target="#minorCoursesModal-<?= (int)$minor['Minor_ID'] ?>">
                                                <?= escapeHtml($minor['Minor_Name']) ?>
                                            </button>
                                            <div class="small text-secondary"><?= (int)$minor['No_Credits_Required'] ?> credits required</div>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>
            </div>
        <?php endif; ?>
    </main>

    <?php if ($department && $canWrite && !$errorMessage): ?>
        <!-- Edit this department without leaving the details page. -->
        <div class="modal fade" id="editDepartmentModal" tabindex="-1" aria-labelledby="editDepartmentTitle" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <form action="manage_departments_process.php" method="POST">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="department_id" value="<?= (int)$department['Department_ID'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                        <input type="hidden" name="return_to" value="details">

                        <div class="modal-header">
                            <h2 class="modal-title h5" id="editDepartmentTitle">Edit Department</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body p-4">
                            <p class="small text-secondary">Department ID: <?= (int)$department['Department_ID'] ?> (cannot be changed)</p>
                            <div class="row g-3">
                                <div class="col-12">
                                    <label for="edit-department-name" class="form-label">Department Name <span class="text-danger">*</span></label>
                                    <input id="edit-department-name" name="department_name" class="form-control" maxlength="100" required
                                           value="<?= escapeHtml($department['Department_Name']) ?>">
                                </div>
                                <div class="col-md-6">
                                    <label for="edit-department-email" class="form-label">Email <span class="text-danger">*</span></label>
                                    <input type="email" id="edit-department-email" name="department_email" class="form-control" maxlength="100" required
                                           value="<?= escapeHtml($department['Department_Email']) ?>">
                                </div>
                                <div class="col-md-6">
                                    <label for="edit-department-phone" class="form-label">Phone <span class="text-danger">*</span></label>
                                    <input type="tel" id="edit-department-phone" name="department_phone" class="form-control" maxlength="15" required
                                           value="<?= escapeHtml($department['Department_Phone']) ?>">
                                </div>
                                <div class="col-md-6">
                                    <label for="edit-department-office" class="form-label">Office (optional)</label>
                                    <select id="edit-department-office" name="office_id" class="form-select">
                                        <option value="">No office assigned</option>
                                        <?php foreach ($offices as $office): ?>
                                            <option value="<?= escapeHtml($office['Office_ID']) ?>"
                                                    <?= (string)($department['Office_ID'] ?? '') === (string)$office['Office_ID'] ? 'selected' : '' ?>>
                                                <?= escapeHtml($office['Building_Name'] . ' ' . $office['Room_NO'] . ' (' . $office['Office_ID'] . ')') ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label for="edit-department-chair" class="form-label">Department Chair (Full-Time roster members only)</label>
                                    <select id="edit-department-chair" name="chair_id" class="form-select">
                                        <option value="">No chair assigned</option>
                                        <?php foreach ($rosterMembers as $chair):
                                            $isFT = (strcasecmp((string)$chair['Faculty_Type'], 'Full-Time') === 0 && $chair['FT_ID'] !== null);
                                            $otherChairDept = $chair['Other_Chair_Dept'] ?? null;
                                            $isEligibleChair = ($isFT && empty($otherChairDept));
                                            $chairLabel = $chair['User_FName'] . ' ' . $chair['User_LName'];
                                            if (!$isFT) {
                                                $chairLabel .= ' (Part-Time - Ineligible)';
                                            } elseif (!empty($otherChairDept)) {
                                                $chairLabel .= ' (Chair of ' . $otherChairDept . ' - Ineligible)';
                                            }
                                        ?>
                                            <option value="<?= (int)$chair['Faculty_ID'] ?>"
                                                    <?= (int)($department['Chair_ID'] ?? 0) === (int)$chair['Faculty_ID'] ? 'selected' : '' ?>
                                                    <?= !$isEligibleChair ? 'disabled' : '' ?>>
                                                <?= escapeHtml($chairLabel) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text">Only Full-Time faculty on this department's roster who are not chairing another department may be appointed as Chair.</div>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary">Save Changes</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($department): ?>
        <?php foreach ($majors as $major): ?>
            <?php
                $modalId = 'majorCoursesModal-' . (int)$major['Major_ID'];
                $programType = 'Major';
                $program = $major;
                $program['Program_Name'] = $major['Major_Name'];
                $requiredCourses = $majorRequiredCourses[(int)$major['Major_ID']] ?? [];
                include '../program_courses.php';
            ?>
        <?php endforeach; ?>

        <?php foreach ($minors as $minor): ?>
            <?php
                $modalId = 'minorCoursesModal-' . (int)$minor['Minor_ID'];
                $programType = 'Minor';
                $program = $minor;
                $program['Program_Name'] = $minor['Minor_Name'];
                $requiredCourses = $minorRequiredCourses[(int)$minor['Minor_ID']] ?? [];
                include '../program_courses.php';
            ?>
        <?php endforeach; ?>
    <?php endif; ?>

    <footer class="bg-white border-top py-3 mt-auto">
        <div class="container text-center text-muted small">&copy; <?= date('Y') ?> Lucid University. All rights reserved.</div>
    </footer>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <?php if ($canWrite): ?>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            const facultySelect = document.getElementById('assign-faculty-id');
            const percentInput = document.getElementById('assign-percent-time');
            if (facultySelect && percentInput) {
                facultySelect.addEventListener('change', function () {
                    const selectedOpt = facultySelect.options[facultySelect.selectedIndex];
                    const rawRem = selectedOpt ? parseFloat(selectedOpt.getAttribute('data-remaining-pct') || '100') : 100;
                    const maxAllowed = isNaN(rawRem) ? 100 : Math.min(100, Math.max(0, rawRem));
                    percentInput.max = String(maxAllowed);
                    percentInput.value = String(maxAllowed);
                });
            }
        });
        </script>
    <?php endif; ?>
</body>
</html>
