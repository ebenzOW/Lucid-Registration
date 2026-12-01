<?php
/**
 * Lucid University Course Registration System
 * Public Portal - Master Course Schedule Search
 *
 * Read-only public browser for academic term course offerings.
 * Supports filtering by semester, department, course level (Undergraduate/Graduate),
 * keyword/course ID, CRN, section, time slot, instructor, room, credits, and seat availability.
 */

require_once 'db_connect.php';
require_once __DIR__ . '/includes/ui_helpers.php';
require_once __DIR__ . '/includes/schedule_helpers.php';

// 1. Fetch Filter Dropdown Options
$filterOptions = getMasterScheduleFilterOptions($conn);
$semesters     = $filterOptions['semesters'];
$departments   = $filterOptions['departments'];
$timeSlots     = $filterOptions['time_slots'];

// 2. Determine Selected Semester (supports ?semester=upcoming, ?semester=current, or integer Semester_ID)
$activeTerms = getActiveSemesters($conn, true);
$rawSemester = isset($_GET['semester']) ? trim((string)$_GET['semester']) : '';
if ($rawSemester === 'upcoming') {
    $selected_sem_id = $activeTerms['upcoming_id'] ?? $activeTerms['current_id'];
} elseif ($rawSemester === 'current') {
    $selected_sem_id = $activeTerms['current_id'] ?? $activeTerms['upcoming_id'];
} else {
    $parsedSem = filter_var($rawSemester, FILTER_VALIDATE_INT);
    $selected_sem_id = ($parsedSem && $parsedSem > 0)
        ? (int)$parsedSem
        : ($activeTerms['upcoming_id'] ?? $activeTerms['current_id']);
}
$selected_sem_id = (int)($selected_sem_id ?: ($semesters[0]['Semester_ID'] ?? 0));

// 3. Fetch Semester Metadata
$semInfo = $selected_sem_id ? getSemesterInfo($conn, $selected_sem_id) : null;
$is_past_sem = isPastSemester($semInfo);
$semester_name = $semInfo ? ($semInfo['Semester_Name'] . ' ' . $semInfo['Semester_Year']) : ("Term " . $selected_sem_id);

// 4. Extract Search Filter Inputs
$filterCrn        = isset($_GET['crn']) ? filter_var($_GET['crn'], FILTER_VALIDATE_INT) : null;
$filterDept       = isset($_GET['dept']) ? filter_var($_GET['dept'], FILTER_VALIDATE_INT) : null;
$filterCourseType = isset($_GET['course_type']) && in_array($_GET['course_type'], ['Undergraduate', 'Graduate'], true) ? $_GET['course_type'] : '';
$filterSearch     = isset($_GET['search']) ? trim($_GET['search']) : '';
$filterSection    = (isset($_GET['section']) && trim($_GET['section']) !== '') ? trim($_GET['section']) : null;
$filterTimeSlot   = isset($_GET['time_slot_id']) ? filter_var($_GET['time_slot_id'], FILTER_VALIDATE_INT) : null;
$filterInstructor = isset($_GET['instructor']) ? trim($_GET['instructor']) : '';
$filterRoom       = isset($_GET['room']) ? trim($_GET['room']) : '';
$filterCredits         = isset($_GET['credits']) ? (trim($_GET['credits']) !== '' ? filter_var($_GET['credits'], FILTER_VALIDATE_INT) : '') : '';
$filterMinOpenSeatsRaw = (!$is_past_sem && isset($_GET['min_open_seats'])) ? trim((string)$_GET['min_open_seats']) : '';
$filterMinOpenSeats    = ($filterMinOpenSeatsRaw !== '' && filter_var($filterMinOpenSeatsRaw, FILTER_VALIDATE_INT) !== false && (int)$filterMinOpenSeatsRaw >= 0) ? (int)$filterMinOpenSeatsRaw : '';

$searchFilters = [
    'semester_id'    => $selected_sem_id,
    'crn'            => $filterCrn,
    'dept'           => $filterDept,
    'course_type'    => $filterCourseType,
    'search'         => $filterSearch,
    'section'        => $filterSection,
    'time_slot_id'   => $filterTimeSlot,
    'instructor'     => $filterInstructor,
    'room'           => $filterRoom,
    'credits'        => ($filterCredits !== '' ? $filterCredits : null),
    'min_open_seats' => ($filterMinOpenSeats !== '' ? $filterMinOpenSeats : null),
];

// 5. Query Master Schedule Results
$sections     = searchMasterSchedule($conn, $searchFilters);
$totalResults = count($sections);

