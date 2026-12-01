<?php
/**
 * Lucid University Course Registration System
 * Student Course Registration Portal
 *
 * Clean, lightweight PHP/HTML interface with standard Bootstrap styling
 * and pure HTML form submissions (zero custom JavaScript).
 */

require_once 'student_guard.php';
$student_id = (int)$userID;

require_once '../db_connect.php';
require_once __DIR__ . '/../includes/ui_helpers.php';
require_once __DIR__ . '/../includes/student_helpers.php';
require_once __DIR__ . '/../includes/schedule_helpers.php';

// 1. Fetch Student Profile & Academic Classification
$student = getStudentProfile($conn, $student_id);
if (!$student) {
    die("Student profile record not found.");
}

$student_full_name = $student['full_name'];
$student_type      = $student['Student_Type'];
$attendance_type   = $student['Attendance_Type'] ?: 'Full-Time';
$max_credits       = $student['max_credits'];

// 2. Fetch Active Account Holds
$holds = getStudentHolds($conn, $student_id);
$has_active_holds = !empty($holds);

// 3. Resolve Active Current & Upcoming Semesters + Available Registration Terms
$activeTerms   = getActiveSemesters($conn, true);
$currentSemId  = $activeTerms['current_id'];
$upcomingSemId = $activeTerms['upcoming_id'];

