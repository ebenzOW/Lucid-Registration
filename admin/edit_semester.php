<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Edit / Create Semester and Academic Deadlines
 *
 * Implements semester configuration and calendar deadline updates.
 * Enforces SRS constraints:
 * 1. Read-only admins (Security Level 1) cannot mutate records.
 * 2. Past semester schedules cannot be altered.
 * 3. Start_Date must precede End_Date.
 * 4. Academic deadlines must adhere to logical chronological sequence.
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/ui_helpers.php';
require_once __DIR__ . '/../includes/schedule_helpers.php';

$admin_id = (int)$userID;

$successMessage = $_SESSION["success_message"] ?? "";
$errorMessage   = $_SESSION["error_message"] ?? "";
unset($_SESSION["success_message"], $_SESSION["error_message"]);

$semester_id = isset($_GET['id']) ? (int)$_GET['id'] : null;
$isNew = empty($semester_id);

$semester = null;
$infoRelation = null;

if (!$isNew) {
    // Fetch semester
    $stmt = $conn->prepare("SELECT * FROM SEMESTER WHERE Semester_ID = ?");
    $stmt->bind_param("i", $semester_id);
    $stmt->execute();
    $semester = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$semester) {
        $_SESSION['error_message'] = "Semester ID {$semester_id} was not found in the system.";
        header("Location: semesters.php");
        exit;
    }

    // Fetch information relation
    $stmt = $conn->prepare("SELECT * FROM INFORMATION_RELATION WHERE Semester_ID = ?");
    $stmt->bind_param("i", $semester_id);
    $stmt->execute();
    $infoRelation = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

$today = date('Y-m-d');
$isPast = false;
$isOngoing = false;

if ($semester) {
    $isPast = ($today > $semester['End_Date']);
    $isOngoing = ($today >= $semester['Start_Date'] && $today <= $semester['End_Date']);
}

$readOnlyMode = $isPast || ((int)($_SESSION['Security_Level'] ?? 1) < 2);

// Calculate suggested next semester ID if new
$defaultYear = (int)date('Y') + 1;
$suggestedID = $defaultYear * 100 + 1; // e.g. YYYY01

