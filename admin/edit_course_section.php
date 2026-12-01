<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Edit Course Section
 *
 * Allows Level 2+ administrators to update section assignments (Faculty, Room,
 * Time Slot, Seats) subject to semester lifecycle rules:
 * - Past / Cancelled Sections: Readonly, no edits allowed.
 * - Current Semester: Instructor only.
 * - Future Semesters: Instructor, Room, Time Slot, and Seat Capacity (cancellations are handled via Low-Enrollment Cancellations).
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/auth_helpers.php';
require_once __DIR__ . '/../includes/ui_helpers.php';
require_once __DIR__ . '/../includes/faculty_helpers.php';
require_once __DIR__ . '/../includes/schedule_helpers.php';

$admin_id = (int)$userID;
$secLevel = (int)($_SESSION["Security_Level"] ?? 1);

$successMessage = $_SESSION["success_message"] ?? "";
$errorMessage   = $_SESSION["error_message"] ?? "";
unset($_SESSION["success_message"], $_SESSION["error_message"]);

$crn = isset($_GET['crn']) ? filter_var($_GET['crn'], FILTER_VALIDATE_INT) : null;
if (!$crn) {
    $_SESSION['error_message'] = "Invalid Section CRN specified.";
    header("Location: master_schedule.php");
    exit;
}

// 1. Fetch Section Details
$stmt = $conn->prepare("
    SELECT cs.CRN, cs.Course_ID, cs.Section_Number, cs.Semester_ID, cs.Faculty_ID,
           cs.Room_ID, cs.Time_Slot_ID, cs.Available_seats, cs.Status,
           c.Course_Name, c.Course_Credits, c.Course_Type, c.Department_ID,
           d.Department_Name,
           s.Semester_Name, s.Semester_Year, s.Start_Date, s.End_Date,
           ts.Time_Slot_Day, p.Start_Time, p.End_Time,
           b.Building_Name, r.Room_NO,
           COALESCE(CONCAT(u_fac.User_FName, ' ', u_fac.User_LName), 'Staff') AS Instructor_Name,
           (SELECT COUNT(*) FROM ENROLLMENT WHERE CRN = cs.CRN) AS Enrolled_Count
    FROM COURSE_SECTIONS cs
    JOIN COURSES c ON cs.Course_ID = c.Course_ID
    JOIN DEPARTMENT d ON c.Department_ID = d.Department_ID
    JOIN SEMESTER s ON cs.Semester_ID = s.Semester_ID
    JOIN TIME_SLOT ts ON cs.Time_Slot_ID = ts.Time_Slot_ID
    JOIN PERIOD p ON ts.Period_ID = p.Period_ID
    JOIN ROOM r ON cs.Room_ID = r.Room_ID
    JOIN BUILDING b ON r.Building_ID = b.Building_ID
    LEFT JOIN FACULTY f ON cs.Faculty_ID = f.Faculty_ID
    LEFT JOIN `USER` u_fac ON f.Faculty_ID = u_fac.User_ID
    WHERE cs.CRN = ?
");
$stmt->bind_param("i", $crn);
$stmt->execute();
$sec = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$sec) {
    $_SESSION['error_message'] = "Course Section CRN {$crn} not found.";
    header("Location: master_schedule.php");
    exit;
}

$activeTerms  = getActiveSemesters($conn, true);
$currentSemId = $activeTerms['current_id'];
$semId        = (int)$sec['Semester_ID'];
$isPast       = isPastSemester($sec) || (($sec['Status'] ?? '') === 'Past');
$isCancelled  = (($sec['Status'] ?? 'Active') === 'Cancelled');
$isCurrent    = (!$isPast && !$isCancelled && classifySemester($sec, $currentSemId) === 'Current');
$isFuture     = (!$isPast && !$isCancelled && !$isCurrent);
$isEditable   = (!$isPast && !$isCancelled && $secLevel >= 2);
$enrolledCount      = (int)$sec['Enrolled_Count'];
$currentCapacity    = $enrolledCount + (int)$sec['Available_seats'];
$minAllowedCapacity = max(5, $enrolledCount);
$defaultSeatCap     = max($minAllowedCapacity, min(10, $currentCapacity));

