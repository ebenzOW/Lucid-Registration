<?php
/**
 * Lucid University Course Registration System
 * Statistical Department - University Demographics Dashboard
 *
 * Read-only statistics dashboard. All chart values come from aggregate helper queries.
 */

require_once __DIR__ . '/stat_department_guard.php';
require_once __DIR__ . '/../includes/stat_department_helpers.php';
require_once __DIR__ . '/../includes/ui_helpers.php';

$stat_id = (int)$userID;
$profile = getStatDepartmentProfile($conn, $stat_id);
if (!$profile) {
    http_response_code(403);
    exit('Statistical Department account not found.');
}

$stats = getStatDepartmentDashboardData($conn);
$summary = $stats['summary'];

// Chart configuration is for display only; the data is fetched in stat_department_helpers.php.
$charts = [
    ['key' => 'gender', 'title' => 'Student Gender', 'description' => 'Distribution of student gender values on file.', 'type' => 'doughnut'],
    ['key' => 'student_levels', 'title' => 'Student Academic Level', 'description' => 'Undergraduate and graduate student headcount.', 'type' => 'pie'],
    ['key' => 'age_groups', 'title' => 'Student Age Groups', 'description' => 'Age calculated from date of birth as of today.', 'type' => 'bar'],
    ['key' => 'class_standing', 'title' => 'Class Standing', 'description' => 'Students grouped by academic year and graduate status.', 'type' => 'bar'],
    ['key' => 'departments', 'title' => 'Students by Department', 'description' => 'Top 12 departments by assigned student headcount.', 'type' => 'horizontalBar'],
    ['key' => 'department_grades', 'title' => 'Average Course Grade by Department', 'description' => 'Credit-weighted average final course grade (0–4.00 GPA scale), grouped by the department offering each course. Excludes ungraded courses.', 'type' => 'horizontalBar', 'value_key' => 'average', 'value_label' => 'Average GPA', 'detail_key' => 'graded_attempts', 'detail_label' => 'graded course attempts'],
    ['key' => 'gpa_by_year', 'title' => 'Average GPA by Undergraduate Year', 'description' => 'Mean cumulative GPA of graded undergraduate students by current class year (freshman through senior). Note: Freshmen may not appear during the fall semester because they have not yet received final course grades needed to calculate their GPA.', 'type' => 'bar', 'value_key' => 'average', 'value_label' => 'Average GPA', 'detail_key' => 'graded_students', 'detail_label' => 'students with graded coursework'],
    ['key' => 'graduate_programs', 'title' => 'Average GPA: Master’s vs. Ph.D.', 'description' => 'Mean cumulative GPA of graded graduate students by MS or PHD program (0–4.00 scale).', 'type' => 'bar', 'value_key' => 'average', 'value_label' => 'Average GPA', 'detail_key' => 'graded_students', 'detail_label' => 'students with graded coursework'],
    ['key' => 'attendance_types', 'title' => 'Student Enrollment Status', 'description' => 'Full-time versus part-time students.', 'type' => 'doughnut'],
    ['key' => 'faculty_ranks', 'title' => 'Faculty by Rank', 'description' => 'Faculty headcount grouped by rank.', 'type' => 'bar'],
    ['key' => 'popular_majors', 'title' => 'Most Declared Majors', 'description' => 'Top 10 majors by declarations (double majors count in each major).', 'type' => 'horizontalBar'],
    ['key' => 'enrollment_trend', 'title' => 'Enrolled Students by Semester', 'description' => 'Unique registered students per term, including historical enrollment.', 'type' => 'line'],
];

// Encode database labels safely for embedding in JSON script elements.
$chartValues = [];
foreach ($charts as $chart) {
    $chartValues[$chart['key']] = $stats[$chart['key']];
}

