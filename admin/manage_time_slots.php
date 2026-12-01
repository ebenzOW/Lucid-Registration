<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Time Slots & Class Periods Manager
 *
 * Manages reference DAY viewing, overlapping PERIOD creation/editing/deletion,
 * and canonical TIME_SLOT + TIME_SLOT_DAY management with in-use safety locks.
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/ui_helpers.php';
require_once __DIR__ . '/../includes/schedule_helpers.php';

$admin_id  = (int)$userID;
$secLevel  = (int)($_SESSION['Security_Level'] ?? 1);
$canWrite  = ($secLevel >= 2);
$csrfToken = getCsrfToken('admin_timeslots_csrf');

$successMessage = $_SESSION['success_message'] ?? null;
$errorMessage   = $_SESSION['error_message'] ?? null;
unset($_SESSION['success_message'], $_SESSION['error_message']);

$days      = getAllDays($conn);
$periods   = getAllPeriodsWithUsage($conn);
$timeSlots = getAllTimeSlotsWithUsage($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Time Slots &amp; Periods | Lucid University Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">

    <?= renderAdminNavbar($conn, $admin_id, 'manage_time_slots.php') ?>

    <div class="container-fluid px-lg-5 mb-5">

        <!-- Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
            <div>
                <h2 class="fw-bold mb-1">Manage Time Slots &amp; Class Periods</h2>
                <div class="text-secondary small">
                    Inspect university days, define overlapping or standard class periods, and manage reusable bell time slots.
                </div>
            </div>
            <div class="d-flex gap-2">
                <?php if ($canWrite): ?>
                    <a href="create_course_section.php" class="btn btn-outline-success btn-sm">+ Create Course Section</a>
                <?php endif; ?>
                <a href="admin_dashboard.php" class="btn btn-outline-secondary btn-sm">&larr; Back to Dashboard</a>
            </div>
        </div>

        <?php if (!$canWrite): ?>
            <div class="alert alert-warning shadow-sm mb-4">
                <strong>Read-Only Access (Security Level 1):</strong> Creating, editing, or deleting class periods and time slots requires Security Level 2 or higher.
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
                <strong>Validation Error:</strong> <?= escapeHtml($errorMessage) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Section 1: University Days (Read-Only Reference) -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h5 class="mb-0 fw-bold">1. University Days</h5>
                <span class="badge bg-secondary">Fixed System Reference Records (Read-Only)</span>
            </div>
            <div class="card-body p-3">
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($days as $d): ?>
                        <div class="border rounded px-3 py-2 bg-light small">
                            <span class="text-muted">Day #<?= (int)$d['Day_ID'] ?>:</span>
                            <strong class="ms-1"><?= escapeHtml($d['Weekday']) ?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Section 2: Class Periods -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h5 class="mb-0 fw-bold">2. Class Periods (<span class="text-primary"><?= count($periods) ?></span>)</h5>
                    <div class="small text-muted">Overlapping clock ranges are allowed (e.g., 3-hour blocks alongside standard blocks). Exact duplicates and edits to in-use periods are blocked.</div>
                </div>
            </div>
            <div class="card-body p-4 border-bottom bg-light">
                <form method="POST" action="manage_time_slots_process.php" class="row g-3 align-items-end">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                    <input type="hidden" name="action" value="create_period">
                    <div class="col-sm-4 col-md-3">
                        <label for="createStartTime" class="form-label small fw-bold">Start Time</label>
                        <input type="time" name="start_time" id="createStartTime" class="form-control form-control-sm" required <?= !$canWrite ? 'disabled' : '' ?>>
                    </div>
                    <div class="col-sm-4 col-md-3">
                        <label for="createEndTime" class="form-label small fw-bold">End Time</label>
                        <input type="time" name="end_time" id="createEndTime" class="form-control form-control-sm" required <?= !$canWrite ? 'disabled' : '' ?>>
                    </div>
                    <div class="col-sm-4 col-md-3">
                        <button type="submit" class="btn btn-primary btn-sm fw-semibold" <?= !$canWrite ? 'disabled' : '' ?>>
                            + Create Class Period
                        </button>
                    </div>
                </form>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-striped mb-0 align-middle small">
                        <thead class="table-light">
                            <tr>
                                <th>Period ID</th>
                                <th>Start Time</th>
                                <th>End Time</th>
                                <th>Duration</th>
                                <th class="text-center">Time Slots</th>
                                <th class="text-center">Course Sections</th>
                                <th class="text-center">Status</th>
                                <th class="text-end pe-3">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($periods as $p):
                                $pId = (int)$p['Period_ID'];
                                $slotCnt = (int)$p['slot_count'];
                                $secCnt  = (int)$p['section_count'];
                                $canEditPeriod   = ($canWrite && $secCnt === 0);
                                $canDeletePeriod = ($canWrite && $secCnt === 0 && $slotCnt === 0);
                                $startInputVal = substr((string)$p['Start_Time'], 0, 5);
                                $endInputVal   = substr((string)$p['End_Time'], 0, 5);
                            ?>
                                <tr>
                                    <td><strong>#<?= $pId ?></strong></td>
                                    <td><?= escapeHtml(date('g:i A', strtotime((string)$p['Start_Time']))) ?></td>
                                    <td><?= escapeHtml(date('g:i A', strtotime((string)$p['End_Time']))) ?></td>
                                    <td><?= (int)$p['duration_minutes'] ?> min</td>
                                    <td class="text-center"><span class="badge bg-light text-dark border"><?= $slotCnt ?></span></td>
                                    <td class="text-center"><span class="badge bg-light text-dark border"><?= $secCnt ?></span></td>
                                    <td class="text-center">
                                        <?php if ($secCnt > 0): ?>
                                            <span class="badge bg-secondary">In Use (Locked)</span>
                                        <?php elseif ($slotCnt > 0): ?>
                                            <span class="badge bg-info text-dark">Linked to Slots (Edit Only)</span>
                                        <?php else: ?>
                                            <span class="badge bg-success">Unused</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end pe-3 text-nowrap">
                                        <button type="button"
                                                class="btn btn-outline-warning btn-sm py-0 px-2"
                                                style="font-size: 0.78rem;"
                                                data-bs-toggle="modal"
                                                data-bs-target="#editPeriodModal"
                                                data-period-id="<?= $pId ?>"
                                                data-start-time="<?= escapeHtml($startInputVal) ?>"
                                                data-end-time="<?= escapeHtml($endInputVal) ?>"
                                                <?= !$canEditPeriod ? 'disabled title="Locked while referenced by course sections"' : '' ?>>
                                            Edit
                                        </button>
                                        <form method="POST" action="manage_time_slots_process.php" class="d-inline"
                                              onsubmit="return confirm('Delete unused Period #<?= $pId ?>?');">
                                            <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_period">
                                            <input type="hidden" name="period_id" value="<?= $pId ?>">
                                            <button type="submit"
                                                    class="btn btn-outline-danger btn-sm py-0 px-2 ms-1"
                                                    style="font-size: 0.78rem;"
                                                    <?= !$canDeletePeriod ? 'disabled title="Only periods with 0 time slots and 0 course sections can be deleted"' : '' ?>>
                                                Delete
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Section 3: Reusable Time Slots -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h5 class="mb-0 fw-bold">3. Reusable Time Slots (<span class="text-primary"><?= count($timeSlots) ?></span>)</h5>
                    <div class="small text-muted">
                        Referenced time slots are locked to protect active and historical schedules—admins can create a new time slot whenever a new pattern is needed.
                    </div>
                </div>
            </div>
            <div class="card-body p-4 border-bottom bg-light">
                <form method="POST" action="manage_time_slots_process.php" id="createSlotForm">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                    <input type="hidden" name="action" value="create_slot">
                    <div class="row g-3 align-items-end">
                        <div class="col-lg-5">
                            <label class="form-label small fw-bold d-block">Select University Days</label>
                            <div class="d-flex flex-wrap gap-3 bg-white border rounded p-2">
                                <?php foreach ($days as $d): ?>
                                    <div class="form-check m-0">
                                        <input class="form-check-input create-day-cb"
                                               type="checkbox"
                                               name="day_ids[]"
                                               value="<?= (int)$d['Day_ID'] ?>"
                                               data-weekday="<?= escapeHtml($d['Weekday']) ?>"
                                               id="createDay<?= (int)$d['Day_ID'] ?>"
                                               <?= !$canWrite ? 'disabled' : '' ?>>
                                        <label class="form-check-label small" for="createDay<?= (int)$d['Day_ID'] ?>">
                                            <?= escapeHtml($d['Weekday']) ?>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="col-lg-4">
                            <label for="createSlotPeriod" class="form-label small fw-bold">Class Period</label>
                            <select name="period_id" id="createSlotPeriod" class="form-select form-select-sm" required <?= !$canWrite ? 'disabled' : '' ?>>
                                <option value="">-- Select Class Period --</option>
                                <?php foreach ($periods as $p): ?>
                                    <option value="<?= (int)$p['Period_ID'] ?>">
                                        Period #<?= (int)$p['Period_ID'] ?>: <?= escapeHtml(date('g:i A', strtotime((string)$p['Start_Time'])) . ' – ' . date('g:i A', strtotime((string)$p['End_Time']))) ?> (<?= (int)$p['duration_minutes'] ?> min)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-lg-3 d-grid">
                            <button type="submit" class="btn btn-success btn-sm fw-semibold" <?= !$canWrite ? 'disabled' : '' ?>>
                                + Create Time Slot
                            </button>
                        </div>
                    </div>
                    <div class="small text-muted mt-2">
                        Generated <code>Time_Slot_Day</code> Preview:
                        <strong id="createDayLabelPreview" class="text-dark">Select day(s)...</strong>
                    </div>
                </form>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-striped mb-0 align-middle small">
                        <thead class="table-light">
                            <tr>
                                <th>Slot ID</th>
                                <th>Time_Slot_Day Label</th>
                                <th>Weekdays</th>
                                <th>Period Time Range</th>
                                <th class="text-center">Course Sections</th>
                                <th class="text-center">Status</th>
                                <th class="text-end pe-3">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($timeSlots as $ts):
                                $tsId = (int)$ts['Time_Slot_ID'];
                                $secCnt = (int)$ts['section_count'];
                                $canModifySlot = ($canWrite && $secCnt === 0);
                            ?>
                                <tr>
                                    <td><strong>#<?= $tsId ?></strong></td>
                                    <td><span class="badge text-bg-light border"><?= escapeHtml($ts['Time_Slot_Day']) ?></span></td>
                                    <td><?= escapeHtml($ts['weekdays_list'] ?: 'None') ?></td>
                                    <td>
                                        Period #<?= (int)$ts['Period_ID'] ?>:
                                        <strong><?= escapeHtml(date('g:i A', strtotime((string)$ts['Start_Time'])) . ' – ' . date('g:i A', strtotime((string)$ts['End_Time']))) ?></strong>
                                    </td>
                                    <td class="text-center"><span class="badge bg-light text-dark border"><?= $secCnt ?></span></td>
                                    <td class="text-center">
                                        <?php if ($secCnt > 0): ?>
                                            <span class="badge bg-secondary">In Use (Locked)</span>
                                        <?php else: ?>
                                            <span class="badge bg-success">Unused</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end pe-3 text-nowrap">
                                        <button type="button"
                                                class="btn btn-outline-warning btn-sm py-0 px-2"
                                                style="font-size: 0.78rem;"
                                                data-bs-toggle="modal"
                                                data-bs-target="#editSlotModal"
                                                data-slot-id="<?= $tsId ?>"
                                                data-period-id="<?= (int)$ts['Period_ID'] ?>"
                                                data-day-ids="<?= escapeHtml($ts['day_ids_csv'] ?? '') ?>"
                                                <?= !$canModifySlot ? 'disabled title="Locked while referenced by course sections"' : '' ?>>
                                            Edit
                                        </button>
                                        <form method="POST" action="manage_time_slots_process.php" class="d-inline"
                                              onsubmit="return confirm('Delete unused Time Slot #<?= $tsId ?> (<?= escapeHtml($ts['Time_Slot_Day']) ?>)?');">
                                            <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_slot">
                                            <input type="hidden" name="time_slot_id" value="<?= $tsId ?>">
                                            <button type="submit"
                                                    class="btn btn-outline-danger btn-sm py-0 px-2 ms-1"
                                                    style="font-size: 0.78rem;"
                                                    <?= !$canModifySlot ? 'disabled title="Only unused time slots (0 course sections) can be deleted"' : '' ?>>
                                                Delete
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Edit Period Modal -->
    <div class="modal fade" id="editPeriodModal" tabindex="-1" aria-labelledby="editPeriodModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="manage_time_slots_process.php">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_period">
                    <input type="hidden" name="period_id" id="editPeriodId" value="">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold" id="editPeriodModalLabel">Edit Unused Class Period</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-6">
                                <label for="editStartTime" class="form-label small fw-bold">Start Time</label>
                                <input type="time" name="start_time" id="editStartTime" class="form-control" required>
                            </div>
                            <div class="col-6">
                                <label for="editEndTime" class="form-label small fw-bold">End Time</label>
                                <input type="time" name="end_time" id="editEndTime" class="form-control" required>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm fw-semibold">Save Period</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Time Slot Modal -->
    <div class="modal fade" id="editSlotModal" tabindex="-1" aria-labelledby="editSlotModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="manage_time_slots_process.php">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_slot">
                    <input type="hidden" name="time_slot_id" id="editSlotId" value="">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold" id="editSlotModalLabel">Edit Unused Time Slot</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label small fw-bold d-block">Select Days</label>
                            <div class="d-flex flex-wrap gap-3 bg-light border rounded p-2">
                                <?php foreach ($days as $d): ?>
                                    <div class="form-check m-0">
                                        <input class="form-check-input edit-day-cb"
                                               type="checkbox"
                                               name="day_ids[]"
                                               value="<?= (int)$d['Day_ID'] ?>"
                                               data-weekday="<?= escapeHtml($d['Weekday']) ?>"
                                               id="editDay<?= (int)$d['Day_ID'] ?>">
                                        <label class="form-check-label small" for="editDay<?= (int)$d['Day_ID'] ?>">
                                            <?= escapeHtml($d['Weekday']) ?>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label for="editSlotPeriod" class="form-label small fw-bold">Class Period</label>
                            <select name="period_id" id="editSlotPeriod" class="form-select" required>
                                <?php foreach ($periods as $p): ?>
                                    <option value="<?= (int)$p['Period_ID'] ?>">
                                        Period #<?= (int)$p['Period_ID'] ?>: <?= escapeHtml(date('g:i A', strtotime((string)$p['Start_Time'])) . ' – ' . date('g:i A', strtotime((string)$p['End_Time']))) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="small text-muted">
                            Generated Label Preview: <strong id="editDayLabelPreview" class="text-dark"></strong>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm fw-semibold">Save Time Slot</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        const dayCodeMap = {
            'Monday': 'M',
            'Tuesday': 'T',
            'Wednesday': 'W',
            'Thursday': 'Th',
            'Friday': 'F',
            'Saturday': 'Sa',
            'Sunday': 'Su'
        };

        function computeCanonicalLabel(checkboxes) {
            const selected = [];
            checkboxes.forEach(cb => {
                if (cb.checked) {
                    const w = cb.getAttribute('data-weekday') || '';
                    if (w && !selected.includes(w)) selected.push(w);
                }
            });
            if (selected.length === 0) return 'Select day(s)...';
            if (selected.length === 1) return selected[0];
            const codes = selected.map(w => dayCodeMap[w] || w.slice(0, 2));
            let joined = codes.join('/');
            if (joined.length > 15) joined = codes.join('');
            return joined.slice(0, 15);
        }

        const createCbs = document.querySelectorAll('.create-day-cb');
        const createPrev = document.getElementById('createDayLabelPreview');
        createCbs.forEach(cb => cb.addEventListener('change', function () {
            if (createPrev) createPrev.textContent = computeCanonicalLabel(createCbs);
        }));

        const editCbs = document.querySelectorAll('.edit-day-cb');
        const editPrev = document.getElementById('editDayLabelPreview');
        editCbs.forEach(cb => cb.addEventListener('change', function () {
            if (editPrev) editPrev.textContent = computeCanonicalLabel(editCbs);
        }));

        const editPeriodModal = document.getElementById('editPeriodModal');
        if (editPeriodModal) {
            editPeriodModal.addEventListener('show.bs.modal', function (event) {
                const btn = event.relatedTarget;
                if (!btn) return;
                document.getElementById('editPeriodId').value = btn.getAttribute('data-period-id') || '';
                document.getElementById('editStartTime').value = btn.getAttribute('data-start-time') || '';
                document.getElementById('editEndTime').value = btn.getAttribute('data-end-time') || '';
            });
        }

        const editSlotModal = document.getElementById('editSlotModal');
        if (editSlotModal) {
            editSlotModal.addEventListener('show.bs.modal', function (event) {
                const btn = event.relatedTarget;
                if (!btn) return;
                const slotId = btn.getAttribute('data-slot-id') || '';
                const periodId = btn.getAttribute('data-period-id') || '';
                const dayCsv = (btn.getAttribute('data-day-ids') || '').split(',').filter(Boolean);

                document.getElementById('editSlotId').value = slotId;
                document.getElementById('editSlotPeriod').value = periodId;
                editCbs.forEach(cb => {
                    cb.checked = dayCsv.includes(cb.value);
                });
                if (editPrev) editPrev.textContent = computeCanonicalLabel(editCbs);
            });
        }
    });
    </script>
</body>
</html>
