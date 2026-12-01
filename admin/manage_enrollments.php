<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Manage Student Enrollments
 *
 * Allows Level 2+ administrators to search students, browse active course sections,
 * add/drop students strictly within open registration/drop deadlines with zero overrides,
 * and trigger student dashboard notifications.
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/ui_helpers.php';
require_once __DIR__ . '/../includes/schedule_helpers.php';
require_once __DIR__ . '/../includes/student_helpers.php';
require_once __DIR__ . '/../includes/enrollment_helpers.php';

$admin_id = (int)$userID;
$secLevel = (int)($_SESSION['Security_Level'] ?? 1);
$canWrite = ($secLevel >= 2);
$csrfToken = getCsrfToken('admin_enrollment_csrf');

$successMessage = $_SESSION['success_message'] ?? null;
$errorMessage   = $_SESSION['error_message'] ?? null;
unset($_SESSION['success_message'], $_SESSION['error_message']);

// 1. Load Academic Semesters with Registration & Drop Windows
$semStmt = $conn->prepare("
    SELECT s.Semester_ID, s.Semester_Name, s.Semester_Year, s.Start_Date, s.End_Date,
           ir.Last_Day_Of_Registration, ir.Last_Day_Of_Dropping_Course,
           (ir.Last_Day_Of_Registration IS NOT NULL AND CURRENT_DATE() <= ir.Last_Day_Of_Registration) AS is_reg_open,
           (ir.Last_Day_Of_Dropping_Course IS NOT NULL AND CURRENT_DATE() <= ir.Last_Day_Of_Dropping_Course) AS is_drop_open
    FROM SEMESTER s
    LEFT JOIN INFORMATION_RELATION ir ON s.Semester_ID = ir.Semester_ID
    ORDER BY s.Start_Date DESC, s.Semester_ID DESC
");
$semStmt->execute();
$semestersList = $semStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$semStmt->close();

$semestersMap = [];
foreach ($semestersList as $sRow) {
    $semestersMap[(int)$sRow['Semester_ID']] = $sRow;
}

$activeTerms = getActiveSemesters($conn, true);
$requestedSemId = filter_var($_GET['semester'] ?? null, FILTER_VALIDATE_INT);
$selectedSemId = ($requestedSemId && isset($semestersMap[$requestedSemId])) ? (int)$requestedSemId : null;

if (!$selectedSemId) {
    // Earliest chronologically with open registration or open drop window
    $chronologicalSemesters = array_reverse($semestersList);
    foreach ($chronologicalSemesters as $sRow) {
        if (!empty($sRow['is_reg_open']) || !empty($sRow['is_drop_open'])) {
            $selectedSemId = (int)$sRow['Semester_ID'];
            break;
        }
    }
}
if (!$selectedSemId) {
    $selectedSemId = $activeTerms['upcoming_id'] ?? $activeTerms['current_id'] ?? (int)($semestersList[0]['Semester_ID'] ?? 0);
}

$selectedSem   = $semestersMap[$selectedSemId] ?? null;
$semesterLabel = $selectedSem ? trim($selectedSem['Semester_Name'] . ' ' . $selectedSem['Semester_Year']) : 'Selected Term';
$isRegOpen     = $selectedSem ? !empty($selectedSem['is_reg_open']) : false;
$isDropOpen    = $selectedSem ? !empty($selectedSem['is_drop_open']) : false;

// 2. Load Compact Student Directory Dataset for Vanilla JS Instant Search
$stuSearchStmt = $conn->prepare("
    SELECT s.Student_ID, u.User_FName, u.User_MName, u.User_LName,
           l.User_Email, s.Student_Type,
           COALESCE(ug.Undergrad_Type, g.Grad_Type, 'Full-Time') AS Attendance_Type,
           COALESCE(d.Department_Name, 'Undeclared') AS Department_Name,
           COUNT(DISTINCT sh.Hold_ID) AS Hold_Count
    FROM STUDENT s
    JOIN `USER` u ON s.Student_ID = u.User_ID
    LEFT JOIN LOGIN l ON u.User_ID = l.User_ID
    LEFT JOIN UNDERGRADUATE_STUDENT ug ON s.Student_ID = ug.Student_ID
    LEFT JOIN GRADUATE_STUDENT g ON s.Student_ID = g.Student_ID
    LEFT JOIN DEPARTMENT d ON s.Dept_ID = d.Department_ID
    LEFT JOIN STUDENT_HOLDS sh ON s.Student_ID = sh.Student_ID
    GROUP BY s.Student_ID, u.User_FName, u.User_MName, u.User_LName,
             l.User_Email, s.Student_Type, ug.Undergrad_Type, g.Grad_Type, d.Department_Name
    ORDER BY u.User_LName ASC, u.User_FName ASC, s.Student_ID ASC
");
$stuSearchStmt->execute();
$allStudentsRaw = $stuSearchStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stuSearchStmt->close();

$studentsJsonPayload = [];
foreach ($allStudentsRaw as $st) {
    $fullName = trim($st['User_FName'] . ' ' . (!empty($st['User_MName']) ? $st['User_MName'] . ' ' : '') . $st['User_LName']);
    $studentsJsonPayload[] = [
        'id'    => (int)$st['Student_ID'],
        'name'  => $fullName,
        'email' => (string)($st['User_Email'] ?? ''),
        'level' => (string)$st['Student_Type'],
        'att'   => (string)$st['Attendance_Type'],
        'dept'  => (string)$st['Department_Name'],
        'holds' => (int)$st['Hold_Count'],
    ];
}

// 3. Load Selected Student Details & Schedule When Chosen
$selectedStudentId = filter_var($_GET['student_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$selectedStudent   = null;
$studentHolds      = [];
$enrolledSchedule  = ['courses' => [], 'total_credits' => 0];
$sectionsJsonPayload = [];

if ($selectedStudentId) {
    $selectedStudent = getStudentProfile($conn, (int)$selectedStudentId);
    if ($selectedStudent) {
        $studentHolds = getStudentHolds($conn, (int)$selectedStudentId);
        if ($selectedSemId > 0) {
            $enrolledSchedule = getStudentScheduleBySemester($conn, (int)$selectedStudentId, $selectedSemId);
            $activeTermSections = searchMasterSchedule($conn, [
                'semester_id' => $selectedSemId,
                'status'      => 'Active',
            ]);
            foreach ($activeTermSections as $sec) {
                $sectionsJsonPayload[] = [
                    'crn'        => (int)$sec['CRN'],
                    'courseId'   => (string)$sec['Course_ID'],
                    'courseName' => (string)$sec['Course_Name'],
                    'sec'        => (string)$sec['Section_Number'],
                    'credits'    => (int)$sec['Course_Credits'],
                    'level'      => (string)$sec['Course_Type'],
                    'schedule'   => trim((string)$sec['Time_Slot_Day'] . ' ' . date('g:i A', strtotime((string)$sec['Start_Time'])) . '–' . date('g:i A', strtotime((string)$sec['End_Time']))),
                    'instructor' => (string)$sec['Instructor_Name'],
                    'room'       => trim((string)$sec['Building_Name'] . ' ' . (string)$sec['Room_NO']),
                    'seats'      => (int)$sec['Available_seats'],
                    'allowed'    => (int)$sec['Allowed_Seats'],
                ];
            }
        }
    } else {
        $errorMessage = $errorMessage ?? "Student ID #{$selectedStudentId} was not found.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Enrollments | Lucid University Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        .search-dropdown-results {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            z-index: 1050;
            max-height: 320px;
            overflow-y: auto;
            display: none;
        }
        .search-dropdown-results.show {
            display: block;
        }
    </style>
</head>
<body class="bg-light">

    <?= renderAdminNavbar($conn, $admin_id, 'manage_enrollments.php') ?>

    <div class="container-fluid px-lg-5 mb-5">

        <!-- Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
            <div>
                <h2 class="fw-bold mb-1">Manage Student Enrollments</h2>
                <div class="text-secondary small">
                    Add or drop students strictly within open academic registration and drop deadlines (all student academic rules enforced).
                </div>
            </div>
            <div class="d-flex gap-2">
                <a href="master_schedule.php?semester=<?= (int)$selectedSemId ?>" class="btn btn-outline-primary btn-sm">
                    View Master Schedule
                </a>
                <a href="admin_dashboard.php" class="btn btn-outline-secondary btn-sm">
                    &larr; Back to Dashboard
                </a>
            </div>
        </div>

        <?php if (!$canWrite): ?>
            <div class="alert alert-warning shadow-sm mb-4">
                <strong>Read-Only Access (Security Level 1):</strong> You can inspect student enrollments, but adding or dropping sections requires Security Level 2 or higher.
            </div>
        <?php endif; ?>

        <?php if ($successMessage): ?>
            <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
                <strong>Success:</strong> <?= escapeHtml($successMessage) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if ($errorMessage): ?>
            <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
                <strong>Enrollment Blocked:</strong> <?= escapeHtml($errorMessage) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Semester Selector & Live Student Search Bar -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-body p-4 bg-white rounded-3">
                <div class="row g-4 align-items-end">
                    <div class="col-lg-5">
                        <form method="GET" action="manage_enrollments.php" id="semesterSwitchForm">
                            <?php if ($selectedStudent): ?>
                                <input type="hidden" name="student_id" value="<?= (int)$selectedStudentId ?>">
                            <?php endif; ?>
                            <label for="semesterSelect" class="form-label fw-bold small text-muted text-uppercase">Academic Term &amp; Windows</label>
                            <div class="input-group">
                                <select name="semester" id="semesterSelect" class="form-select" onchange="this.form.submit()">
                                    <?php foreach ($semestersList as $sRow):
                                        $sId = (int)$sRow['Semester_ID'];
                                        $sName = $sRow['Semester_Name'] . ' ' . $sRow['Semester_Year'];
                                        $regTag = !empty($sRow['is_reg_open']) ? 'Reg Open' : 'Reg Closed';
                                        $dropTag = !empty($sRow['is_drop_open']) ? 'Drop Open' : 'Drop Closed';
                                    ?>
                                        <option value="<?= $sId ?>" <?= $selectedSemId === $sId ? 'selected' : '' ?>>
                                            <?= escapeHtml("{$sName} [{$regTag} | {$dropTag}]") ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-outline-primary">Switch</button>
                            </div>
                        </form>
                        <div class="mt-2 d-flex flex-wrap gap-2 small">
                            <span class="badge <?= $isRegOpen ? 'bg-success' : 'bg-secondary' ?>">
                                Registration <?= $isRegOpen ? 'Open' : 'Closed' ?> (Deadline: <?= escapeHtml($selectedSem['Last_Day_Of_Registration'] ?? 'N/A') ?>)
                            </span>
                            <span class="badge <?= $isDropOpen ? 'bg-warning text-dark' : 'bg-secondary' ?>">
                                Drop Window <?= $isDropOpen ? 'Open' : 'Closed' ?> (Deadline: <?= escapeHtml($selectedSem['Last_Day_Of_Dropping_Course'] ?? 'N/A') ?>)
                            </span>
                        </div>
                    </div>

                    <div class="col-lg-7">
                        <label for="studentSearchInput" class="form-label fw-bold small text-muted text-uppercase">Select Student (Name, ID, or Email)</label>
                        <div class="position-relative">
                            <div class="input-group">
                                <input type="text"
                                       id="studentSearchInput"
                                       class="form-control"
                                       placeholder="Search student by name, ID, or email..."
                                       autocomplete="off"
                                       value="<?= $selectedStudent ? escapeHtml($selectedStudent['full_name'] . ' (ID: ' . (int)$selectedStudentId . ')') : '' ?>">
                                <?php if ($selectedStudent): ?>
                                    <a href="manage_enrollments.php?semester=<?= (int)$selectedSemId ?>" class="btn btn-outline-secondary">Clear</a>
                                <?php endif; ?>
                            </div>
                            <div id="studentSearchResults" class="list-group shadow border search-dropdown-results"></div>
                        </div>
                        <div class="form-text small">Type to filter <?= count($studentsJsonPayload) ?> university students (shows up to 15 matches). Click a student to load their enrollment workspace.</div>
                    </div>
                </div>
            </div>
        </div>

        <?php if (!$selectedStudent): ?>
            <div class="card shadow-sm border-0 p-5 text-center text-muted">
                <h5 class="fw-bold text-dark mb-2">Search for a Student to Begin</h5>
                <p class="mb-0 small">
                    Use the live student search bar above to select a student, inspect their academic profile and credit load for
                    <strong><?= escapeHtml($semesterLabel) ?></strong>, and enroll or drop course sections.
                </p>
            </div>
        <?php else:
            $stuMaxCredits = (int)($selectedStudent['max_credits'] ?? 16);
            $stuCurCredits = (int)($enrolledSchedule['total_credits'] ?? 0);
            $majorsText = !empty($selectedStudent['majors'])
                ? implode(', ', array_column($selectedStudent['majors'], 'Major_Name'))
                : 'Undeclared';
            $minorText = $selectedStudent['minor']['Minor_Name'] ?? 'None';
        ?>
            <!-- Selected Student Summary Card -->
            <div class="card shadow-sm border-0 border-top border-primary border-4 mb-4">
                <div class="card-body p-4 bg-white">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                        <div>
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                <h4 class="fw-bold mb-0">
                                    <a href="../user_profile.php?user_id=<?= (int)$selectedStudentId ?>&amp;view=enrollment" class="text-decoration-none">
                                        <?= escapeHtml($selectedStudent['full_name']) ?>
                                    </a>
                                </h4>
                                <span class="badge bg-primary">ID: <?= (int)$selectedStudentId ?></span>
                                <span class="badge bg-secondary"><?= escapeHtml($selectedStudent['Student_Type']) ?></span>
                                <span class="badge bg-info text-dark"><?= escapeHtml($selectedStudent['Attendance_Type']) ?></span>
                                <span class="badge <?= count($studentHolds) > 0 ? 'bg-danger' : 'bg-success' ?>">
                                    <?= count($studentHolds) > 0 ? (count($studentHolds) . ' Active Hold(s)') : 'No Holds' ?>
                                </span>
                            </div>
                            <div class="text-secondary small">
                                Department: <strong><?= escapeHtml($selectedStudent['Department_Name'] ?? 'Undeclared') ?></strong> &bull;
                                Major(s): <strong><?= escapeHtml($majorsText) ?></strong> &bull;
                                Minor: <strong><?= escapeHtml($minorText) ?></strong> &bull;
                                Email: <strong><?= escapeHtml($selectedStudent['User_Email'] ?? 'N/A') ?></strong>
                            </div>
                        </div>
                        <div class="text-lg-end">
                            <div class="small text-muted text-uppercase fw-semibold"><?= escapeHtml($semesterLabel) ?> Credit Load</div>
                            <div class="fs-4 fw-bold <?= $stuCurCredits >= $stuMaxCredits ? 'text-danger' : 'text-primary' ?>">
                                <?= $stuCurCredits ?> / <?= $stuMaxCredits ?> Credits
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($studentHolds)): ?>
                        <div class="alert alert-danger mt-3 mb-0 py-2 small">
                            <strong>Active Hold Warning (No Override):</strong>
                            Student has <?= count($studentHolds) ?> active hold(s):
                            <?= escapeHtml(implode(', ', array_map(fn($h) => $h['Hold_Type'] . ' (' . $h['Hold_Date'] . ')', $studentHolds))) ?>.
                            Adding courses is blocked until holds are resolved in <a href="manage_holds.php" class="alert-link">Manage Holds</a>.
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Add Course Section Panel -->
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h5 class="mb-0 fw-bold">Add Course Section &bull; <?= escapeHtml($semesterLabel) ?></h5>
                    <span class="badge <?= $isRegOpen ? 'bg-success' : 'bg-secondary' ?>">
                        <?= $isRegOpen ? 'Registration Window Open' : 'Registration Window Closed' ?>
                    </span>
                </div>
                <div class="card-body p-4">
                    <?php if (!$isRegOpen): ?>
                        <div class="alert alert-secondary mb-0 small">
                            Adding courses is unavailable because the registration deadline (<?= escapeHtml($selectedSem['Last_Day_Of_Registration'] ?? 'N/A') ?>) for <?= escapeHtml($semesterLabel) ?> has closed. Administrators follow the same deadline rules with zero overrides.
                        </div>
                    <?php else: ?>
                        <form method="POST" action="manage_enrollments_process.php" id="adminAddCourseForm">
                            <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                            <input type="hidden" name="action" value="add">
                            <input type="hidden" name="student_id" value="<?= (int)$selectedStudentId ?>">
                            <input type="hidden" name="semester" value="<?= (int)$selectedSemId ?>">
                            <input type="hidden" name="return_to" value="manage_enrollments">

                            <div class="row g-3 align-items-end">
                                <div class="col-lg-7">
                                    <label for="sectionSearchInput" class="form-label fw-semibold small text-muted">
                                        Search Active Section by CRN, Course ID, Name, or Instructor
                                    </label>
                                    <div class="position-relative">
                                        <input type="text"
                                               id="sectionSearchInput"
                                               class="form-control"
                                               placeholder="Type CRN (e.g. 262010), course ID (CS101), course name, or instructor..."
                                               autocomplete="off"
                                               <?= !$canWrite ? 'disabled' : '' ?>>
                                        <div id="sectionSearchResults" class="list-group shadow border search-dropdown-results"></div>
                                    </div>
                                </div>
                                <div class="col-lg-2">
                                    <label for="selectedCrnInput" class="form-label fw-semibold small text-muted">Target CRN</label>
                                    <input type="number"
                                           name="crn"
                                           id="selectedCrnInput"
                                           class="form-control"
                                           placeholder="CRN"
                                           min="1"
                                           required
                                           <?= !$canWrite ? 'disabled' : '' ?>>
                                </div>
                                <div class="col-lg-3 d-grid">
                                    <button type="submit"
                                            class="btn btn-success fw-semibold"
                                            <?= (!$canWrite || !$isRegOpen) ? 'disabled' : '' ?>
                                            title="<?= !$canWrite ? 'Requires Security Level 2 or higher' : 'Enroll Student' ?>">
                                        Enroll Student in Section
                                    </button>
                                </div>
                            </div>
                            <div id="selectedSectionPreview" class="small text-muted mt-2">
                                Select a section from the search list or enter a valid CRN for <?= escapeHtml($semesterLabel) ?>.
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Current Term Enrollments Table -->
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h5 class="mb-0 fw-bold">Enrolled Sections &bull; <?= escapeHtml($semesterLabel) ?></h5>
                    <span class="badge bg-primary"><?= count($enrolledSchedule['courses']) ?> Course(s) &bull; <?= $stuCurCredits ?> Credits</span>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($enrolledSchedule['courses'])): ?>
                        <div class="p-4 text-center text-muted">
                            No enrolled sections found for <?= escapeHtml($selectedStudent['full_name']) ?> in <?= escapeHtml($semesterLabel) ?>.
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover table-striped mb-0 align-middle small">
                                <thead class="table-light">
                                    <tr>
                                        <th>CRN</th>
                                        <th>Course ID</th>
                                        <th>Sec</th>
                                        <th>Course Name</th>
                                        <th class="text-center">Credits</th>
                                        <th>Instructor</th>
                                        <th>Schedule</th>
                                        <th>Room</th>
                                        <th class="text-center">Status</th>
                                        <th class="text-center">Midterm / Final / Overall</th>
                                        <th class="text-end pe-3">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($enrolledSchedule['courses'] as $c):
                                        $cCrn = (int)$c['CRN'];
                                        $cStatus = $c['Status'] ?? 'Active';
                                        $statusBadge = ($cStatus === 'Active') ? 'bg-success' : (($cStatus === 'Cancelled') ? 'bg-danger' : 'bg-secondary');
                                        $canDropRow = ($canWrite && $isDropOpen && $cStatus === 'Active');
                                        $dropDisabledReason = !$canWrite
                                            ? 'Security Level 2+ required'
                                            : ($cStatus !== 'Active' ? 'Only Active sections can be dropped' : (!$isDropOpen ? 'Drop deadline has passed' : ''));
                                    ?>
                                        <tr>
                                            <td><strong><?= $cCrn ?></strong></td>
                                            <td><span class="badge text-bg-light border"><?= escapeHtml($c['Course_ID']) ?></span></td>
                                            <td><?= escapeHtml((string)$c['Section_Number']) ?></td>
                                            <td class="fw-semibold"><?= escapeHtml($c['Course_Name']) ?></td>
                                            <td class="text-center fw-bold"><?= (int)$c['Course_Credits'] ?></td>
                                            <td><?= renderFacultyLink($c['Faculty_ID'] ?? 0, $c['Instructor_Name'], '../') ?></td>
                                            <td><?= formatSchedule($c['Time_Slot_Day'], $c['Start_Time'], $c['End_Time']) ?></td>
                                            <td><?= escapeHtml($c['Building_Name'] . ' ' . $c['Room_NO']) ?></td>
                                            <td class="text-center"><span class="badge <?= $statusBadge ?>"><?= escapeHtml($cStatus) ?></span></td>
                                            <td class="text-center">
                                                <?= escapeHtml($c['Midterm_Grade'] ?? '—') ?> /
                                                <?= escapeHtml($c['Final_Grade'] ?? '—') ?> /
                                                <strong><?= escapeHtml($c['Grade'] ?? '—') ?></strong>
                                            </td>
                                            <td class="text-end pe-3">
                                                <?php if ($canDropRow): ?>
                                                    <button type="button"
                                                            class="btn btn-sm btn-outline-danger btn-trigger-drop"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#confirmDropModal"
                                                            data-student-id="<?= (int)$selectedStudentId ?>"
                                                            data-student-name="<?= escapeHtml($selectedStudent['full_name']) ?>"
                                                            data-crn="<?= $cCrn ?>"
                                                            data-course="<?= escapeHtml($c['Course_ID'] . ' — ' . $c['Course_Name']) ?>"
                                                            data-semester="<?= escapeHtml($semesterLabel) ?>">
                                                        Drop
                                                    </button>
                                                <?php else: ?>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary" disabled title="<?= escapeHtml($dropDisabledReason) ?>">
                                                        Drop
                                                    </button>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Reusable Drop Warning Confirmation Modal -->
    <div class="modal fade" id="confirmDropModal" tabindex="-1" aria-labelledby="confirmDropModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-danger">
                <form method="POST" action="manage_enrollments_process.php">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                    <input type="hidden" name="action" value="drop">
                    <input type="hidden" name="student_id" id="dropModalStudentId" value="">
                    <input type="hidden" name="crn" id="dropModalCrn" value="">
                    <input type="hidden" name="semester" value="<?= (int)$selectedSemId ?>">
                    <input type="hidden" name="return_to" value="manage_enrollments">

                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title fw-bold" id="confirmDropModalLabel">Confirm Course Section Drop</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-2">You are about to drop the following student enrollment:</p>
                        <ul class="list-group list-group-flush border rounded mb-3 small">
                            <li class="list-group-item d-flex justify-content-between">
                                <span class="text-muted">Student:</span>
                                <strong id="dropModalStudentDisplay"></strong>
                            </li>
                            <li class="list-group-item d-flex justify-content-between">
                                <span class="text-muted">Course &amp; CRN:</span>
                                <strong id="dropModalCourseDisplay"></strong>
                            </li>
                            <li class="list-group-item d-flex justify-content-between">
                                <span class="text-muted">Semester:</span>
                                <strong id="dropModalSemesterDisplay"></strong>
                            </li>
                        </ul>
                        <div class="alert alert-danger mb-0 small fw-semibold">
                            Dropping this course will permanently remove the student's attendance records and midterm/final grade data for this section, and notify the student on their dashboard.
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger btn-sm fw-semibold">Confirm Drop &amp; Clear Records</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        const allStudents = <?= json_encode($studentsJsonPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const activeSections = <?= json_encode($sectionsJsonPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const selectedSemId = <?= (int)$selectedSemId ?>;

        // 1. Live Student Search Dropdown
        const stuInput = document.getElementById('studentSearchInput');
        const stuResults = document.getElementById('studentSearchResults');

        function renderStudentMatches(query) {
            if (!stuResults) return;
            const q = (query || '').trim().toLowerCase();
            const matches = [];
            for (let i = 0; i < allStudents.length; i++) {
                const s = allStudents[i];
                if (q === '' ||
                    String(s.id).includes(q) ||
                    s.name.toLowerCase().includes(q) ||
                    s.email.toLowerCase().includes(q) ||
                    s.dept.toLowerCase().includes(q)) {
                    matches.push(s);
                    if (matches.length >= 15) break;
                }
            }

            stuResults.replaceChildren();
            if (matches.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'list-group-item small text-muted';
                empty.textContent = 'No matching students found.';
                stuResults.appendChild(empty);
            } else {
                matches.forEach(s => {
                    const a = document.createElement('a');
                    a.href = 'manage_enrollments.php?student_id=' + encodeURIComponent(s.id) + '&semester=' + encodeURIComponent(selectedSemId);
                    a.className = 'list-group-item list-group-item-action py-2';

                    const top = document.createElement('div');
                    top.className = 'd-flex justify-content-between align-items-center';
                    const nameStrong = document.createElement('strong');
                    nameStrong.textContent = s.name + ' (ID: ' + s.id + ')';

                    const badgeWrap = document.createElement('span');
                    badgeWrap.className = 'd-flex gap-1';

                    const lvlBadge = document.createElement('span');
                    lvlBadge.className = 'badge bg-secondary';
                    lvlBadge.textContent = s.level + ' • ' + s.att;
                    badgeWrap.appendChild(lvlBadge);

                    if (s.holds > 0) {
                        const holdBadge = document.createElement('span');
                        holdBadge.className = 'badge bg-danger';
                        holdBadge.textContent = s.holds + ' Hold(s)';
                        badgeWrap.appendChild(holdBadge);
                    }

                    top.appendChild(nameStrong);
                    top.appendChild(badgeWrap);

                    const sub = document.createElement('div');
                    sub.className = 'small text-muted';
                    sub.textContent = s.dept + (s.email ? ' • ' + s.email : '');

                    a.appendChild(top);
                    a.appendChild(sub);
                    stuResults.appendChild(a);
                });
            }
            stuResults.classList.add('show');
        }

        if (stuInput && stuResults) {
            stuInput.addEventListener('focus', function () { renderStudentMatches(stuInput.value); });
            stuInput.addEventListener('input', function () { renderStudentMatches(stuInput.value); });
            document.addEventListener('click', function (e) {
                if (!stuInput.contains(e.target) && !stuResults.contains(e.target)) {
                    stuResults.classList.remove('show');
                }
            });
        }

        // 2. Live Section / CRN Search Dropdown
        const secInput = document.getElementById('sectionSearchInput');
        const secResults = document.getElementById('sectionSearchResults');
        const crnInput = document.getElementById('selectedCrnInput');
        const secPreview = document.getElementById('selectedSectionPreview');

        function renderSectionMatches(query) {
            if (!secResults) return;
            const q = (query || '').trim().toLowerCase();
            const matches = [];
            for (let i = 0; i < activeSections.length; i++) {
                const sec = activeSections[i];
                if (q === '' ||
                    String(sec.crn).includes(q) ||
                    sec.courseId.toLowerCase().includes(q) ||
                    sec.courseName.toLowerCase().includes(q) ||
                    sec.instructor.toLowerCase().includes(q)) {
                    matches.push(sec);
                    if (matches.length >= 20) break;
                }
            }

            secResults.replaceChildren();
            if (matches.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'list-group-item small text-muted';
                empty.textContent = 'No matching active course sections found in this semester.';
                secResults.appendChild(empty);
            } else {
                matches.forEach(sec => {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'list-group-item list-group-item-action py-2 text-start';

                    const top = document.createElement('div');
                    top.className = 'd-flex justify-content-between align-items-center';

                    const title = document.createElement('strong');
                    title.textContent = 'CRN ' + sec.crn + ' — ' + sec.courseId + ' Sec ' + sec.sec + ': ' + sec.courseName;

                    const right = document.createElement('span');
                    right.className = 'd-flex gap-1';

                    const lvl = document.createElement('span');
                    lvl.className = 'badge bg-secondary';
                    lvl.textContent = sec.level;
                    right.appendChild(lvl);

                    const seatBadge = document.createElement('span');
                    seatBadge.className = 'badge ' + (sec.seats > 0 ? 'bg-success' : 'bg-danger');
                    seatBadge.textContent = sec.seats + ' / ' + sec.allowed + ' open';
                    right.appendChild(seatBadge);

                    top.appendChild(title);
                    top.appendChild(right);

                    const sub = document.createElement('div');
                    sub.className = 'small text-muted';
                    sub.textContent = sec.schedule + ' • ' + sec.room + ' • Instructor: ' + sec.instructor + ' (' + sec.credits + ' cr)';

                    btn.appendChild(top);
                    btn.appendChild(sub);

                    btn.addEventListener('click', function () {
                        if (crnInput) crnInput.value = sec.crn;
                        if (secInput) secInput.value = 'CRN ' + sec.crn + ' — ' + sec.courseId + ': ' + sec.courseName;
                        if (secPreview) {
                            secPreview.textContent = 'Selected: CRN ' + sec.crn + ' | ' + sec.courseId + ' — ' + sec.courseName + ' (' + sec.schedule + ', Open Seats: ' + sec.seats + ')';
                        }
                        secResults.classList.remove('show');
                    });

                    secResults.appendChild(btn);
                });
            }
            secResults.classList.add('show');
        }

        if (secInput && secResults) {
            secInput.addEventListener('focus', function () { renderSectionMatches(secInput.value); });
            secInput.addEventListener('input', function () { renderSectionMatches(secInput.value); });
            document.addEventListener('click', function (e) {
                if (!secInput.contains(e.target) && !secResults.contains(e.target)) {
                    secResults.classList.remove('show');
                }
            });
        }

        // 3. Populate Reusable Drop Warning Confirmation Modal
        const dropModal = document.getElementById('confirmDropModal');
        if (dropModal) {
            dropModal.addEventListener('show.bs.modal', function (event) {
                const btn = event.relatedTarget;
                if (!btn) return;
                const sid = btn.getAttribute('data-student-id') || '';
                const sname = btn.getAttribute('data-student-name') || '';
                const crn = btn.getAttribute('data-crn') || '';
                const course = btn.getAttribute('data-course') || '';
                const sem = btn.getAttribute('data-semester') || '';

                document.getElementById('dropModalStudentId').value = sid;
                document.getElementById('dropModalCrn').value = crn;
                document.getElementById('dropModalStudentDisplay').textContent = sname + ' (ID: ' + sid + ')';
                document.getElementById('dropModalCourseDisplay').textContent = course + ' (CRN: ' + crn + ')';
                document.getElementById('dropModalSemesterDisplay').textContent = sem;
            });
        }
    });
    </script>
</body>
</html>