$hasActiveFilters = (
    $filterCrn || $filterDept || $filterCourseType !== '' || $filterSearch !== '' ||
    $filterSection !== null || $filterTimeSlot || $filterInstructor !== '' ||
    $filterRoom !== '' || $filterCredits !== '' || ($filterMinOpenSeats !== '' && $filterMinOpenSeats > 0)
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Master Schedule &bull; <?= htmlspecialchars($semester_name, ENT_QUOTES, 'UTF-8') ?> | Lucid University</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light d-flex flex-column min-vh-100">

    <!-- Unified Public Top Navigation -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm mb-4">
        <div class="container">
            <a class="navbar-brand fw-bold" href="index.html">Lucid University</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#publicNav"
                aria-controls="publicNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="publicNav">
                <ul class="navbar-nav ms-auto mb-2 mb-lg-0 align-items-lg-center">
                    <li class="nav-item">
                        <a class="nav-link" href="index.html">Home</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="view_departments.php">Departments</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link active" aria-current="page" href="master_schedule.php">Master Schedule</a>
                    </li>
                    <li class="nav-item">
                        <a class="btn btn-outline-light btn-sm ms-lg-2 px-3" href="login.php">Login</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <main class="container mb-5 flex-grow-1">

        <!-- Page Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
            <div>
                <h1 class="h2 fw-bold mb-1">Master Course Schedule</h1>
                <div class="text-secondary">
                    Browse and filter course section offerings for <strong><?= htmlspecialchars($semester_name, ENT_QUOTES, 'UTF-8') ?></strong>.
                </div>
            </div>
            <div class="d-flex gap-2">
                <a href="login.php" class="btn btn-primary btn-sm px-3">Log In to Register</a>
                <a href="index.html" class="btn btn-outline-secondary btn-sm">&larr; Home</a>
            </div>
        </div>

        <!-- Master Filter Card -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white py-3">
                <h2 class="h5 mb-0 fw-bold">Search &amp; Filter Course Sections</h2>
            </div>
            <div class="card-body bg-white">
                <form method="GET" action="master_schedule.php">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label for="filter-semester" class="form-label small fw-bold">Academic Semester</label>
                            <select name="semester" id="filter-semester" class="form-select form-select-sm" onchange="this.form.submit()">
                                <?php foreach ($semesters as $s): ?>
                                    <option value="<?= (int)$s['Semester_ID'] ?>" <?= ($selected_sem_id === (int)$s['Semester_ID']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($s['Semester_Name'] . ' ' . $s['Semester_Year'], ENT_QUOTES, 'UTF-8') ?>
                                        <?= ((int)$s['Semester_ID'] === $activeTerms['current_id']) ? ' (Current)' : (((int)$s['Semester_ID'] === $activeTerms['upcoming_id']) ? ' (Upcoming)' : '') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="filter-dept" class="form-label small fw-bold">Academic Department</label>
                            <select name="dept" id="filter-dept" class="form-select form-select-sm">
                                <option value="">All Departments</option>
                                <?php foreach ($departments as $d): ?>
                                    <option value="<?= (int)$d['Department_ID'] ?>" <?= ($filterDept === (int)$d['Department_ID']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($d['Department_Name'], ENT_QUOTES, 'UTF-8') ?>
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
                        <div class="col-md-2">
                            <label for="filter-search" class="form-label small fw-bold">Course ID / Keyword</label>
                            <input type="text" name="search" id="filter-search" class="form-control form-control-sm"
                                placeholder="e.g. CS101, Calculus" value="<?= htmlspecialchars($filterSearch, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-md-2">
                            <label for="filter-crn" class="form-label small fw-bold">CRN</label>
                            <input type="number" name="crn" id="filter-crn" class="form-control form-control-sm"
                                placeholder="e.g. 262100" value="<?= $filterCrn ? (int)$filterCrn : '' ?>">
                        </div>

                        <div class="col-md-2">
                            <label for="filter-section" class="form-label small fw-bold">Section #</label>
                            <input type="number" name="section" id="filter-section" class="form-control form-control-sm"
                                placeholder="e.g. 1" value="<?= ($filterSection !== null) ? (int)$filterSection : '' ?>">
                        </div>
                        <div class="col-md-3">
                            <label for="filter-time-slot" class="form-label small fw-bold">Day / Period Time Slot</label>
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
                            <label for="filter-instructor" class="form-label small fw-bold">Faculty / Instructor</label>
                            <input type="text" name="instructor" id="filter-instructor" class="form-control form-control-sm"
                                placeholder="e.g. Turing, Knuth" value="<?= htmlspecialchars($filterInstructor, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-md-2">
                            <label for="filter-room" class="form-label small fw-bold">Building / Room</label>
                            <input type="text" name="room" id="filter-room" class="form-control form-control-sm"
                                placeholder="e.g. Academic, 101" value="<?= htmlspecialchars($filterRoom, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-md-2">
                            <label for="filter-credits" class="form-label small fw-bold">Credits</label>
                            <select name="credits" id="filter-credits" class="form-select form-select-sm">
                                <option value="" <?= $filterCredits === '' ? 'selected' : '' ?>>All Credits</option>
                                <option value="1" <?= $filterCredits === 1 ? 'selected' : '' ?>>1 Credit</option>
                                <option value="2" <?= $filterCredits === 2 ? 'selected' : '' ?>>2 Credits</option>
                                <option value="3" <?= $filterCredits === 3 ? 'selected' : '' ?>>3 Credits</option>
                                <option value="4" <?= $filterCredits === 4 ? 'selected' : '' ?>>4 Credits</option>
                                <option value="5" <?= $filterCredits === 5 ? 'selected' : '' ?>>5 Credits</option>
                                <option value="6" <?= $filterCredits === 6 ? 'selected' : '' ?>>6 Credits</option>
                            </select>
                        </div>

                        <div class="col-12 d-flex flex-wrap justify-content-between align-items-center pt-2 border-top">
                            <div>
                                <?php if (!$is_past_sem): ?>
                                    <div class="d-flex align-items-center gap-2">
                                        <label for="filter-min-open-seats" class="form-label small fw-bold mb-0 text-nowrap">Min Open Seats</label>
                                        <input type="number" name="min_open_seats" id="filter-min-open-seats" min="0" class="form-control form-control-sm" style="max-width: 110px;" placeholder="Any" value="<?= htmlspecialchars((string)$filterMinOpenSeats, ENT_QUOTES, 'UTF-8') ?>">
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary btn-sm px-4">
                                    Search Master Schedule
                                </button>
                                <?php if ($hasActiveFilters): ?>
                                    <a href="master_schedule.php?semester=<?= (int)$selected_sem_id ?>" class="btn btn-outline-secondary btn-sm">
                                        Reset Filters
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Search Results Table Card -->
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="h5 mb-0 fw-bold">
                    Schedule Offerings for <?= htmlspecialchars($semester_name, ENT_QUOTES, 'UTF-8') ?>
                </h2>
                <span class="badge bg-primary fs-6">
                    <?= $totalResults ?> Section<?= $totalResults === 1 ? '' : 's' ?> Found
                </span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($sections)): ?>
                    <div class="p-5 text-center text-muted">
                        <h3 class="h5 fw-bold mb-2">No Course Sections Found</h3>
                        <p class="mb-3">No course sections match your filter criteria in <?= htmlspecialchars($semester_name, ENT_QUOTES, 'UTF-8') ?>.</p>
                        <a href="master_schedule.php?semester=<?= (int)$selected_sem_id ?>" class="btn btn-outline-primary btn-sm">
                            Clear All Filters
                        </a>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover table-striped align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>CRN</th>
                                    <th>Course &amp; Level</th>
                                    <th>Sec</th>
                                    <th>Department</th>
                                    <th class="text-center">Cr</th>
                                    <th>Day &amp; Time</th>
                                    <th>Location</th>
                                    <th>Instructor</th>
                                    <th class="text-center">Seats</th>
                                    <th class="text-end">Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($sections as $sec):
                                    $availSeats = (int)$sec['Available_seats'];
                                    $prereqs    = $sec['prerequisites'] ?? [];
                                    $levelBadge = ($sec['Course_Type'] === 'Graduate') ? 'bg-info text-dark' : 'bg-secondary-subtle text-secondary';
                                ?>
                                    <tr>
                                        <td><strong><?= (int)$sec['CRN'] ?></strong></td>
                                        <td>
                                            <div class="fw-semibold">
                                                <?= htmlspecialchars($sec['Course_ID'], ENT_QUOTES, 'UTF-8') ?>
                                                <span class="badge <?= $levelBadge ?> small ms-1"><?= htmlspecialchars($sec['Course_Type'], ENT_QUOTES, 'UTF-8') ?></span>
                                            </div>
                                            <div class="small text-muted"><?= htmlspecialchars($sec['Course_Name'], ENT_QUOTES, 'UTF-8') ?></div>
                                        </td>
                                        <td><?= (int)$sec['Section_Number'] ?></td>
                                        <td class="small"><?= htmlspecialchars($sec['Department_Name'] ?? 'N/A', ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="text-center"><?= (int)$sec['Course_Credits'] ?></td>
                                        <td class="small"><?= formatSchedule($sec['Time_Slot_Day'], $sec['Start_Time'], $sec['End_Time']) ?></td>
                                        <td class="small"><?= htmlspecialchars(($sec['Building_Name'] ?? '') . ' ' . ($sec['Room_NO'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="small"><?= htmlspecialchars($sec['Instructor_Name'] ?? 'Staff', ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="text-center">
                                            <?php if ($is_past_sem): ?>
                                                <span class="badge bg-secondary">Past</span>
                                            <?php elseif ($availSeats > 0): ?>
                                                <span class="badge bg-success"><?= $availSeats ?> open</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger">Full</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <button type="button" class="btn btn-outline-primary btn-sm"
                                                data-bs-toggle="modal" data-bs-target="#pubCourseInfoModal"
                                                data-crn="<?= (int)$sec['CRN'] ?>"
                                                data-course-id="<?= htmlspecialchars($sec['Course_ID'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-course-name="<?= htmlspecialchars($sec['Course_Name'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-course-type="<?= htmlspecialchars($sec['Course_Type'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-course-credits="<?= (int)$sec['Course_Credits'] ?>"
                                                data-course-desc="<?= htmlspecialchars($sec['Course_Description'] ?: 'No course description available.', ENT_QUOTES, 'UTF-8') ?>"
                                                data-prereqs="<?= htmlspecialchars(json_encode($prereqs), ENT_QUOTES, 'UTF-8') ?>">
                                                Info
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Reusable Public Course Info Modal -->
        <div class="modal fade" id="pubCourseInfoModal" tabindex="-1" aria-labelledby="pubCourseInfoModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h3 class="modal-title h5 fw-bold" id="pubCourseInfoModalLabel">Course Details</h3>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3 d-flex flex-wrap gap-2">
                            <span class="badge bg-dark" id="pubModalCrn"></span>
                            <span class="badge bg-secondary-subtle text-secondary" id="pubModalLevel"></span>
                            <span class="badge bg-primary" id="pubModalCredits"></span>
                        </div>
                        <h4 class="h6 fw-bold">Course Description</h4>
                        <p class="small text-secondary mb-3" id="pubModalDesc" style="white-space: pre-line;"></p>
                        <h4 class="h6 fw-bold">Prerequisites</h4>
                        <div id="pubModalPrereqs"></div>
                    </div>
                    <div class="modal-footer">
                        <a href="login.php" class="btn btn-primary btn-sm">Log In to Register</a>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <footer class="bg-white border-top py-3 mt-auto">
        <div class="container text-center text-muted small">
            &copy; <?= date('Y') ?> Lucid University. All rights reserved.
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        const infoModal = document.getElementById('pubCourseInfoModal');
        if (!infoModal) return;

        infoModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            if (!btn) return;

            const crn = btn.getAttribute('data-crn') || '';
            const courseId = btn.getAttribute('data-course-id') || '';
            const courseName = btn.getAttribute('data-course-name') || '';
            const courseType = btn.getAttribute('data-course-type') || '';
            const credits = btn.getAttribute('data-course-credits') || '0';
            const desc = btn.getAttribute('data-course-desc') || 'No course description available.';

            let prereqs = [];
            try {
                prereqs = JSON.parse(btn.getAttribute('data-prereqs') || '[]');
            } catch (e) {
                prereqs = [];
            }

            document.getElementById('pubCourseInfoModalLabel').textContent = courseId + ' \u2014 ' + courseName;
            document.getElementById('pubModalCrn').textContent = 'CRN ' + crn;

            const levelEl = document.getElementById('pubModalLevel');
            levelEl.textContent = courseType;
            levelEl.className = 'badge ' + (courseType === 'Graduate' ? 'bg-info text-dark' : 'bg-secondary-subtle text-secondary');

            document.getElementById('pubModalCredits').textContent = credits + ' Credits';
            document.getElementById('pubModalDesc').textContent = desc;

            const prereqContainer = document.getElementById('pubModalPrereqs');
            prereqContainer.replaceChildren();

            if (Array.isArray(prereqs) && prereqs.length > 0) {
                const ul = document.createElement('ul');
                ul.className = 'small mb-0';
                prereqs.forEach(function (pr) {
                    const li = document.createElement('li');
                    const strong = document.createElement('strong');
                    strong.textContent = pr.Course_ID || '';
                    li.appendChild(strong);
                    if (pr.Course_Name) {
                        li.appendChild(document.createTextNode(' \u2014 ' + pr.Course_Name));
                    }
                    ul.appendChild(li);
                });
                prereqContainer.appendChild(ul);
            } else {
                const p = document.createElement('p');
                p.className = 'small text-muted mb-0';
                p.textContent = 'None required.';
                prereqContainer.appendChild(p);
            }
        });
    });
    </script>
</body>
</html>
