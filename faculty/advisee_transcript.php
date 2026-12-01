<?php
/**
 * Lucid University Course Registration System
 * Faculty Portal - Read-only Unofficial Transcript for Assigned Advisees
 *
 * Faculty may view only the transcripts of students assigned to them in
 * ADVISOR_STUDENT. Do not use student_guard.php or alter student session IDs.
 */

require_once 'faculty_guard.php';
$faculty_id = (int)$userID;

require_once '../db_connect.php';
require_once __DIR__ . '/../includes/ui_helpers.php';
require_once __DIR__ . '/../includes/student_helpers.php';

$student_id = filter_input(
    INPUT_GET,
    'student_id',
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if ($student_id === false || $student_id === null) {
    http_response_code(400);
    exit('Please select a valid student from your advisee list.');
}

// Enforce advisor ownership on the server, even if the query string is edited manually.
$accessStmt = $conn->prepare('SELECT 1 FROM ADVISOR_STUDENT WHERE Faculty_ID = ? AND Student_ID = ? LIMIT 1');
$accessStmt->bind_param('ii', $faculty_id, $student_id);
$accessStmt->execute();
$isAssignedAdvisee = $accessStmt->get_result()->fetch_row() !== null;
$accessStmt->close();
if (!$isAssignedAdvisee) {
    http_response_code(403);
    exit('Access denied. You can only view transcripts for your assigned advisees.');
}

// Fetch student profile and transcript totals
$profile = getStudentProfile($conn, $student_id);
if (!$profile) {
    http_response_code(404);
    exit('Student record not found.');
}

$transcriptData = getStudentTranscriptData($conn, $student_id);

$student_name    = $profile['full_name'];
$student_type    = $profile['Student_Type'] ?? 'Undergraduate';
$department_name = $profile['Department_Name'] ?? 'General Academics';
$primary_major   = $profile['primary_major']['Major_Name'] ?? 'Undeclared';
$secondary_major = $profile['secondary_major']['Major_Name'] ?? null;
$minor_name      = $profile['minor']['Minor_Name'] ?? 'None';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Advisee Unofficial Transcript | Lucid University Faculty</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">

    <?= renderFacultyNavbar($conn, $faculty_id, 'view_advisees.php') ?>

    <div class="container mb-5">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
            <div>
                <h2 class="fw-bold mb-1">Advisee Unofficial Transcript</h2>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <a href="advisee_degree_audit.php?student_id=<?= (int)$student_id ?>" class="btn btn-outline-primary btn-sm">View Degree Audit</a>
                <a href="view_advisees.php" class="btn btn-outline-secondary btn-sm">&larr; Back to Advisees</a>
            </div>
        </div>

        <!-- Student Record Card -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white py-3 border-bottom">
                <strong>Student Record</strong>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-4">
                        <div><strong>Name:</strong> <?= htmlspecialchars($student_name, ENT_QUOTES, 'UTF-8') ?></div>
                        <div><strong>Student ID:</strong> <?= htmlspecialchars((string)$student_id, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="col-md-4">
                        <div><strong>Department:</strong> <?= htmlspecialchars($department_name, ENT_QUOTES, 'UTF-8') ?></div>
                        <div><strong>Level:</strong> <?= htmlspecialchars($student_type, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="col-md-4">
                        <div><strong>Major:</strong> <?= htmlspecialchars($primary_major, ENT_QUOTES, 'UTF-8') ?></div>
                        <?php if ($secondary_major): ?>
                            <div><strong>2nd Major:</strong> <?= htmlspecialchars($secondary_major, ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endif; ?>
                        <div><strong>Minor:</strong> <?= htmlspecialchars($minor_name, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
            </div>
        </div>

        <?php require __DIR__ . '/../includes/partials/student_transcript_body.php'; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
