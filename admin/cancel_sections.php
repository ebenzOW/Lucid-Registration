<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Low-Enrollment Course Section Cancellations
 *
 * Allows Level 2+ administrators to inspect and cancel upcoming-semester active
 * course sections with fewer than 5 enrolled students during the final 10-day
 * pre-semester window.
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/ui_helpers.php';
require_once __DIR__ . '/../includes/auth_helpers.php';
require_once __DIR__ . '/../includes/schedule_helpers.php';

$admin_id = (int)$userID;
$secLevel = (int)($_SESSION['Security_Level'] ?? 1);
$canWrite = ($secLevel >= 2);
$csrfToken = getCsrfToken('admin_cancel_section_csrf');

$successMessage = $_SESSION['success_message'] ?? null;
$errorMessage   = $_SESSION['error_message'] ?? null;
unset($_SESSION['success_message'], $_SESSION['error_message']);

$monitor = getLowEnrollmentCancellationMonitor($conn);
$cancellableSections = getCancellableLowEnrollmentSections($conn);

$cancelledStmt = $conn->prepare("
    SELECT cs.CRN, cs.Course_ID, cs.Section_Number, cs.Available_seats,
           c.Course_Name, c.Course_Credits, c.Course_Type,
           dept.Department_Name,
           cs.Faculty_ID,
           COALESCE(CONCAT(u_fac.User_FName, ' ', u_fac.User_LName), 'Staff') AS Instructor_Name,
           ts.Time_Slot_Day, p.Start_Time, p.End_Time,
           b.Building_Name, r.Room_NO, r.Room_Type,
           s.Semester_ID, s.Semester_Name, s.Semester_Year, s.Start_Date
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
    WHERE s.Start_Date > CURRENT_DATE()
      AND COALESCE(cs.Status, 'Active') = 'Cancelled'
    ORDER BY s.Start_Date ASC, c.Course_ID ASC, cs.Section_Number ASC
");
$cancelledStmt->execute();
$cancelledUpcoming = $cancelledStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$cancelledStmt->close();

$activeWindows = $monitor['active_windows'] ?? [];
$cancellableCount = (int)($monitor['cancellable_count'] ?? 0);
$nextUpcoming = $monitor['next_upcoming'] ?? null;
$isWindowLive = !empty($activeWindows);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Low-Enrollment Section Cancellations | Lucid University Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">

    <?= renderAdminNavbar($conn, $admin_id, 'master_schedule.php') ?>

    <div class="container-fluid px-lg-5 mb-5">

        <!-- Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
            <div>
                <h2 class="fw-bold mb-1">Low-Enrollment Course Section Cancellations</h2>
                <div class="text-secondary small">
                    Cancel upcoming-semester active sections with fewer than 5 enrolled students during the final 10 days before semester start.
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a href="master_schedule.php" class="btn btn-outline-primary btn-sm">
                    &larr; Master Schedule
                </a>
                <a href="admin_dashboard.php" class="btn btn-outline-secondary btn-sm">
                    &larr; Back to Dashboard
                </a>
            </div>
        </div>

        <?php if (!$canWrite): ?>
            <div class="alert alert-warning shadow-sm mb-4">
                <strong>Read-Only Access (Security Level 1):</strong> Cancelling course sections requires Security Level 2 or higher.
            </div>
        <?php endif; ?>

        <?php if ($successMessage): ?>
            <div class="alert alert-success alert-dismissible fade show shadow-sm mb-4" role="alert">
                <strong>Success:</strong> <?= escapeHtml($successMessage) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if ($errorMessage): ?>
            <div class="alert alert-danger alert-dismissible fade show shadow-sm mb-4" role="alert">
                <strong>Cancellation Blocked:</strong> <?= escapeHtml($errorMessage) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Monitor Status Banner -->
        <div class="card shadow-sm border-0 mb-4 <?= ($isWindowLive && $cancellableCount > 0) ? 'border-start border-danger border-4' : ($isWindowLive ? 'border-start border-success border-4' : 'border-start border-secondary border-4') ?>">
            <div class="card-body p-4 bg-white rounded-3">
                <div class="row align-items-center g-3">
                    <div class="col-lg-8">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                            <?php if ($isWindowLive && $cancellableCount > 0): ?>
                                <span class="badge bg-danger fs-6">Window Live: <?= $cancellableCount ?> Eligible (&lt; 5 Enrolled)</span>
                            <?php elseif ($isWindowLive): ?>
                                <span class="badge bg-success fs-6">Window Live: 0 Low-Enrollment Sections</span>
                            <?php else: ?>
                                <span class="badge bg-secondary fs-6">Window Inactive</span>
                            <?php endif; ?>
                            <span class="text-muted small">Policy: Active upcoming sections (&lt; 5 enrolled) within 10 days of Start Date</span>
                        </div>
                        <?php if ($isWindowLive): ?>
                            <div class="small text-dark">
                                Active Window Term(s):
                                <?php
                                $winLabels = [];
                                foreach ($activeWindows as $aw) {
                                    $winLabels[] = trim($aw['Semester_Name'] . ' ' . $aw['Semester_Year'])
                                        . ' (Starts ' . date('M j, Y', strtotime((string)$aw['Start_Date']))
                                        . ' — in ' . (int)$aw['days_until_start'] . ' day' . ((int)$aw['days_until_start'] === 1 ? '' : 's') . ')';
                                }
                                echo escapeHtml(implode('; ', $winLabels));
                                ?>
                            </div>
                        <?php elseif ($nextUpcoming): ?>
                            <div class="small text-secondary">
                                Next Upcoming Term:
                                <strong><?= escapeHtml($nextUpcoming['Semester_Name'] . ' ' . $nextUpcoming['Semester_Year']) ?></strong>
                                &bull; Starts <strong><?= escapeHtml(date('M j, Y', strtotime((string)$nextUpcoming['Start_Date']))) ?></strong>
                                &bull; Cancellation Window Opens <strong><?= escapeHtml(date('M j, Y', strtotime((string)$nextUpcoming['window_open_date']))) ?></strong>
                                (in <?= (int)$nextUpcoming['days_until_start'] ?> days).
                            </div>
                        <?php else: ?>
                            <div class="small text-secondary">No upcoming semesters are currently scheduled.</div>
                        <?php endif; ?>
                    </div>
                    <div class="col-lg-4 text-lg-end">
                        <div class="small text-muted text-uppercase fw-semibold">Eligible Low-Enrollment Sections</div>
                        <div class="display-6 fw-bold <?= $cancellableCount > 0 ? 'text-danger' : 'text-success' ?>">
                            <?= $cancellableCount ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Cancellable Low-Enrollment Sections Table -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h5 class="mb-0 fw-bold">Cancellable Low-Enrollment Sections (&lt; 5 Enrolled)</h5>
                <span id="cancellableCountBadge" class="badge bg-secondary"><?= count($cancellableSections) ?> Section<?= count($cancellableSections) === 1 ? '' : 's' ?></span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($cancellableSections)): ?>
                    <div class="p-5 text-center text-muted">
                        <?php if ($isWindowLive): ?>
                            <h6 class="fw-bold text-success mb-1">No Low-Enrollment Sections Found</h6>
                            <p class="small mb-0">All active sections in the active cancellation window currently have 5 or more enrolled students.</p>
                        <?php else: ?>
                            <h6 class="fw-bold text-secondary mb-1">Cancellation Window Is Not Currently Active</h6>
                            <p class="small mb-0">Sections can only be cancelled during the final 10 days prior to an upcoming semester's Start Date.</p>
                        <?php endif; ?>
                    </div>
                <?php else:
                    $cancelDepts = [];
                    foreach ($cancellableSections as $secRow) {
                        $dName = trim((string)($secRow['Department_Name'] ?? 'General'));
                        if ($dName !== '') {
                            $cancelDepts[$dName] = true;
                        }
                    }
                    $cancelDeptList = array_keys($cancelDepts);
                    sort($cancelDeptList, SORT_NATURAL | SORT_FLAG_CASE);
                ?>
                    <div class="p-3 bg-light border-bottom">
                        <div class="row g-2 align-items-center">
                            <div class="col-md-5">
                                <input type="text" id="cancelSearchInput" class="form-control form-control-sm"
                                       placeholder="Filter by CRN, Course ID, Course Name, or Instructor...">
                            </div>
                            <div class="col-md-4">
                                <select id="cancelDeptFilter" class="form-select form-select-sm">
                                    <option value="">All Departments</option>
                                    <?php foreach ($cancelDeptList as $deptOpt): ?>
                                        <option value="<?= escapeHtml($deptOpt) ?>"><?= escapeHtml($deptOpt) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3 d-flex justify-content-md-end">
                                <button type="button" id="cancelFilterReset" class="btn btn-outline-secondary btn-sm">Reset Filters</button>
                            </div>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover table-striped mb-0 align-middle small">
                            <thead class="table-light">
                                <tr>
                                    <th>CRN</th>
                                    <th>Course ID</th>
                                    <th>Sec</th>
                                    <th>Course Name</th>
                                    <th>Department</th>
                                    <th class="text-center">Credits</th>
                                    <th>Instructor</th>
                                    <th>Day / Time</th>
                                    <th>Location</th>
                                    <th class="text-center">Enrolled / Allowed</th>
                                    <th>Semester &amp; Starts In</th>
                                    <th class="text-end pe-3">Action</th>
                                </tr>
                            </thead>
                            <tbody id="cancelSectionsTbody">
                                <?php foreach ($cancellableSections as $sec):
                                    $secCrn = (int)$sec['CRN'];
                                    $semLabel = trim($sec['Semester_Name'] . ' ' . $sec['Semester_Year']);
                                    $schedStr = trim($sec['Time_Slot_Day'] . ' ' . date('g:i A', strtotime((string)$sec['Start_Time'])) . '–' . date('g:i A', strtotime((string)$sec['End_Time'])));
                                    $locStr = trim($sec['Building_Name'] . ' ' . $sec['Room_NO']);
                                    $deptStr = trim((string)($sec['Department_Name'] ?? 'General'));
                                    $searchHaystack = strtolower($secCrn . ' ' . $sec['Course_ID'] . ' ' . $sec['Course_Name'] . ' ' . $sec['Instructor_Name']);
                                ?>
                                    <tr class="cancel-section-row"
                                        data-search="<?= escapeHtml($searchHaystack) ?>"
                                        data-dept="<?= escapeHtml($deptStr) ?>">
                                        <td><strong><?= $secCrn ?></strong></td>
                                        <td><span class="badge text-bg-light border"><?= escapeHtml($sec['Course_ID']) ?></span></td>
                                        <td><?= (int)$sec['Section_Number'] ?></td>
                                        <td>
                                            <span class="fw-semibold"><?= escapeHtml($sec['Course_Name']) ?></span>
                                            <span class="badge bg-secondary-subtle text-secondary ms-1"><?= escapeHtml($sec['Course_Type']) ?></span>
                                        </td>
                                        <td><?= escapeHtml($sec['Department_Name'] ?? 'General') ?></td>
                                        <td class="text-center fw-bold"><?= (int)$sec['Course_Credits'] ?></td>
                                        <td><?= renderFacultyLink($sec['Faculty_ID'] ?? 0, $sec['Instructor_Name'], '../') ?></td>
                                        <td><?= formatSchedule($sec['Time_Slot_Day'], $sec['Start_Time'], $sec['End_Time']) ?></td>
                                        <td>
                                            <?= escapeHtml($locStr) ?>
                                            <div class="text-muted" style="font-size: 0.72rem;"><?= escapeHtml($sec['Room_Type']) ?></div>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge bg-danger">
                                                <?= (int)$sec['Enrolled_Count'] ?> / <?= (int)$sec['Allowed_Seats'] ?>
                                            </span>
                                        </td>
                                        <td>
                                            <div class="fw-semibold"><?= escapeHtml($semLabel) ?></div>
                                            <div class="text-danger" style="font-size: 0.75rem;">
                                                Starts <?= escapeHtml(date('M j, Y', strtotime((string)$sec['Start_Date']))) ?>
                                                (<?= (int)$sec['days_until_start'] ?>d)
                                            </div>
                                        </td>
                                        <td class="text-end pe-3">
                                            <?php if ($canWrite): ?>
                                                <button type="button"
                                                        class="btn btn-danger btn-sm"
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#cancelSectionModal"
                                                        data-crn="<?= $secCrn ?>"
                                                        data-course="<?= escapeHtml($sec['Course_ID'] . ' Sec ' . $sec['Section_Number'] . ' — ' . $sec['Course_Name']) ?>"
                                                        data-instructor="<?= escapeHtml($sec['Instructor_Name']) ?>"
                                                        data-schedule="<?= escapeHtml($schedStr . ' | ' . $locStr) ?>"
                                                        data-semester="<?= escapeHtml($semLabel) ?>"
                                                        data-enrolled="<?= (int)$sec['Enrolled_Count'] ?>">
                                                    Cancel Section
                                                </button>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-secondary btn-sm" disabled title="Requires Security Level 2 or higher">
                                                    Cancel Section
                                                </button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr id="cancelNoMatchRow" class="d-none">
                                    <td colspan="12" class="text-center text-muted py-4">
                                        No cancellable sections match your current search or department filter.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Cancelled Upcoming Sections Table -->
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h5 class="mb-0 fw-bold">Cancelled Upcoming Sections</h5>
                <span class="badge bg-danger"><?= count($cancelledUpcoming) ?> Cancelled</span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($cancelledUpcoming)): ?>
                    <div class="p-4 text-center text-muted small">
                        No upcoming semester course sections are currently marked as Cancelled.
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
                                    <th>Department</th>
                                    <th class="text-center">Credits</th>
                                    <th>Instructor</th>
                                    <th>Day / Time</th>
                                    <th>Location</th>
                                    <th>Semester</th>
                                    <th class="text-center">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($cancelledUpcoming as $cSec): ?>
                                    <tr>
                                        <td><strong><?= (int)$cSec['CRN'] ?></strong></td>
                                        <td><span class="badge text-bg-light border"><?= escapeHtml($cSec['Course_ID']) ?></span></td>
                                        <td><?= (int)$cSec['Section_Number'] ?></td>
                                        <td>
                                            <span class="fw-semibold"><?= escapeHtml($cSec['Course_Name']) ?></span>
                                            <span class="badge bg-secondary-subtle text-secondary ms-1"><?= escapeHtml($cSec['Course_Type']) ?></span>
                                        </td>
                                        <td><?= escapeHtml($cSec['Department_Name'] ?? 'General') ?></td>
                                        <td class="text-center fw-bold"><?= (int)$cSec['Course_Credits'] ?></td>
                                        <td><?= renderFacultyLink($cSec['Faculty_ID'] ?? 0, $cSec['Instructor_Name'], '../') ?></td>
                                        <td><?= formatSchedule($cSec['Time_Slot_Day'], $cSec['Start_Time'], $cSec['End_Time']) ?></td>
                                        <td><?= escapeHtml($cSec['Building_Name'] . ' ' . $cSec['Room_NO']) ?></td>
                                        <td><?= escapeHtml($cSec['Semester_Name'] . ' ' . $cSec['Semester_Year']) ?></td>
                                        <td class="text-center"><span class="badge bg-danger">Cancelled</span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

    </div>

    <!-- Cancel Section Confirmation Modal -->
    <?php if ($canWrite): ?>
        <div class="modal fade" id="cancelSectionModal" tabindex="-1" aria-labelledby="cancelSectionModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-danger">
                    <form method="POST" action="cancel_sections_process.php">
                        <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                        <input type="hidden" name="crn" id="cancelModalCrnInput" value="">

                        <div class="modal-header bg-danger text-white">
                            <h5 class="modal-title fw-bold" id="cancelSectionModalLabel">Confirm Low-Enrollment Section Cancellation</h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <ul class="list-group list-group-flush border rounded mb-3 small">
                                <li class="list-group-item d-flex justify-content-between">
                                    <span class="text-muted">CRN:</span>
                                    <strong id="cancelModalCrnDisplay"></strong>
                                </li>
                                <li class="list-group-item d-flex justify-content-between">
                                    <span class="text-muted">Course:</span>
                                    <strong id="cancelModalCourseDisplay" class="text-end ms-2"></strong>
                                </li>
                                <li class="list-group-item d-flex justify-content-between">
                                    <span class="text-muted">Instructor:</span>
                                    <strong id="cancelModalInstructorDisplay"></strong>
                                </li>
                                <li class="list-group-item d-flex justify-content-between">
                                    <span class="text-muted">Schedule / Room:</span>
                                    <span id="cancelModalScheduleDisplay" class="text-end ms-2"></span>
                                </li>
                                <li class="list-group-item d-flex justify-content-between">
                                    <span class="text-muted">Semester:</span>
                                    <strong id="cancelModalSemesterDisplay"></strong>
                                </li>
                                <li class="list-group-item d-flex justify-content-between">
                                    <span class="text-muted">Current Enrollment:</span>
                                    <strong class="text-danger" id="cancelModalEnrolledDisplay"></strong>
                                </li>
                            </ul>

                            <div class="mb-3">
                                <label for="admin_reason" class="form-label small fw-bold">
                                    Cancellation Notice Reason (Optional)
                                </label>
                                <textarea name="admin_reason"
                                          id="admin_reason"
                                          rows="3"
                                          maxlength="255"
                                          class="form-control form-control-sm"
                                          placeholder="Section cancelled due to low enrollment (&lt; 5 students). Please register for an alternate section."></textarea>
                            </div>

                            <div class="alert alert-danger mb-0 small">
                                Cancelling this section will mark it <strong>Cancelled</strong>, remove all enrolled students and attendance records for this CRN, restore seats, post dashboard notifications, and send cancellation emails.
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Keep Section</button>
                            <button type="submit" class="btn btn-danger btn-sm fw-semibold">Confirm Cancel Section</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        const searchInput = document.getElementById('cancelSearchInput');
        const deptFilter  = document.getElementById('cancelDeptFilter');
        const resetBtn    = document.getElementById('cancelFilterReset');
        const countBadge  = document.getElementById('cancellableCountBadge');
        const noMatchRow  = document.getElementById('cancelNoMatchRow');
        const rows        = document.querySelectorAll('#cancelSectionsTbody tr.cancel-section-row');

        function applyCancelFilters() {
            if (!rows.length) return;
            const q = (searchInput ? searchInput.value.trim().toLowerCase() : '');
            const dept = (deptFilter ? deptFilter.value : '');
            let visible = 0;

            rows.forEach(function (row) {
                const hay = (row.getAttribute('data-search') || '');
                const rDept = (row.getAttribute('data-dept') || '');
                const matchesSearch = (q === '' || hay.indexOf(q) !== -1);
                const matchesDept = (dept === '' || rDept === dept);
                const show = matchesSearch && matchesDept;
                row.classList.toggle('d-none', !show);
                if (show) visible++;
            });

            if (countBadge) {
                countBadge.textContent = visible + ' Section' + (visible === 1 ? '' : 's');
            }
            if (noMatchRow) {
                noMatchRow.classList.toggle('d-none', visible > 0);
            }
        }

        if (searchInput) searchInput.addEventListener('input', applyCancelFilters);
        if (deptFilter) deptFilter.addEventListener('change', applyCancelFilters);
        if (resetBtn) {
            resetBtn.addEventListener('click', function () {
                if (searchInput) searchInput.value = '';
                if (deptFilter) deptFilter.value = '';
                applyCancelFilters();
            });
        }
    });
    </script>
    <?php if ($canWrite): ?>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            const modalEl = document.getElementById('cancelSectionModal');
            if (!modalEl) return;

            modalEl.addEventListener('show.bs.modal', function (event) {
                const btn = event.relatedTarget;
                if (!btn) return;
                const crn = btn.getAttribute('data-crn') || '';
                const course = btn.getAttribute('data-course') || '';
                const instructor = btn.getAttribute('data-instructor') || '';
                const schedule = btn.getAttribute('data-schedule') || '';
                const semester = btn.getAttribute('data-semester') || '';
                const enrolled = btn.getAttribute('data-enrolled') || '0';

                document.getElementById('cancelModalCrnInput').value = crn;
                document.getElementById('cancelModalCrnDisplay').textContent = crn;
                document.getElementById('cancelModalCourseDisplay').textContent = course;
                document.getElementById('cancelModalInstructorDisplay').textContent = instructor;
                document.getElementById('cancelModalScheduleDisplay').textContent = schedule;
                document.getElementById('cancelModalSemesterDisplay').textContent = semester;
                document.getElementById('cancelModalEnrolledDisplay').textContent = enrolled + ' student(s)';
                document.getElementById('admin_reason').value = '';
            });
        });
        </script>
    <?php endif; ?>
</body>
</html>