// Fetch other semesters & final-grading deadlines for dynamic JS bounds
$otherExcludeId = $isNew ? 0 : (int)$semester_id;
$otherStmt = $conn->prepare("
    SELECT s.Semester_ID, s.Semester_Name, s.Semester_Year, s.Start_Date, s.End_Date,
           ir.Date_Of_Final_Grades_Recording
    FROM SEMESTER s
    LEFT JOIN INFORMATION_RELATION ir ON s.Semester_ID = ir.Semester_ID
    WHERE s.Semester_ID <> ?
    ORDER BY s.Start_Date ASC
");
$otherStmt->bind_param("i", $otherExcludeId);
$otherStmt->execute();
$otherSemestersList = $otherStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$otherStmt->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $isNew ? 'Configure New Semester' : 'Edit Academic Term' ?> | Lucid University Admin</title>
    <!-- Minimal Clean Bootstrap 5.3 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">

    <?= renderAdminNavbar($conn, $admin_id, basename($_SERVER['PHP_SELF'])) ?>

    <div class="container mb-5" style="max-width: 900px;">

        <!-- Breadcrumb / Back button -->
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <a href="semesters.php" class="text-decoration-none text-secondary small">&larr; Back to Semesters List</a>
                <h2 class="fw-bold mb-1 mt-1">
                    <?= $isNew ? 'Add New Academic Semester' : 'Update Semester & Calendar Deadlines' ?>
                </h2>
                <div class="text-secondary small">
                    <?= $isNew ? 'Provision a new term and configure its academic calendar milestones.' : 'Adjust term duration and institutional deadlines.' ?>
                </div>
            </div>
            <div>
                <span class="badge bg-secondary border px-3 py-2">
                    Security Level: <?= htmlspecialchars((string)($_SESSION["Security_Level"] ?? '1')) ?>
                </span>
            </div>
        </div>

        <!-- Flash Alerts -->
        <?php if (!empty($successMessage)): ?>
            <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
                <strong>Success!</strong> <?= htmlspecialchars($successMessage) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if (!empty($errorMessage)): ?>
            <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
                <strong>Error:</strong> <?= htmlspecialchars($errorMessage) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if ($isPast): ?>
            <div class="alert alert-warning shadow-sm border-0" role="alert">
                <h6 class="fw-bold mb-1">&#9888; Past Semester Constraint Active</h6>
                <div class="small">
                    This semester concluded on <strong><?= htmlspecialchars($semester['End_Date']) ?></strong>. Per university policy, past semester schedules and information relations cannot be mutated. Fields are displayed in read-only mode.
                </div>
            </div>
        <?php elseif ($isOngoing): ?>
            <div class="alert alert-info shadow-sm border-0" role="alert">
                <h6 class="fw-bold mb-1">&#8505; Active Semester Operational Notice</h6>
                <div class="small">
                    This semester is currently in progress (Start: <?= htmlspecialchars($semester['Start_Date']) ?> &ndash; End: <?= htmlspecialchars($semester['End_Date']) ?>). You may calibrate remaining active deadlines, but term start and concluded milestones must remain intact.
                </div>
            </div>
        <?php endif; ?>

        <!-- Form Card -->
        <div class="card shadow-sm border-0 rounded-3">
            <div class="card-body p-4 p-md-5">
                <form action="edit_semester_process.php" method="POST">
                    <input type="hidden" name="is_new" value="<?= $isNew ? '1' : '0' ?>">

                    <!-- Section 1: Semester Core Metadata -->
                    <h5 class="fw-bold text-dark border-bottom pb-2 mb-4">1. Semester Information</h5>
                    <div class="row g-3 mb-4">
                        <div class="col-md-4">
                            <label for="semester_id" class="form-label fw-semibold">Semester ID</label>
                            <input type="text" class="form-control font-monospace bg-light" id="semester_id" name="semester_id" 
                                   value="<?= htmlspecialchars((string)($semester['Semester_ID'] ?? $suggestedID)) ?>" 
                                   readonly required>
                            <div class="form-text small">Auto-generated format: Year + Code (e.g. YYYY01 for Spring, YYYY08 for Fall).</div>
                        </div>

                        <?php $lockTermFields = $readOnlyMode || !$isNew; ?>
                        <div class="col-md-4">
                            <label for="semester_name" class="form-label fw-semibold">Term Name</label>
                            <?php if ($lockTermFields): ?>
                                <input type="text" class="form-control bg-light" id="semester_name" name="semester_name" value="<?= htmlspecialchars($semester['Semester_Name'] ?? '') ?>" readonly required>
                            <?php else: ?>
                                <select class="form-select" id="semester_name" name="semester_name" required>
                                    <?php $curName = $semester['Semester_Name'] ?? 'Spring'; ?>
                                    <option value="Spring" <?= $curName === 'Spring' ? 'selected' : '' ?>>Spring</option>
                                    <option value="Summer" <?= $curName === 'Summer' ? 'selected' : '' ?>>Summer</option>
                                    <option value="Fall" <?= $curName === 'Fall' ? 'selected' : '' ?>>Fall</option>
                                    <option value="Winter" <?= $curName === 'Winter' ? 'selected' : '' ?>>Winter</option>
                                </select>
                            <?php endif; ?>
                        </div>

                        <div class="col-md-4">
                            <label for="semester_year" class="form-label fw-semibold">Academic Year</label>
                            <input type="number" class="form-control<?= $lockTermFields ? ' bg-light' : '' ?>" id="semester_year" name="semester_year" 
                                   value="<?= htmlspecialchars((string)($semester['Semester_Year'] ?? $defaultYear)) ?>" 
                                   <?= $lockTermFields ? 'readonly' : 'required' ?> min="2000" max="2100">
                        </div>

                        <div class="col-12 d-flex justify-content-between align-items-center mt-3">
                            <span class="small fw-bold text-secondary text-uppercase tracking-wider">Term Dates</span>
                            <?php if (!$readOnlyMode && $isNew): ?>
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" id="btn_reset_dates" style="font-size: 0.75rem;">
                                    Reset / Pick Dates First
                                </button>
                            <?php endif; ?>
                        </div>

                        <div class="col-md-6">
                            <label for="start_date" class="form-label fw-semibold">Term Start Date</label>
                            <input type="date" class="form-control" id="start_date" name="start_date" 
                                   value="<?= htmlspecialchars($semester['Start_Date'] ?? '') ?>" 
                                   <?= $readOnlyMode ? 'readonly' : 'required' ?>>
                        </div>

                        <div class="col-md-6">
                            <label for="end_date" class="form-label fw-semibold">Term End Date</label>
                            <input type="date" class="form-control" id="end_date" name="end_date" 
                                   value="<?= htmlspecialchars($semester['End_Date'] ?? '') ?>" 
                                   <?= $readOnlyMode ? 'readonly' : 'required' ?>>
                            <div class="form-text small">Must be on or after the term start date.</div>
                        </div>
                    </div>

                    <!-- Section 2: Information Relation (Academic Deadlines) -->
                    <h5 class="fw-bold text-dark border-bottom pb-2 mb-4">2. Academic Calendar Deadlines (Information Relation)</h5>
                    <div class="row g-3 mb-4">
                        <div class="col-md-6">
                            <label for="last_day_reg" class="form-label fw-semibold">Last Day of Registration</label>
                            <input type="date" class="form-control" id="last_day_reg" name="last_day_registration" 
                                   value="<?= htmlspecialchars($infoRelation['Last_Day_Of_Registration'] ?? '') ?>" 
                                   <?= $readOnlyMode ? 'readonly' : 'required' ?>>
                            <div class="form-text small">Registration cutoff for students.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="last_day_drop" class="form-label fw-semibold">Last Day to Drop Courses</label>
                            <input type="date" class="form-control" id="last_day_drop" name="last_day_dropping" 
                                   value="<?= htmlspecialchars($infoRelation['Last_Day_Of_Dropping_Course'] ?? '') ?>" 
                                   <?= $readOnlyMode ? 'readonly' : 'required' ?>>
                            <div class="form-text small">Add/drop period deadline without academic penalty.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="midterm_grades" class="form-label fw-semibold">Date of Midterm Grade Recording</label>
                            <input type="date" class="form-control" id="midterm_grades" name="date_midterm_grades" 
                                   value="<?= htmlspecialchars($infoRelation['Date_Of_Midterm_Grade_Recording'] ?? '') ?>" 
                                   <?= $readOnlyMode ? 'readonly' : 'required' ?>>
                            <div class="form-text small">Faculty deadline to submit midterm marks.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="final_grades" class="form-label fw-semibold">Date of Final Grade Recording</label>
                            <input type="date" class="form-control" id="final_grades" name="date_final_grades" 
                                   value="<?= htmlspecialchars($infoRelation['Date_Of_Final_Grades_Recording'] ?? '') ?>" 
                                   <?= $readOnlyMode ? 'readonly' : 'required' ?>>
                            <div class="form-text small">Must be on or before the term end date.</div>
                        </div>
                    </div>

                    <!-- Submission buttons -->
                    <div class="d-flex justify-content-between align-items-center pt-3 border-top">
                        <a href="semesters.php" class="btn btn-outline-secondary">Cancel</a>
                        <?php if (!$readOnlyMode): ?>
                            <button type="submit" class="btn btn-primary px-4 fw-semibold">
                                <?= $isNew ? 'Create Semester & Deadlines' : 'Save Changes' ?>
                            </button>
                        <?php else: ?>
                            <button type="button" class="btn btn-secondary px-4 fw-semibold" disabled>
                                Read-Only (Modifications Locked)
                            </button>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>

    </div>

    <!-- Bootstrap 5.3 JS Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const isReadOnly = <?= $readOnlyMode ? 'true' : 'false' ?>;
        const isNewTerm = <?= $isNew ? 'true' : 'false' ?>;
        const otherSemesters = <?= json_encode($otherSemestersList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        if (isReadOnly) return;

        const termSelect = document.getElementById('semester_name');
        const yearInput = document.getElementById('semester_year');
        const semesterIdInput = document.getElementById('semester_id');
        const startDateInput = document.getElementById('start_date');
        const endDateInput = document.getElementById('end_date');
        const regInput = document.getElementById('last_day_reg');
        const dropInput = document.getElementById('last_day_drop');
        const midtermInput = document.getElementById('midterm_grades');
        const finalInput = document.getElementById('final_grades');
        const btnResetDates = document.getElementById('btn_reset_dates');

        const termCodes = {
            'Spring': '01',
            'Summer': '05',
            'Fall': '08',
            'Winter': '12'
        };

        const durationBounds = {
            'Fall':   { min: 90, max: 135 },
            'Spring': { min: 90, max: 135 },
            'Summer': { min: 30, max: 95 },
            'Winter': { min: 14, max: 45 }
        };

        function addDaysIso(isoDate, days) {
            const p = isoDate.split('-');
            if (p.length !== 3) return isoDate;
            const d = new Date(Date.UTC(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10) + days));
            return d.toISOString().slice(0, 10);
        }

        function findPrevFallAnchor(year) {
            const targetId = (year - 1) * 100 + 8;
            let exact = null;
            otherSemesters.forEach(function (o) {
                if (parseInt(o.Semester_ID, 10) === targetId) {
                    exact = o;
                }
            });
            return exact;
        }

        function getNeighborBounds(sVal, eVal) {
            let prevSem = null;
            let nextSem = null;
            otherSemesters.forEach(function (o) {
                if (sVal && o.End_Date < sVal) {
                    if (!prevSem || o.End_Date > prevSem.End_Date) prevSem = o;
                } else if (!sVal && o.End_Date) {
                    // Wait until start date is known before enforcing neighbor cutoff
                }
                if (eVal && o.Start_Date > eVal) {
                    if (!nextSem || o.Start_Date < nextSem.Start_Date) nextSem = o;
                }
            });
            return { prevSem: prevSem, nextSem: nextSem };
        }

        function getTermWindow(term, year) {
            const y = parseInt(year, 10);
            if (!y || !termCodes[term]) return null;
            const dur = durationBounds[term] || { min: 90, max: 135 };
            let startMin = '';
            let startMax = '';

            if (term === 'Fall') {
                startMin = `${y}-07-01`;
                startMax = `${y}-10-31`;
            } else if (term === 'Spring') {
                const anchorFall = findPrevFallAnchor(y);
                if (anchorFall) {
                    const anchorEnd = anchorFall.Date_Of_Final_Grades_Recording || anchorFall.End_Date;
                    startMin = addDaysIso(anchorEnd, 5);
                } else {
                    startMin = `${y}-01-01`;
                }
                startMax = `${y}-03-31`;
            } else if (term === 'Summer') {
                startMin = `${y}-05-01`;
                startMax = `${y}-07-31`;
            } else if (term === 'Winter') {
                startMin = `${y}-12-01`;
                startMax = `${y}-12-31`;
            }

            return {
                startMin: startMin,
                startMax: startMax,
                durMin: dur.min,
                durMax: dur.max,
                endMin: addDaysIso(startMin, dur.min),
                endMax: addDaysIso(startMax, dur.max)
            };
        }

        function updateDeadlines() {
            const sVal = startDateInput.value;
            const eVal = endDateInput.value;
            const nb = getNeighborBounds(sVal, eVal);

            let maxFinal = eVal || '';
            if (nb.nextSem && nb.nextSem.Start_Date) {
                const bufFinal = addDaysIso(nb.nextSem.Start_Date, -5);
                maxFinal = (!maxFinal || bufFinal < maxFinal) ? bufFinal : maxFinal;
            }

            if (regInput) {
                if (sVal) regInput.min = addDaysIso(sVal, -60);
                if (eVal) regInput.max = eVal;
            }
            if (dropInput) {
                const regVal = (regInput && regInput.value) ? regInput.value : '';
                let dropMin = sVal || '';
                if (regVal && (!dropMin || regVal > dropMin)) dropMin = regVal;
                if (dropMin) dropInput.min = dropMin;
                if (eVal) dropInput.max = eVal;
            }
            if (midtermInput) {
                const midMin = (dropInput && dropInput.value) ? dropInput.value : sVal;
                if (midMin) midtermInput.min = midMin;
                if (maxFinal) {
                    midtermInput.max = addDaysIso(maxFinal, -1);
                } else if (eVal) {
                    midtermInput.max = eVal;
                }
            }
            if (finalInput) {
                const midVal = (midtermInput && midtermInput.value) ? midtermInput.value : '';
                if (midVal) {
                    finalInput.min = addDaysIso(midVal, 1);
                } else if (sVal) {
                    finalInput.min = sVal;
                }
                if (maxFinal) finalInput.max = maxFinal;
            }
        }

        function applyWindowConstraints(win, currentStartVal, currentEndVal) {
            if (!win) return;
            const nb = getNeighborBounds(currentStartVal, currentEndVal);
            let sMin = win.startMin;
            if (nb.prevSem) {
                const prevEnd = nb.prevSem.Date_Of_Final_Grades_Recording || nb.prevSem.End_Date;
                const prevBuf = addDaysIso(prevEnd, 5);
                if (prevBuf > sMin) sMin = prevBuf;
            }

            let eMax = currentStartVal ? addDaysIso(currentStartVal, win.durMax) : win.endMax;
            if (nb.nextSem && nb.nextSem.Start_Date) {
                const nextBuf = addDaysIso(nb.nextSem.Start_Date, -1);
                if (nextBuf < eMax) eMax = nextBuf;
            }

            startDateInput.min = sMin;
            startDateInput.max = win.startMax;
            endDateInput.min = currentStartVal ? addDaysIso(currentStartVal, win.durMin) : win.endMin;
            endDateInput.max = eMax;
        }

        function updateFromTermAndYear() {
            const term = termSelect ? termSelect.value : '';
            const year = yearInput ? yearInput.value : '';
            if (!term || !year) return;

            if (isNewTerm && semesterIdInput) {
                semesterIdInput.value = `${year}${termCodes[term] || '01'}`;
            }

            const win = getTermWindow(term, year);
            applyWindowConstraints(win, startDateInput.value, endDateInput.value);
            updateDeadlines();
        }

        function updateFromStartDate() {
            const val = startDateInput.value;
            if (!val) {
                updateFromTermAndYear();
                return;
            }
            const parts = val.split('-');
            if (parts.length !== 3) return;
            const y = parseInt(parts[0], 10);
            const m = parseInt(parts[1], 10);
            const d = parseInt(parts[2], 10);

            if (isNewTerm) {
                let inferredTerm = 'Spring';
                let inferredYear = y;
                if (m >= 1 && m <= 3) {
                    inferredTerm = 'Spring';
                } else if (m === 4) {
                    inferredTerm = (d < 15) ? 'Spring' : 'Summer';
                } else if (m >= 5 && m <= 6) {
                    inferredTerm = 'Summer';
                } else if (m >= 7 && m <= 10) {
                    inferredTerm = 'Fall';
                } else if (m === 11) {
                    inferredTerm = 'Fall';
                } else if (m === 12) {
                    // Dec start can be Winter Y or early Spring Y+1
                    inferredTerm = (termSelect && termSelect.value === 'Spring') ? 'Spring' : 'Winter';
                    if (inferredTerm === 'Spring') inferredYear = y + 1;
                }
                if (termSelect && termSelect.tagName === 'SELECT') termSelect.value = inferredTerm;
                if (yearInput) yearInput.value = inferredYear;
                if (semesterIdInput) semesterIdInput.value = `${inferredYear}${termCodes[inferredTerm]}`;
            }

            const activeTerm = termSelect ? termSelect.value : '';
            const activeYear = yearInput ? parseInt(yearInput.value, 10) : y;
            const win = getTermWindow(activeTerm, activeYear);
            applyWindowConstraints(win, val, endDateInput.value);
            updateDeadlines();
        }

        function updateFromEndDate() {
            const val = endDateInput.value;
            if (!val) {
                updateFromTermAndYear();
                return;
            }
            const parts = val.split('-');
            if (parts.length !== 3) return;
            const y = parseInt(parts[0], 10);
            const m = parseInt(parts[1], 10);

            if (isNewTerm) {
                let inferredTerm = 'Spring';
                let inferredYear = y;
                if (m === 1) {
                    inferredTerm = 'Winter';
                    inferredYear = y - 1;
                } else if (m >= 2 && m <= 6) {
                    inferredTerm = 'Spring';
                } else if (m >= 7 && m <= 8) {
                    inferredTerm = 'Summer';
                } else if (m >= 9 && m <= 12) {
                    inferredTerm = 'Fall';
                }
                if (termSelect && termSelect.tagName === 'SELECT') termSelect.value = inferredTerm;
                if (yearInput) yearInput.value = inferredYear;
                if (semesterIdInput) semesterIdInput.value = `${inferredYear}${termCodes[inferredTerm]}`;
            }

            const activeTerm = termSelect ? termSelect.value : '';
            const activeYear = yearInput ? parseInt(yearInput.value, 10) : y;
            const win = getTermWindow(activeTerm, activeYear);
            applyWindowConstraints(win, startDateInput.value, val);
            updateDeadlines();
        }

        if (termSelect) termSelect.addEventListener('change', updateFromTermAndYear);
        if (yearInput) yearInput.addEventListener('input', updateFromTermAndYear);
        if (startDateInput) startDateInput.addEventListener('change', updateFromStartDate);
        if (endDateInput) endDateInput.addEventListener('change', updateFromEndDate);

        if (regInput) regInput.addEventListener('change', updateDeadlines);
        if (dropInput) dropInput.addEventListener('change', updateDeadlines);
        if (midtermInput) midtermInput.addEventListener('change', updateDeadlines);
        if (finalInput) finalInput.addEventListener('change', updateDeadlines);

        if (btnResetDates && isNewTerm) {
            btnResetDates.addEventListener('click', function() {
                startDateInput.removeAttribute('min');
                startDateInput.removeAttribute('max');
                endDateInput.removeAttribute('min');
                endDateInput.removeAttribute('max');
                startDateInput.value = '';
                endDateInput.value = '';
                updateDeadlines();
            });
        }

        // Initialize constraints from current DB values without ever wiping saved dates
        updateFromTermAndYear();
    });
    </script>
</body>
</html>
