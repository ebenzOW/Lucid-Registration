<?php
require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/ui_helpers.php';
require_once __DIR__ . '/../includes/schedule_helpers.php';

$admin_id = (int)$userID;

$advStmt = $conn->prepare("
    SELECT
        COUNT(*) AS total_ft_faculty,
        SUM(CASE WHEN COALESCE(ac.advisee_cnt, 0) < 15 THEN 1 ELSE 0 END) AS eligible_faculty_count,
        SUM(CASE WHEN COALESCE(ac.advisee_cnt, 0) >= 15 THEN 1 ELSE 0 END) AS full_faculty_count
    FROM FULL_TIME_FACULTY ft
    LEFT JOIN (
        SELECT Faculty_ID, COUNT(*) AS advisee_cnt
        FROM ADVISOR_STUDENT
        GROUP BY Faculty_ID
    ) ac ON ft.Faculty_ID = ac.Faculty_ID
");
$advStmt->execute();
$advisingOverview = $advStmt->get_result()->fetch_assoc() ?: [
    'total_ft_faculty'       => 0,
    'eligible_faculty_count' => 0,
    'full_faculty_count'     => 0,
];
$advStmt->close();

$cancelMonitor = getLowEnrollmentCancellationMonitor($conn);

$reqCountStmt = $conn->prepare("
    SELECT
        (SELECT COUNT(*) FROM PROFILE_CHANGE_REQUESTS WHERE Request_Status = 'Pending') AS pending_profile,
        (SELECT COUNT(*) FROM GRADE_CHANGE_REQUESTS WHERE Request_Status = 'Pending') AS pending_grade
");
$reqCountStmt->execute();
$pendingCounts = $reqCountStmt->get_result()->fetch_assoc() ?: [
    'pending_profile' => 0,
    'pending_grade'   => 0,
];
$reqCountStmt->close();
$pendingProfileCount = (int)$pendingCounts['pending_profile'];
$pendingGradeCount   = (int)$pendingCounts['pending_grade'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard | Lucid University</title>
    <!-- Minimal Clean Bootstrap 5.3 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">

    <!-- Unified Admin Top Navigation -->
    <?= renderAdminNavbar($conn, $admin_id, basename($_SERVER['PHP_SELF'])) ?>

    <div class="container-fluid px-lg-5 mb-5">

        <!-- Welcome Banner Card -->
        <div class="card shadow-sm mb-4 border-0">
            <div class="card-body p-4 bg-white rounded-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h2 class="fw-bold mb-1">Administrator Dashboard</h2>
                        <div class="text-secondary">
                            Hello, <?= htmlspecialchars(trim(($_SESSION["User"]["User_FName"] ?? 'Administrator') . ' ' . ($_SESSION["User"]["User_LName"] ?? '')), ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    </div>
                    <div>
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-3 py-2 fs-6">
                            Security Level: <?= htmlspecialchars((string)($_SESSION["Security_Level"] ?? '1')) ?>
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Admin Portal Actions Grid -->
        <h4 class="fw-bold text-dark mb-3">Administrative Services</h4>
        <div class="row g-3">
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Create New User</h5>
                        <p class="text-secondary small flex-grow-1">
                            Provision new student, faculty, and administrator accounts with profile data, system credentials, and department assignments.
                        </p>
                        <a href="create_user.php" class="btn btn-outline-primary btn-sm mt-2">
                            Create User &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">View All Users</h5>
                        <p class="text-secondary small flex-grow-1">
                            Browse, inspect, and review all active registered university accounts, personal contact details, and role classifications.
                        </p>
                        <a href="view_users.php" class="btn btn-outline-primary btn-sm mt-2">
                            View Directory &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Manage Schedule &amp; Course Sections</h5>
                        <p class="text-secondary small flex-grow-1">
                            View and filter the university master schedule, inspect section rosters and attendance matrices, edit existing offerings, and schedule new course sections.
                        </p>
                        <div class="d-flex flex-wrap gap-2 mt-2">
                            <a href="master_schedule.php" class="btn btn-outline-primary btn-sm">
                                View Master Schedule &rarr;
                            </a>
                            <?php if ((int)($_SESSION['Security_Level'] ?? 1) >= 2): ?>
                                <a href="create_course_section.php" class="btn btn-outline-primary btn-sm">
                                    + Create Section
                                </a>
                            <?php else: ?>
                                <button type="button" class="btn btn-outline-primary btn-sm" disabled title="Requires Security Level 2 or higher">
                                    + Create Section
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Manage Enrollments</h5>
                        <p class="text-secondary small flex-grow-1">
                            Add or drop students in course sections within open academic registration and drop deadlines.
                        </p>
                        <a href="manage_enrollments.php" class="btn btn-outline-primary btn-sm mt-2">
                            Manage Enrollments &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Manage Time Slots &amp; Periods</h5>
                        <p class="text-secondary small flex-grow-1">
                            View university days, configure class periods, and create or manage reusable time slots.
                        </p>
                        <a href="manage_time_slots.php" class="btn btn-outline-primary btn-sm mt-2">
                            Manage Time Slots &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Manage Courses &amp; Prerequisites</h5>
                        <p class="text-secondary small flex-grow-1">
                            Create, update, filter, and inspect curriculum course offerings, credit values, departments, and prerequisite rule dependencies.
                        </p>
                        <a href="manage_courses.php" class="btn btn-outline-primary btn-sm mt-2">
                            Manage Courses &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Manage Student Holds</h5>
                        <p class="text-secondary small flex-grow-1">
                            Inspect active account holds, apply registration restrictions, and resolve student financial, academic, or disciplinary holds.
                        </p>
                        <a href="manage_holds.php" class="btn btn-outline-primary btn-sm mt-2">
                            Manage Holds &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Semesters &amp; Deadlines</h5>
                        <p class="text-secondary small flex-grow-1">
                            View and manage academic terms, start and end dates, registration windows, add/drop deadlines, and grade submission timelines.
                        </p>
                        <a href="semesters.php" class="btn btn-outline-primary btn-sm mt-2">
                            Manage Semesters &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Majors &amp; Minors</h5>
                        <p class="text-secondary small flex-grow-1">
                            Review and configure degree majors, academic minors, required completion credits, and curriculum course requirements.
                        </p>
                        <a href="majors_minors.php" class="btn btn-outline-primary btn-sm mt-2">
                            Manage Majors &amp; Minors &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Academic Advising</h5>
                        <p class="text-secondary small flex-grow-1">
                            Inspect student advisor assignments, review faculty advisee rosters, verify advising capacities (max 15), and assign eligible full-time faculty.
                        </p>
                        <div class="small text-primary fw-semibold mb-2">
                            Eligible Faculty: <?= (int)$advisingOverview['eligible_faculty_count'] ?>
                            <span class="text-muted fw-normal">(<?= (int)$advisingOverview['full_faculty_count'] ?> of <?= (int)$advisingOverview['total_ft_faculty'] ?> Full-Time at 15/15 capacity)</span>
                        </div>
                        <a href="manage_advisors.php" class="btn btn-outline-primary btn-sm mt-2">
                            Manage Advising &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Academic Departments</h5>
                        <p class="text-secondary small flex-grow-1">
                            View department programs and manage department records, contact information, offices, and chairs.
                        </p>
                        <a href="manage_departments.php" class="btn btn-outline-primary btn-sm mt-2">
                            Manage Departments &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Campus Facilities</h5>
                        <p class="text-secondary small flex-grow-1">
                            Configure campus buildings, lecture halls, computer labs, and faculty office capacities.
                        </p>
                        <a href="manage_facilities.php" class="btn btn-outline-primary btn-sm mt-2">
                            Manage Facilities &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <?php
                $monActiveWins = $cancelMonitor['active_windows'] ?? [];
                $monCount = (int)($cancelMonitor['cancellable_count'] ?? 0);
                $monNext = $cancelMonitor['next_upcoming'] ?? null;
                $monBorderClass = (!empty($monActiveWins) && $monCount > 0) ? 'border-start border-danger border-4' : '';
            ?>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0 <?= $monBorderClass ?>">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Low-Enrollment Section Cancellations</h5>
                        <p class="text-secondary small flex-grow-1">
                            Cancel active upcoming-semester sections with fewer than 5 enrolled students during the final 10-day pre-semester window.
                        </p>
                        <div class="mb-2 small">
                            <?php if (!empty($monActiveWins) && $monCount > 0):
                                $firstWin = $monActiveWins[0];
                            ?>
                                <span class="badge bg-danger">Window Live: <?= $monCount ?> Eligible (&lt; 5 Enrolled)</span>
                                <div class="text-danger fw-semibold mt-1">
                                    <?= htmlspecialchars($firstWin['Semester_Name'] . ' ' . $firstWin['Semester_Year'], ENT_QUOTES, 'UTF-8') ?>
                                    (Starts in <?= (int)$firstWin['days_until_start'] ?> day<?= (int)$firstWin['days_until_start'] === 1 ? '' : 's' ?>)
                                </div>
                            <?php elseif (!empty($monActiveWins)): ?>
                                <span class="badge bg-success">Window Live: 0 Low-Enrollment Sections</span>
                            <?php else: ?>
                                <span class="badge bg-secondary">Window Inactive</span>
                                <?php if ($monNext): ?>
                                    <div class="text-muted mt-1">
                                        <?= htmlspecialchars($monNext['Semester_Name'] . ' ' . $monNext['Semester_Year'], ENT_QUOTES, 'UTF-8') ?>:
                                        Starts <?= htmlspecialchars(date('M j, Y', strtotime((string)$monNext['Start_Date'])), ENT_QUOTES, 'UTF-8') ?>
                                        &bull; Opens <?= htmlspecialchars(date('M j, Y', strtotime((string)$monNext['window_open_date'])), ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <a href="cancel_sections.php" class="btn <?= (!empty($monActiveWins) && $monCount > 0) ? 'btn-outline-danger' : 'btn-outline-primary' ?> btn-sm mt-2">
                            Manage Cancellations &rarr;
                        </a>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2">Change Requests &amp; Audit Log</h5>
                        <p class="text-secondary small flex-grow-1">
                            Review pending student/faculty profile updates and post-deadline faculty grade change requests, and inspect the system audit trail.
                        </p>
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <span class="badge <?= $pendingProfileCount > 0 ? 'bg-warning text-dark' : 'bg-secondary-subtle text-secondary border' ?>">
                                Pending Profile: <?= $pendingProfileCount ?>
                            </span>
                            <span class="badge <?= $pendingGradeCount > 0 ? 'bg-danger' : 'bg-secondary-subtle text-secondary border' ?>">
                                Pending Grade: <?= $pendingGradeCount ?>
                            </span>
                        </div>
                        <a href="manage_change_requests.php" class="btn btn-outline-primary btn-sm mt-2">
                            Review Requests &rarr;
                        </a>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <!-- Bootstrap 5.3 JS Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