$semStmt = $conn->prepare("
    SELECT DISTINCT s.Semester_ID, s.Semester_Name, s.Semester_Year,
           s.Start_Date, s.End_Date,
           ir.Last_Day_Of_Registration, ir.Last_Day_Of_Dropping_Course,
           (CURRENT_DATE() <= ir.Last_Day_Of_Registration) AS is_reg_open,
           (CURRENT_DATE() <= ir.Last_Day_Of_Dropping_Course) AS is_drop_open
    FROM SEMESTER s
    JOIN INFORMATION_RELATION ir ON s.Semester_ID = ir.Semester_ID
    JOIN COURSE_SECTIONS cs ON s.Semester_ID = cs.Semester_ID
    WHERE s.End_Date >= CURRENT_DATE()
    ORDER BY s.Start_Date ASC, s.Semester_ID ASC
");
$semStmt->execute();
$semRes = $semStmt->get_result();
$availableSemesters = [];
while ($sRow = $semRes->fetch_assoc()) {
    $availableSemesters[(int)$sRow['Semester_ID']] = $sRow;
}
$semStmt->close();

// Determine selected semester: earliest with open registration, else upcoming, else current, else first available
$selected_sem_id = isset($_GET['semester']) ? filter_var($_GET['semester'], FILTER_VALIDATE_INT) : null;
if (!$selected_sem_id || !isset($availableSemesters[$selected_sem_id])) {
    $selected_sem_id = null;
    foreach ($availableSemesters as $sId => $sData) {
        if (!empty($sData['is_reg_open'])) {
            $selected_sem_id = (int)$sId;
            break;
        }
    }
    if (!$selected_sem_id) {
        if ($upcomingSemId !== null && isset($availableSemesters[$upcomingSemId])) {
            $selected_sem_id = $upcomingSemId;
        } elseif ($currentSemId !== null && isset($availableSemesters[$currentSemId])) {
            $selected_sem_id = $currentSemId;
        } elseif (!empty($availableSemesters)) {
            $firstSem = reset($availableSemesters);
            $selected_sem_id = (int)$firstSem['Semester_ID'];
        } else {
            $selected_sem_id = $upcomingSemId ?? $currentSemId ?? 0;
        }
    }
}

// Fetch registration window for the selected semester
$currentSem = $availableSemesters[$selected_sem_id] ?? null;
if (!$currentSem && $selected_sem_id > 0) {
    $currentSem = getSemesterInfo($conn, $selected_sem_id);
}

$semester_label = $currentSem ? ($currentSem['Semester_Name'] . ' ' . $currentSem['Semester_Year']) : ($activeTerms['upcoming_label'] ?? 'Selected Term');
$is_reg_open    = $currentSem ? (bool)$currentSem['is_reg_open'] : false;
$is_drop_open   = $currentSem ? (bool)$currentSem['is_drop_open'] : false;
$is_active_sem  = (!empty($currentSem['Start_Date']) && !empty($currentSem['End_Date']) && date('Y-m-d') >= $currentSem['Start_Date'] && date('Y-m-d') <= $currentSem['End_Date']);

// 4. Fetch Currently Enrolled Courses for the Selected Semester via reusable helper
$scheduleData = getStudentScheduleBySemester($conn, $student_id, $selected_sem_id);
$enrolledCourses = $scheduleData['courses'];
$enrolledCrns = $scheduleData['crns'];
$enrolledCourseIds = $scheduleData['course_ids'];
$total_enrolled_credits = $scheduleData['total_credits'];

$active_enrolled_count = 0;
foreach ($enrolledCourses as $ec) {
    if (($ec['Status'] ?? 'Active') === 'Active') {
        $active_enrolled_count++;
    }
}

$timeSlotConflictMap = getTimeSlotConflictMap($conn);
$enrolledActiveSlotInfo = [];
foreach ($enrolledCourses as $ec) {
    if (($ec['Status'] ?? 'Active') !== 'Cancelled' && !empty($ec['Time_Slot_ID'])) {
        $enrolledActiveSlotInfo[(int)$ec['Time_Slot_ID']] = $ec['Course_ID'] . ' (CRN ' . (int)$ec['CRN'] . ')';
    }
}
$regCsrfToken = getCsrfToken('student_reg_csrf');

// 5. Fetch Filter Options
$filterOptions = getMasterScheduleFilterOptions($conn);
$departments   = $filterOptions['departments'];
$timeSlots     = $filterOptions['time_slots'];

// 6. Master Catalog Browser Query via searchMasterSchedule()
$filterDept       = isset($_GET['dept']) ? filter_var($_GET['dept'], FILTER_VALIDATE_INT) : null;
$filterCourseType = isset($_GET['course_type']) && in_array($_GET['course_type'], ['Undergraduate', 'Graduate'], true) ? $_GET['course_type'] : '';
$filterSearch     = isset($_GET['search']) ? trim($_GET['search']) : '';
$filterCrn        = isset($_GET['crn']) ? filter_var($_GET['crn'], FILTER_VALIDATE_INT) : null;
$filterSection    = (isset($_GET['section']) && trim($_GET['section']) !== '') ? trim($_GET['section']) : null;
$filterTimeSlot   = isset($_GET['time_slot_id']) ? filter_var($_GET['time_slot_id'], FILTER_VALIDATE_INT) : null;
$filterInstructor = isset($_GET['instructor']) ? trim($_GET['instructor']) : '';
$filterCredits         = isset($_GET['credits']) ? (trim($_GET['credits']) !== '' ? filter_var($_GET['credits'], FILTER_VALIDATE_INT) : '') : '';
$filterMinOpenSeatsRaw = isset($_GET['min_open_seats']) ? trim((string)$_GET['min_open_seats']) : '';
$filterMinOpenSeats    = ($filterMinOpenSeatsRaw !== '' && filter_var($filterMinOpenSeatsRaw, FILTER_VALIDATE_INT) !== false && (int)$filterMinOpenSeatsRaw >= 0) ? (int)$filterMinOpenSeatsRaw : '';

$searchFilters = [
    'semester_id'    => $selected_sem_id,
    'dept'           => $filterDept,
    'course_type'    => $filterCourseType,
    'search'         => $filterSearch,
    'crn'            => $filterCrn,
    'section'        => $filterSection,
    'time_slot_id'   => $filterTimeSlot,
    'instructor'     => $filterInstructor,
    'credits'        => ($filterCredits !== '' ? $filterCredits : null),
    'min_open_seats' => ($filterMinOpenSeats !== '' ? $filterMinOpenSeats : null),
];

$catalogSections = searchMasterSchedule($conn, $searchFilters);

// Retrieve and clear flash messages
$flashError = $_SESSION['flash_error'] ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($semester_label, ENT_QUOTES, 'UTF-8') ?> Registration | Lucid University</title>
    <!-- Minimal Clean Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">

    <!-- Unified Student Top Navigation -->
    <?= renderStudentNavbar($conn, $student_id, 'register.php') ?>

    <div class="container mb-5">

        <!-- Page Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
            <div>
                <h2 class="fw-bold mb-1">Course Registration</h2>
                <div class="text-secondary">
                    Register for, manage, and review courses for <?= htmlspecialchars($semester_label, ENT_QUOTES, 'UTF-8') ?>.
                </div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <a href="student_dashboard.php" class="btn btn-outline-secondary btn-sm">&larr; Back to Dashboard</a>
            </div>
        </div>

        <!-- Flash Messages -->
        <?php if ($flashSuccess): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <strong>Success:</strong> <?= htmlspecialchars($flashSuccess, ENT_QUOTES, 'UTF-8') ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if ($flashError): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <strong>Registration Notice:</strong> <?= htmlspecialchars($flashError, ENT_QUOTES, 'UTF-8') ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Active Holds High-Visibility Banner -->
        <?php if ($has_active_holds): ?>
            <div class="alert alert-danger border-2 p-3 mb-4" role="alert">
                <h5 class="alert-heading fw-bold mb-1">Registration Blocked: Active Account Holds</h5>
                <p class="mb-2">Your account currently has active holds preventing new course registrations. Please contact the registrar or bursar office to resolve them:</p>
                <ul class="mb-0">
                    <?php foreach ($holds as $h): ?>
                        <li><strong><?= htmlspecialchars($h['Hold_Type'], ENT_QUOTES, 'UTF-8') ?> Hold</strong> (Date placed: <?= htmlspecialchars($h['Hold_Date'], ENT_QUOTES, 'UTF-8') ?>)</li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <!-- Semester Switcher Bar -->
        <div class="card shadow-sm mb-4">
            <div class="card-body p-2 bg-white">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span class="fw-bold px-2 text-secondary small text-uppercase">Academic Semester:</span>
                    <div class="nav nav-pills flex-grow-1">
                        <?php foreach ($availableSemesters as $sId => $sData): 
                            $isActive = ($selected_sem_id === $sId);
                            $termName = htmlspecialchars($sData['Semester_Name'] . ' ' . $sData['Semester_Year'], ENT_QUOTES, 'UTF-8');
                        ?>
                            <a class="nav-link text-center flex-fill <?= $isActive ? 'active' : '' ?>" href="register.php?semester=<?= (int)$sId ?>">
                                <strong><?= $termName ?></strong>
                                <?php if ($currentSemId !== null && $sId === $currentSemId): ?>
                                    <span class="badge <?= $isActive ? 'text-bg-light' : 'bg-secondary' ?> ms-1">Current Term</span>
                                <?php elseif ($upcomingSemId !== null && $sId === $upcomingSemId): ?>
                                    <span class="badge <?= $isActive ? 'text-bg-light' : 'bg-primary' ?> ms-1">Upcoming Term</span>
                                <?php else: ?>
                                    <span class="badge <?= $isActive ? 'text-bg-light' : 'bg-secondary' ?> ms-1"><?= escapeHtml($sData['Semester_Name'] . ' Term') ?></span>
                                <?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Student Status & Credit Counter Dashboard -->
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-white py-3">
                <h5 class="mb-0 fw-bold">Student Status &amp; <?= htmlspecialchars($semester_label, ENT_QUOTES, 'UTF-8') ?> Registration Summary</h5>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-4">
                        <div class="border rounded p-3 h-100 bg-white">
                            <span class="text-muted small d-block">Student Info</span>
                            <div class="fw-bold fs-5"><?= htmlspecialchars($student_full_name, ENT_QUOTES, 'UTF-8') ?></div>
                            <div class="text-secondary small">ID: <?= htmlspecialchars((string)$student_id, ENT_QUOTES, 'UTF-8') ?></div>
                            <div class="small mt-1">
                                Status: <strong><?= htmlspecialchars($student_type, ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($attendance_type, ENT_QUOTES, 'UTF-8') ?>)</strong>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="border rounded p-3 h-100 bg-white">
                            <span class="text-muted small d-block"><?= htmlspecialchars($semester_label, ENT_QUOTES, 'UTF-8') ?> Credit Counter</span>
                            <div class="fs-4 fw-bold">
                                <?= $total_enrolled_credits ?> / <?= $max_credits ?> Credits
                            </div>
                            <?php $pct = min(100, round(($total_enrolled_credits / max(1, $max_credits)) * 100)); ?>
                            <div class="progress my-2" style="height: 10px;">
                                <div class="progress-bar <?= ($pct >= 100) ? 'bg-danger' : 'bg-primary' ?>" style="width: <?= $pct ?>%;"></div>
                            </div>
                            <div class="text-muted small">Max allowed for <?= htmlspecialchars($attendance_type, ENT_QUOTES, 'UTF-8') ?>: <?= $max_credits ?> credits</div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="border rounded p-3 h-100 bg-white">
                            <span class="text-muted small d-block">Registration Window</span>
                            <div class="fw-bold"><?= htmlspecialchars($semester_label, ENT_QUOTES, 'UTF-8') ?> Term (<?= $selected_sem_id ?>)</div>
                            <div class="small mt-1">Status: 
                                <?php if ($is_reg_open): ?>
                                    <span class="badge bg-success">Registration Open</span>
                                <?php else: ?>
                                    <span class="badge bg-danger">Registration Closed</span>
                                <?php endif; ?>
                            </div>
                            <div class="text-muted small mt-1">Last Day to Register: <?= htmlspecialchars($currentSem['Last_Day_Of_Registration'] ?? 'N/A', ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Current Enrolled Courses Table -->
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 fw-bold">Current <?= htmlspecialchars($semester_label, ENT_QUOTES, 'UTF-8') ?> Enrolled Courses</h5>
                <span class="badge bg-primary"><?= count($enrolledCourses) ?> Registered</span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($enrolledCourses)): ?>
                    <div class="p-4 text-center text-muted">
                        You are not currently registered for any courses in <?= htmlspecialchars($semester_label, ENT_QUOTES, 'UTF-8') ?>.
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover table-striped mb-0 align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th>CRN</th>
                                    <th>Course ID</th>
                                    <th>Section</th>
                                    <th>Course Name</th>
                                    <th>Credits</th>
                                    <th>Day / Period</th>
                                    <th>Building &amp; Room</th>
                                    <th>Instructor</th>
                                    <th class="text-end pe-3">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($enrolledCourses as $sec): ?>
                                    <tr>
                                        <td><strong><?= (int)$sec['CRN'] ?></strong></td>
                                        <td><?= htmlspecialchars($sec['Course_ID'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string)$sec['Section_Number'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($sec['Course_Name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string)$sec['Course_Credits'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= formatSchedule($sec['Time_Slot_Day'], $sec['Start_Time'], $sec['End_Time']) ?></td>
                                        <td><?= htmlspecialchars($sec['Building_Name'] . ' ' . $sec['Room_NO'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= renderFacultyLink($sec['Faculty_ID'] ?? 0, $sec['Instructor_Name'], '../') ?></td>
                                        <td class="text-end pe-3">
                                            <!-- Plain HTML POST Form to drop_action.php -->
                                            <?php
                                                $isLastActiveCourseInActiveSem = ($is_active_sem && ($sec['Status'] ?? 'Active') === 'Active' && $active_enrolled_count <= 1);
                                                $canClickDrop = ($is_drop_open && ($sec['Status'] ?? 'Active') === 'Active' && !$isLastActiveCourseInActiveSem);
                                            ?>
                                            <form method="POST" action="drop_action.php" class="d-inline" onsubmit="return confirm('Drop this course section? Any attendance or grade records for this section will be permanently removed.');">
                                                <input type="hidden" name="csrf_token" value="<?= escapeHtml($regCsrfToken) ?>">
                                                <input type="hidden" name="crn" value="<?= (int)$sec['CRN'] ?>">
                                                <input type="hidden" name="semester" value="<?= (int)$selected_sem_id ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger"<?= $isLastActiveCourseInActiveSem ? ' title="Cannot drop your last remaining course in an active semester."' : '' ?> <?= $canClickDrop ? '' : 'disabled' ?>>
                                                    Drop
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Master Catalog Browser -->
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-white py-3">
                <h5 class="mb-0 fw-bold">Master Course Catalog Browser &bull; <?= htmlspecialchars($semester_label, ENT_QUOTES, 'UTF-8') ?></h5>
            </div>
            
            <!-- Filter Controls Form -->
            <div class="p-3 border-bottom bg-white">
                <form method="GET" action="register.php">
                    <div class="row g-2 align-items-end">
                        <?php if (!empty($availableSemesters)): ?>
                            <div class="col-md-2">
                                <label for="filter-semester" class="form-label small fw-bold">Semester</label>
                                <select name="semester" id="filter-semester" class="form-select form-select-sm" onchange="this.form.submit()">
                                    <?php foreach ($availableSemesters as $semId => $semData): ?>
                                        <option value="<?= $semId ?>" <?= ($selected_sem_id === $semId) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($semData['Semester_Name'] . ' ' . $semData['Semester_Year'], ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                        <div class="col-md-3">
                            <label for="filter-dept" class="form-label small fw-bold">Department</label>
                            <select name="dept" id="filter-dept" class="form-select form-select-sm">
                                <option value="">All Departments</option>
                                <?php foreach ($departments as $dept): ?>
                                    <option value="<?= (int)$dept['Department_ID'] ?>" <?= ($filterDept === (int)$dept['Department_ID']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($dept['Department_Name'], ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label for="filter-course-type" class="form-label small fw-bold">Course Level</label>
                            <select name="course_type" id="filter-course-type" class="form-select form-select-sm">
                                <option value="" <?= $filterCourseType === '' ? 'selected' : '' ?>>All Levels</option>
                                <option value="Undergraduate" <?= $filterCourseType === 'Undergraduate' ? 'selected' : '' ?>>Undergraduate</option>
                                <option value="Graduate" <?= $filterCourseType === 'Graduate' ? 'selected' : '' ?>>Graduate</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="filter-search" class="form-label small fw-bold">Course Name / ID</label>
                            <input type="text" name="search" id="filter-search" class="form-control form-control-sm" placeholder="e.g. CS101, Algorithms" value="<?= htmlspecialchars($filterSearch, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-md-2">
                            <label for="filter-crn" class="form-label small fw-bold">CRN</label>
                            <input type="number" name="crn" id="filter-crn" class="form-control form-control-sm" placeholder="e.g. 1001" value="<?= $filterCrn ? (int)$filterCrn : '' ?>">
                        </div>
                        <div class="col-md-2">
                            <label for="filter-section" class="form-label small fw-bold">Section #</label>
                            <input type="number" name="section" id="filter-section" class="form-control form-control-sm" placeholder="e.g. 1" value="<?= ($filterSection !== null) ? (int)$filterSection : '' ?>">
                        </div>
                        <div class="col-md-2">
                            <label for="filter-credits" class="form-label small fw-bold">Credits</label>
                            <input type="number" name="credits" id="filter-credits" min="1" max="6" class="form-control form-control-sm" placeholder="Any" value="<?= htmlspecialchars((string)($filterCredits ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-md-3">
                            <label for="filter-time-slot" class="form-label small fw-bold">Day / Period</label>
                            <select name="time_slot_id" id="filter-time-slot" class="form-select form-select-sm">
                                <option value="">Any Time Slot</option>
                                <?php foreach ($timeSlots as $ts): ?>
                                    <option value="<?= (int)$ts['Time_Slot_ID'] ?>" <?= ($filterTimeSlot === (int)$ts['Time_Slot_ID']) ? 'selected' : '' ?>>
                                        <?= formatSchedule($ts['Time_Slot_Day'], $ts['Start_Time'], $ts['End_Time']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="filter-instructor" class="form-label small fw-bold">Instructor</label>
                            <input type="text" name="instructor" id="filter-instructor" class="form-control form-control-sm" placeholder="e.g. Knuth, Lovelace" value="<?= htmlspecialchars($filterInstructor, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-md-2">
                            <label for="filter-min-open-seats" class="form-label small fw-bold">Min Open Seats</label>
                            <input type="number" name="min_open_seats" id="filter-min-open-seats" min="0" class="form-control form-control-sm" placeholder="Any" value="<?= htmlspecialchars((string)$filterMinOpenSeats, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-md-4 d-flex gap-2">
                            <button type="submit" class="btn btn-sm btn-primary flex-grow-1">Filter Catalog</button>
                            <?php if ($filterDept || $filterCourseType !== '' || $filterSearch !== '' || $filterCrn || $filterSection !== null || $filterTimeSlot || $filterInstructor !== '' || $filterCredits !== '' || ($filterMinOpenSeats !== '' && $filterMinOpenSeats > 0) || (isset($_GET['semester']) && $_GET['semester'] != $selected_sem_id)): ?>
                                <a href="register.php?semester=<?= (int)$selected_sem_id ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
                            <?php endif; ?>
                            <a href="master_schedule.php?semester=<?= (int)$selected_sem_id ?>" class="btn btn-sm btn-outline-info">Master Schedule</a>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Catalog Results Table -->
            <div class="card-body p-0">
                <?php if (empty($catalogSections)): ?>
                    <div class="p-4 text-center text-muted">
                        No course sections match your search criteria.
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover table-striped mb-0 align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th>CRN</th>
                                    <th>Course ID</th>
                                    <th>Sec</th>
                                    <th>Course Name</th>
                                    <th>Credits</th>
                                    <th>Instructor</th>
                                    <th>Day / Time</th>
                                    <th>Room</th>
                                    <th class="text-center">Enrollment / Allowed</th>
                                    <th class="text-end pe-3">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($catalogSections as $sec): 
                                    $secCrn = (int)$sec['CRN'];
                                    $secCourseId = $sec['Course_ID'];
                                    $secTimeSlotId = (int)$sec['Time_Slot_ID'];
                                    $seatsAvailable = (int)$sec['Available_seats'];
                                    $enrolledCount = (int)($sec['Enrolled_Count'] ?? 0);
                                    $allowedSeats = $enrolledCount + $seatsAvailable;
                                    $isEnrolled = in_array($secCrn, $enrolledCrns, true);
                                    $isEnrolledInCourse = in_array($secCourseId, $enrolledCourseIds, true);
                                    $conflictLabel = null;
                                    if (!$isEnrolled && !$isEnrolledInCourse) {
                                        $confSlots = $timeSlotConflictMap[$secTimeSlotId] ?? [$secTimeSlotId];
                                        foreach ($confSlots as $csId) {
                                            if (isset($enrolledActiveSlotInfo[(int)$csId])) {
                                                $conflictLabel = $enrolledActiveSlotInfo[(int)$csId];
                                                break;
                                            }
                                        }
                                    }
                                ?>
                                    <tr>
                                        <td><strong><?= $secCrn ?></strong></td>
                                        <td><?= htmlspecialchars($secCourseId, ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string)$sec['Section_Number'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td>
                                            <span class="fw-semibold"><?= htmlspecialchars($sec['Course_Name'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <span class="badge bg-secondary-subtle text-secondary small ms-1"><?= htmlspecialchars($sec['Course_Type'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <div class="mt-1 d-flex gap-1">
                                                <button type="button" class="btn btn-outline-info btn-sm py-0 px-2" style="font-size: 0.75rem;"
                                                        data-bs-toggle="modal" data-bs-target="#prereqModal"
                                                        data-course-id="<?= htmlspecialchars($secCourseId, ENT_QUOTES, 'UTF-8') ?>"
                                                        data-course-name="<?= htmlspecialchars($sec['Course_Name'], ENT_QUOTES, 'UTF-8') ?>"
                                                        data-prereqs="<?= htmlspecialchars(json_encode($sec['prerequisites'] ?? []), ENT_QUOTES, 'UTF-8') ?>">
                                                    Prerequisites
                                                </button>
                                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size: 0.75rem;"
                                                        data-bs-toggle="modal" data-bs-target="#courseDescModal"
                                                        data-course-id="<?= htmlspecialchars($secCourseId, ENT_QUOTES, 'UTF-8') ?>"
                                                        data-course-name="<?= htmlspecialchars($sec['Course_Name'], ENT_QUOTES, 'UTF-8') ?>"
                                                        data-course-desc="<?= htmlspecialchars($sec['Course_Description'] ?? 'No description available for this course.', ENT_QUOTES, 'UTF-8') ?>">
                                                    Description
                                                </button>
                                            </div>
                                        </td>
                                        <td><?= htmlspecialchars((string)$sec['Course_Credits'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= renderFacultyLink($sec['Faculty_ID'] ?? 0, $sec['Instructor_Name'], '../') ?></td>
                                        <td>
                                            <?= formatSchedule($sec['Time_Slot_Day'], $sec['Start_Time'], $sec['End_Time']) ?>
                                            <?php if ($conflictLabel !== null): ?>
                                                <div><span class="badge bg-warning text-dark mt-1">Conflicts with <?= htmlspecialchars($conflictLabel, ENT_QUOTES, 'UTF-8') ?></span></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($sec['Building_Name'] . ' ' . $sec['Room_NO'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="text-center">
                                            <?php if ($seatsAvailable <= 0): ?>
                                                <span class="badge bg-danger"><?= $enrolledCount ?> / <?= $allowedSeats ?> (Full)</span>
                                            <?php else: ?>
                                                <span class="badge bg-success"><?= $enrolledCount ?> / <?= $allowedSeats ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end pe-3">
                                            <?php if ($isEnrolled): ?>
                                                <span class="badge bg-success">Enrolled</span>
                                            <?php elseif ($isEnrolledInCourse): ?>
                                                <span class="badge bg-secondary" title="Already enrolled in another section of this course">Enrolled (Other Sec)</span>
                                            <?php elseif ($has_active_holds): ?>
                                                <button type="button" class="btn btn-sm btn-secondary" disabled title="Registration blocked by active hold">Hold</button>
                                            <?php elseif (!$is_reg_open): ?>
                                                <button type="button" class="btn btn-sm btn-secondary" disabled>Closed</button>
                                            <?php elseif ($seatsAvailable <= 0): ?>
                                                <button type="button" class="btn btn-sm btn-danger" disabled>Full</button>
                                            <?php elseif ($conflictLabel !== null): ?>
                                                <button type="button" class="btn btn-sm btn-warning text-dark" disabled title="Schedule overlaps with <?= htmlspecialchars($conflictLabel, ENT_QUOTES, 'UTF-8') ?>">Conflict</button>
                                            <?php else: ?>
                                                <!-- Plain HTML POST Form to register_action.php -->
                                                <form method="POST" action="register_action.php" class="d-inline">
                                                    <input type="hidden" name="csrf_token" value="<?= escapeHtml($regCsrfToken) ?>">
                                                    <input type="hidden" name="crn" value="<?= $secCrn ?>">
                                                    <input type="hidden" name="semester" value="<?= (int)$selected_sem_id ?>">
                                                    <button type="submit" class="btn btn-sm btn-primary">Register</button>
                                                </form>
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

        <!-- Reusable Prerequisites Modal -->
        <div class="modal fade" id="prereqModal" tabindex="-1" aria-labelledby="prereqModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title fs-6 fw-bold" id="prereqModalLabel">Prerequisites</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body" id="prereqModalContent">
                        <!-- Populated by JavaScript -->
                    </div>
                    <div class="modal-footer py-2">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Reusable Course Description Modal -->
        <div class="modal fade" id="courseDescModal" tabindex="-1" aria-labelledby="courseDescModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title fs-6 fw-bold" id="courseDescModalLabel">Course Description</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-0 text-secondary" id="courseDescContent" style="white-space: pre-line;">
                            <!-- Populated by JavaScript -->
                        </p>
                    </div>
                    <div class="modal-footer py-2">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <!-- Bootstrap 5 JS Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const prereqModal = document.getElementById('prereqModal');
        if (prereqModal) {
            prereqModal.addEventListener('show.bs.modal', function(event) {
                const btn = event.relatedTarget;
                const courseId = btn.getAttribute('data-course-id') || '';
                const courseName = btn.getAttribute('data-course-name') || '';
                let prereqs = [];
                try {
                    prereqs = JSON.parse(btn.getAttribute('data-prereqs') || '[]');
                } catch(e) {}

                document.getElementById('prereqModalLabel').textContent = 'Prerequisites: ' + courseId + ' - ' + courseName;
                const container = document.getElementById('prereqModalContent');
                container.replaceChildren();

                if (prereqs && prereqs.length > 0) {
                    const p = document.createElement('p');
                    p.className = 'small text-muted mb-2';
                    p.textContent = 'Required prerequisite course(s):';
                    container.appendChild(p);

                    const ul = document.createElement('ul');
                    ul.className = 'list-group list-group-flush border rounded';
                    prereqs.forEach(function(pr) {
                        const li = document.createElement('li');
                        li.className = 'list-group-item d-flex justify-content-between align-items-center';
                        li.textContent = pr.Course_ID + ' - ' + pr.Course_Name;
                        ul.appendChild(li);
                    });
                    container.appendChild(ul);
                } else {
                    const div = document.createElement('div');
                    div.className = 'alert alert-secondary mb-0 py-2 small';
                    div.textContent = 'None — No prerequisites required for this course.';
                    container.appendChild(div);
                }
            });
        }

        const descModal = document.getElementById('courseDescModal');
        if (descModal) {
            descModal.addEventListener('show.bs.modal', function(event) {
                const btn = event.relatedTarget;
                const courseId = btn.getAttribute('data-course-id') || '';
                const courseName = btn.getAttribute('data-course-name') || '';
                const desc = btn.getAttribute('data-course-desc') || 'No description available for this course.';

                document.getElementById('courseDescModalLabel').textContent = 'Description: ' + courseId + ' - ' + courseName;
                document.getElementById('courseDescContent').textContent = desc;
            });
        }
    });
    </script>
</body>
</html>