// Fetch Eligible Faculty & Rooms for current assignment
$eligibleFaculty = getEligibleProfessorsForSection(
    $conn,
    $semId,
    (int)$sec['Department_ID'],
    (int)$sec['Time_Slot_ID'],
    $crn,
    (int)$sec['Faculty_ID']
);

$eligibleRooms = [];
if ($isFuture) {
    $eligibleRooms = getEligibleRoomsForSection(
        $conn,
        $semId,
        (int)$sec['Time_Slot_ID'],
        $enrolledCount,
        $crn,
        (string)$sec['Room_ID']
    );
}

// Fetch All University Time Slots & True-Overlap Conflict Map for Future editing
$timeSlots = getAllTimeSlots($conn);
$timeSlotConflicts = getTimeSlotConflictMap($conn);

$otherSemSections = [];
if ($isFuture) {
    $otherStmt = $conn->prepare("
        SELECT CRN, Faculty_ID, Room_ID, Time_Slot_ID
        FROM COURSE_SECTIONS
        WHERE Semester_ID = ? AND CRN <> ? AND COALESCE(Status, 'Active') <> 'Cancelled'
    ");
    $otherStmt->bind_param("ii", $semId, $crn);
    $otherStmt->execute();
    $otherSemSections = $otherStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $otherStmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Section CRN <?= $crn ?> | Lucid University Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">

    <?= renderAdminNavbar($conn, $admin_id, 'master_schedule.php') ?>

    <div class="container mb-5" style="max-width: 900px;">

        <!-- Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
            <div>
                <h2 class="fw-bold mb-1">Edit Course Section</h2>
                <div class="text-secondary small">
                    CRN: <strong><?= $crn ?></strong> &bull;
                    <?= htmlspecialchars($sec['Course_ID'] . ' - ' . $sec['Course_Name'], ENT_QUOTES, 'UTF-8') ?>
                    (Sec <?= htmlspecialchars((string)$sec['Section_Number'], ENT_QUOTES, 'UTF-8') ?>)
                </div>
            </div>
            <div>
                <a href="master_schedule.php?semester=<?= $semId ?>&crn=<?= $crn ?>" class="btn btn-outline-secondary btn-sm">
                    &larr; Back to Master Schedule
                </a>
            </div>
        </div>

        <!-- Flash Alerts -->
        <?php if ($successMessage): ?>
            <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
                <?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if ($errorMessage): ?>
            <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
                <?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if ($secLevel < 2): ?>
            <div class="alert alert-warning shadow-sm">
                <strong>Read-Only Access:</strong> Your account is Security Level 1 (Read-Only). You do not have permission to modify course sections.
            </div>
        <?php endif; ?>

        <?php if ($isCancelled): ?>
            <div class="alert alert-danger shadow-sm">
                <strong>Cancelled Section:</strong> This course section was cancelled and is read-only.
            </div>
        <?php elseif ($isPast): ?>
            <div class="alert alert-secondary shadow-sm">
                <strong>Historical Section:</strong> This section belongs to a concluded term (<?= htmlspecialchars($sec['Semester_Name'] . ' ' . $sec['Semester_Year'], ENT_QUOTES, 'UTF-8') ?>) and cannot be edited.
            </div>
        <?php elseif ($isCurrent): ?>
            <div class="alert alert-info shadow-sm">
                <strong>Active Term Lifecycle:</strong> <?= htmlspecialchars($sec['Semester_Name'] . ' ' . $sec['Semester_Year'], ENT_QUOTES, 'UTF-8') ?> is currently in session. Room, time slot, and seat capacity are locked; only Instructor re-assignment is permitted.
            </div>
        <?php elseif ($isFuture): ?>
            <div class="alert alert-primary shadow-sm">
                <strong>Upcoming Term:</strong> <?= htmlspecialchars($sec['Semester_Name'] . ' ' . $sec['Semester_Year'], ENT_QUOTES, 'UTF-8') ?> has not started. Editing of Instructor, Room, Time Slot, and Seat Capacity is permitted. Section cancellations are handled exclusively via <a href="cancel_sections.php" class="alert-link">Low-Enrollment Cancellations</a>.
            </div>
        <?php endif; ?>

        <!-- Edit Form Card -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white py-3">
                <h5 class="mb-0 fw-bold">Section Configuration &amp; Assignments</h5>
            </div>
            <div class="card-body p-4">
                <form method="POST" action="edit_course_section_process.php" id="editSectionForm">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(getCsrfToken('admin_edit_section_csrf'), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="crn" value="<?= $crn ?>">
                    <input type="hidden" name="semester_id" value="<?= $semId ?>">

                    <!-- Readonly Section Summary Info -->
                    <div class="row g-3 mb-4 p-3 bg-light rounded border">
                        <div class="col-md-3">
                            <label class="form-label small text-muted text-uppercase fw-semibold mb-0">CRN</label>
                            <div class="fw-bold fs-5 text-dark"><?= $crn ?></div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small text-muted text-uppercase fw-semibold mb-0">Term</label>
                            <div class="fw-semibold text-dark"><?= htmlspecialchars($sec['Semester_Name'] . ' ' . $sec['Semester_Year'], ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small text-muted text-uppercase fw-semibold mb-0">Course</label>
                            <div class="fw-semibold text-dark"><?= htmlspecialchars($sec['Course_ID'], ENT_QUOTES, 'UTF-8') ?> (<?= (int)$sec['Course_Credits'] ?> Cr)</div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small text-muted text-uppercase fw-semibold mb-0">Enrolled Students</label>
                            <div class="fw-bold text-success fs-5"><?= $enrolledCount ?> Enrolled</div>
                        </div>
                    </div>

                    <div class="row g-3">
                        <!-- 1. Assigned Instructor -->
                        <div class="col-md-6">
                            <label for="faculty_id" class="form-label fw-bold small text-muted">
                                Assigned Instructor <span class="text-danger">*</span>
                            </label>
                            <?php if (!$isEditable): ?>
                                <input type="text" class="form-control" value="<?= htmlspecialchars($sec['Instructor_Name'], ENT_QUOTES, 'UTF-8') ?>" disabled>
                            <?php else: ?>
                                <select name="faculty_id" id="faculty_id" class="form-select" required>
                                    <?php foreach ($eligibleFaculty as $fac): 
                                        $fId = (int)$fac['Faculty_ID'];
                                        $selected = ($fId === (int)$sec['Faculty_ID']) ? 'selected' : '';
                                        $label = $fac['full_name'] . ' (' . $fac['Faculty_Type'] . ' - Load: ' . $fac['current_load'] . '/' . $fac['max_load'] . ')' . (!empty($fac['is_current']) ? ' [Current]' : '');
                                    ?>
                                        <option value="<?= $fId ?>" <?= $selected ?>>
                                            <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text small">Only instructors from <?= htmlspecialchars($sec['Department_Name'], ENT_QUOTES, 'UTF-8') ?> with open load capacity are listed.</div>
                            <?php endif; ?>
                        </div>

                        <!-- 2. Assigned Room -->
                        <div class="col-md-6">
                            <label for="room_id" class="form-label fw-bold small text-muted">
                                Assigned Room <span class="text-danger">*</span>
                            </label>
                            <?php if (!$isFuture || !$isEditable): ?>
                                <input type="text" class="form-control" value="<?= htmlspecialchars($sec['Building_Name'] . ' ' . $sec['Room_NO'], ENT_QUOTES, 'UTF-8') ?>" disabled>
                                <div class="form-text small text-muted">Locked for active, cancelled, or past sections.</div>
                            <?php else: ?>
                                <select name="room_id" id="room_id" class="form-select" required>
                                    <?php foreach ($eligibleRooms as $rm): 
                                        $rId = $rm['Room_ID'];
                                        $selected = (strcasecmp($rId, (string)$sec['Room_ID']) === 0) ? 'selected' : '';
                                        $label = $rm['Building_Name'] . ' Room ' . $rm['Room_NO'] . ' (' . $rm['Room_Type'] . ' - Cap: ' . $rm['Room_Capacity'] . ')';
                                    ?>
                                        <option value="<?= htmlspecialchars($rId, ENT_QUOTES, 'UTF-8') ?>"
                                                data-capacity="<?= (int)$rm['Room_Capacity'] ?>"
                                                <?= $selected ?>>
                                            <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div id="editRoomCapNote" class="form-text small">Only conflict-free rooms with capacity &gt;= <?= $enrolledCount ?> are listed.</div>
                            <?php endif; ?>
                        </div>

                        <!-- 3. Time Slot -->
                        <div class="col-md-6">
                            <label for="time_slot_id" class="form-label fw-bold small text-muted">
                                Scheduled Time Slot <span class="text-danger">*</span>
                            </label>
                            <?php if (!$isFuture || !$isEditable): ?>
                                <input type="text" class="form-control" value="<?= htmlspecialchars(formatSchedule($sec['Time_Slot_Day'], $sec['Start_Time'], $sec['End_Time']), ENT_QUOTES, 'UTF-8') ?>" disabled>
                                <div class="form-text small text-muted">Locked for active, cancelled, or past sections.</div>
                            <?php else: ?>
                                <select name="time_slot_id" id="time_slot_id" class="form-select" required>
                                    <?php foreach ($timeSlots as $ts): 
                                        $tsId = (int)$ts['Time_Slot_ID'];
                                        $selected = ($tsId === (int)$sec['Time_Slot_ID']) ? 'selected' : '';
                                        $tsLabel = formatTimeSlotOptionLabel($ts);
                                    ?>
                                        <option value="<?= $tsId ?>" <?= $selected ?>>
                                            <?= htmlspecialchars($tsLabel, ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div id="editSlotConflictNote" class="form-text small">All university time slots are selectable; overlapping slots with current instructor/room are checked live.</div>
                            <?php endif; ?>
                        </div>

                        <!-- 4. Seat Capacity -->
                        <div class="col-md-3">
                            <?php if (!$isFuture || !$isEditable): ?>
                                <label class="form-label fw-bold small text-muted">
                                    Available Seats <span class="text-danger">*</span>
                                </label>
                                <input type="number" class="form-control" value="<?= (int)$sec['Available_seats'] ?>" disabled>
                                <div class="form-text small text-muted">Locked for active, cancelled, or past sections.</div>
                            <?php else: ?>
                                <label for="seat_capacity" class="form-label fw-bold small text-muted">
                                    Total Seat Capacity <span class="text-danger">*</span>
                                </label>
                                <input type="number" name="seat_capacity" id="seat_capacity" class="form-control"
                                       value="<?= (int)$defaultSeatCap ?>" min="<?= (int)$minAllowedCapacity ?>" max="10" required>
                                <div class="form-text small" id="seatCapacityHelp">
                                    Currently Enrolled: <?= (int)$enrolledCount ?> | Resulting Open Seats: <strong id="resultingOpenSeats"><?= max(0, (int)$defaultSeatCap - (int)$enrolledCount) ?></strong>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- 5. Status (Read-Only) -->
                        <div class="col-md-3">
                            <label class="form-label fw-bold small text-muted">
                                Section Status
                            </label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($sec['Status'] ?? 'Active', ENT_QUOTES, 'UTF-8') ?>" disabled>
                            <div class="form-text small text-muted">Read-only.</div>
                        </div>
                    </div>

                    <?php if ($isEditable): ?>
                        <hr class="my-4">
                        <div class="d-flex justify-content-between align-items-center">
                            <a href="master_schedule.php?semester=<?= $semId ?>&crn=<?= $crn ?>" class="btn btn-outline-secondary">
                                Cancel
                            </a>
                            <button type="submit" class="btn btn-primary px-4 fw-semibold">
                                Save Section Changes
                            </button>
                        </div>
                    <?php endif; ?>
                </form>
            </div>
        </div>

    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <?php if ($isFuture && $secLevel >= 2): ?>
    <script>
    const timeSlotConflicts = <?= json_encode($timeSlotConflicts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const otherSemSections  = <?= json_encode($otherSemSections, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    document.addEventListener('DOMContentLoaded', function () {
        const facSelect   = document.getElementById('faculty_id');
        const roomSelect  = document.getElementById('room_id');
        const slotSelect  = document.getElementById('time_slot_id');
        const capInput    = document.getElementById('seat_capacity');
        const openSeatsEl = document.getElementById('resultingOpenSeats');
        const noteEl      = document.getElementById('editSlotConflictNote');
        const roomCapNote = document.getElementById('editRoomCapNote');
        const enrolledCnt = <?= (int)$enrolledCount ?>;

        function checkOverlapWarning() {
            if (!facSelect || !roomSelect || !slotSelect || !noteEl) return;
            const fid = parseInt(facSelect.value, 10);
            const rid = roomSelect.value;
            const sid = parseInt(slotSelect.value, 10);
            const confList = timeSlotConflicts[sid] || [sid];

            const facClash = otherSemSections.some(s => parseInt(s.Faculty_ID, 10) === fid && confList.includes(parseInt(s.Time_Slot_ID, 10)));
            const roomClash = otherSemSections.some(s => String(s.Room_ID).toLowerCase() === String(rid).toLowerCase() && confList.includes(parseInt(s.Time_Slot_ID, 10)));

            if (facClash || roomClash) {
                const who = [facClash ? 'instructor' : null, roomClash ? 'room' : null].filter(Boolean).join(' and ');
                noteEl.className = 'form-text small text-danger fw-semibold';
                noteEl.textContent = 'Warning: Selected time slot overlaps an existing booking for this ' + who + '. Choose another slot, instructor, or room.';
            } else {
                noteEl.className = 'form-text small text-success';
                noteEl.textContent = 'No time-slot overlap detected for selected instructor and room.';
            }
        }

        function checkSeatAndRoomCapacity() {
            if (!capInput) return;
            const capVal = parseInt(capInput.value, 10);
            if (openSeatsEl) {
                openSeatsEl.textContent = Number.isNaN(capVal) ? '0' : String(Math.max(0, capVal - enrolledCnt));
            }
            if (roomSelect) {
                const selOpt = roomSelect.selectedOptions[0];
                const roomCap = selOpt ? parseInt(selOpt.getAttribute('data-capacity') || '0', 10) : 0;
                const reqCap = Number.isNaN(capVal) ? enrolledCnt : Math.max(capVal, enrolledCnt);
                if (selOpt && roomCap < reqCap) {
                    const msg = 'Selected room capacity (' + roomCap + ') is smaller than configured seat capacity (' + reqCap + ').';
                    roomSelect.setCustomValidity(msg);
                    if (roomCapNote) {
                        roomCapNote.className = 'form-text small text-danger fw-semibold';
                        roomCapNote.textContent = msg;
                    }
                } else {
                    roomSelect.setCustomValidity('');
                    if (roomCapNote) {
                        roomCapNote.className = 'form-text small';
                        roomCapNote.textContent = 'Only conflict-free rooms with capacity >= ' + enrolledCnt + ' are listed.';
                    }
                }
            }
        }

        [facSelect, roomSelect, slotSelect].forEach(el => {
            if (el) el.addEventListener('change', checkOverlapWarning);
        });
        if (capInput) {
            capInput.addEventListener('input', checkSeatAndRoomCapacity);
            capInput.addEventListener('change', checkSeatAndRoomCapacity);
        }
        if (roomSelect) {
            roomSelect.addEventListener('change', checkSeatAndRoomCapacity);
        }
        checkOverlapWarning();
        checkSeatAndRoomCapacity();
    });
    </script>
    <?php endif; ?>
</body>
</html>