$chartJson = json_encode(
    $chartValues,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Statistical Department Dashboard | Lucid University</title>

    <!-- Bootstrap 5.3 and Chart.js; charts use aggregate live database results. -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <style>
        .metric-card { border-left: 4px solid #0d6efd !important; }
        .chart-container { position: relative; height: 295px; width: 100%; }
        .chart-container.tall { height: 350px; }
        .chart-card { min-width: 0; }
        .chart-card .card-header { background: #fff; }
        .report-table { max-height: 220px; overflow: auto; }

        @media (max-width: 575.98px) {
            .chart-container { height: 260px; }
        }
    </style>
</head>
<body class="bg-light">

    <!-- Unified Statistical Department Top Navigation -->
    <?= renderStatDepartmentNavbar($profile) ?>

    <main class="container-fluid px-lg-5 mb-5">

        <!-- Welcome and Personal Information -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-body p-4 bg-white rounded-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div>
                        <h1 class="h3 fw-bold mb-1">Statistical Department Dashboard</h1>

                        <p class="text-secondary mb-1">
                            Welcome, <strong><?= htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                        </p>

                        <div class="text-muted small">
                            Staff ID: <strong><?= (int)$stat_id ?></strong>
                            &bull; Email: <?= htmlspecialchars($profile['User_Email'] ?: 'Not recorded', ENT_QUOTES, 'UTF-8') ?>
                            &bull; Phone: <?= htmlspecialchars($profile['User_PhoneNo'] ?: 'Not recorded', ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    </div>

                    <div class="d-flex flex-wrap gap-2">
                        <span class="badge text-bg-info fs-6 py-2 px-3">Statistical Department</span>
                        <span class="badge text-bg-light border fs-6 py-2 px-3">Read-only Access</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- University Summary Statistics -->
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
            <div>
                <h2 class="h4 fw-bold mb-1">University Overview</h2>
                <p class="text-secondary small mb-0">
                    School-wide counts from the current Lucid University database.
                </p>
            </div>

            <span class="text-secondary small">
                Report date: <?= htmlspecialchars(date('F j, Y'), ENT_QUOTES, 'UTF-8') ?>
            </span>
        </div>

        <div class="row g-3 mb-4">
            <?php
            $metrics = [
                ['label' => 'Total Students', 'value' => $summary['students']],
                ['label' => 'Total Faculty', 'value' => $summary['faculty']],
                ['label' => 'Departments', 'value' => $summary['departments']],
                ['label' => 'Major Programs', 'value' => $summary['majors']],
            ];

            foreach ($metrics as $metric):
            ?>
                <div class="col-sm-6 col-xl-3">
                    <div class="card metric-card shadow-sm border-0 h-100">
                        <div class="card-body py-3 px-4">
                            <div class="text-secondary small text-uppercase fw-semibold mb-1">
                                <?= htmlspecialchars($metric['label'], ENT_QUOTES, 'UTF-8') ?>
                            </div>

                            <div class="h2 fw-bold text-dark mb-0">
                                <?= number_format($metric['value']) ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Demographic Charts -->
        <h2 class="h4 fw-bold mb-1">Demographics &amp; Academic Statistics</h2>
        <p class="text-secondary small mb-3">
            Charts contain aggregate information only. Select a chart’s "View underlying counts" or "View underlying averages" option to see exact values.
        </p>

        <div class="row g-3">
            <?php foreach ($charts as $chart): ?>
                <?php
                    $chartRows = $stats[$chart['key']];
                    $valueKey = $chart['value_key'] ?? 'count';
                    $isGpaChart = ($valueKey === 'average');
                    $detailKey = $chart['detail_key'] ?? null;
                    $detailLabel = $chart['detail_label'] ?? null;
                ?>

                <div class="col-12 col-xl-6">
                    <section
                        class="card chart-card shadow-sm border-0 h-100"
                        aria-labelledby="title-<?= htmlspecialchars($chart['key'], ENT_QUOTES, 'UTF-8') ?>"
                    >
                        <div class="card-header px-4 py-3 border-bottom">
                            <h3
                                id="title-<?= htmlspecialchars($chart['key'], ENT_QUOTES, 'UTF-8') ?>"
                                class="h5 fw-bold mb-1"
                            >
                                <?= htmlspecialchars($chart['title'], ENT_QUOTES, 'UTF-8') ?>
                            </h3>

                            <p class="text-secondary small mb-0">
                                <?= htmlspecialchars($chart['description'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>

                        <div class="card-body p-4">
                            <?php if (empty($chartRows) || (!$isGpaChart && array_sum(array_column($chartRows, 'count')) === 0)): ?>

                                <div class="text-center text-secondary py-5">
                                    No data available for this chart yet.
                                </div>

                            <?php else: ?>

                                <div
                                    class="chart-container<?= $chart['type'] === 'horizontalBar' ? ' tall' : '' ?>"
                                    <?php if ($chart['key'] === 'department_grades'): ?>
                                        style="height: <?= min(900, max(350, count($chartRows) * 32 + 60)) ?>px"
                                    <?php endif; ?>
                                >
                                    <canvas
                                        id="chart-<?= htmlspecialchars($chart['key'], ENT_QUOTES, 'UTF-8') ?>"
                                        role="img"
                                        aria-label="<?= htmlspecialchars($chart['title'] . ' statistical chart', ENT_QUOTES, 'UTF-8') ?>"
                                    ></canvas>
                                </div>

                                <div
                                    id="chart-error-<?= htmlspecialchars($chart['key'], ENT_QUOTES, 'UTF-8') ?>"
                                    class="text-danger small d-none"
                                >
                                    The chart could not load. Use the table below to view the data.
                                </div>

                                <details class="mt-3">
                                    <summary class="text-primary small fw-semibold" style="cursor:pointer">
                                        View underlying <?= $isGpaChart ? 'averages' : 'counts' ?>
                                    </summary>

                                    <div class="report-table mt-2">
                                        <table class="table table-sm table-striped mb-0">
                                            <thead>
                                                <tr>
                                                    <th scope="col">Category</th>
                                                    <th scope="col" class="text-end">
                                                        <?= $isGpaChart ? 'Average GPA (0–4)' : 'Count' ?>
                                                    </th>
                                                    <?php if ($detailKey !== null): ?>
                                                        <th scope="col" class="text-end"><?= htmlspecialchars(ucfirst($detailLabel), ENT_QUOTES, 'UTF-8') ?></th>
                                                    <?php endif; ?>
                                                </tr>
                                            </thead>

                                            <tbody>
                                                <?php foreach ($chartRows as $row): ?>
                                                    <tr>
                                                        <td>
                                                            <?= htmlspecialchars($row['label'], ENT_QUOTES, 'UTF-8') ?>
                                                        </td>
                                                        <td class="text-end">
                                                            <?= $isGpaChart
                                                                ? number_format((float)$row[$valueKey], 2)
                                                                : number_format((int)$row[$valueKey]) ?>
                                                        </td>

                                                        <?php if ($detailKey !== null): ?>
                                                            <td class="text-end">
                                                                <?= number_format((int)$row[$detailKey]) ?>
                                                            </td>
                                                        <?php endif; ?>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </details>

                            <?php endif; ?>
                        </div>
                    </section>
                </div>

            <?php endforeach; ?>
        </div>

        <p class="text-secondary small mt-4 mb-0">
            Student department and declared major charts show the largest categories; GPA charts include only groups with recorded letter grades.
            Gender and age reports include students with missing values as "Not specified" or "Not recorded".
            No student-level records or editing tools are available on this dashboard.
        </p>

    </main>

    <!-- Third-party libraries -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>

    <!-- Chart data generated by PHP -->
    <script type="application/json" id="dashboard-chart-data"><?= $chartJson ?: '{}' ?></script>

    <!-- Chart configuration generated by PHP -->
    <script type="application/json" id="dashboard-chart-configs">
        <?= json_encode(array_map(
            fn(array $c): array => [
                'key' => $c['key'],
                'type' => $c['type'],
                'valueKey' => $c['value_key'] ?? 'count',
                'valueLabel' => $c['value_label'] ?? 'Headcount',
                'detailKey' => $c['detail_key'] ?? null,
                'detailLabel' => $c['detail_label'] ?? null,
            ],
            $charts
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
    </script>

    <!-- Custom chart-rendering logic -->
    <script src="stat_department_charts.js"></script>

</body>
</html>
