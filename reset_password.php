<?php
session_start();

// Grab the saved email if it exists
$savedEmail = $_SESSION['reset_email'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lucid University - Reset Password</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>

<body class="bg-light d-flex flex-column min-vh-100">

    <!-- Unified Public Top Navigation -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm">
        <div class="container">
            <a class="navbar-brand fw-bold" href="index.html">Lucid University</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#publicNav"
                aria-controls="publicNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="publicNav">
                <ul class="navbar-nav ms-auto mb-2 mb-lg-0 align-items-lg-center">
                    <li class="nav-item" id="Home">
                        <a class="nav-link" href="index.html">Home</a>
                    </li>
                    <li class="nav-item" id="Departments">
                        <a class="nav-link" href="view_departments.php">Departments</a>
                    </li>
                    <li class="nav-item" id="MasterSchedule">
                        <a class="nav-link" href="master_schedule.php">Master Schedule</a>
                    </li>
                    <li class="nav-item" id="Login">
                        <a class="btn btn-outline-light btn-sm ms-lg-2 px-3"
                            href="login.php">Login</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <!-- Main Reset Password Card -->
    <main class="container my-auto py-5">
        <div class="row justify-content-center">
            <div class="col-md-7 col-lg-5">
                <div class="card shadow border-0 rounded-3">
                    <div class="card-body p-4 p-md-5">
                        <div class="text-center mb-4">
                            <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill mb-2">
                                Account Recovery
                            </span>
                            <h1 class="h3 fw-bold text-dark mb-1">Enter Verification Code</h1>
                            <p class="text-secondary small mb-0">Enter the 6-digit code sent to your email and choose a new password</p>
                        </div>

                        <?php if (isset($_GET['error'])): ?>
                            <div class="alert alert-danger py-2 px-3 small" role="alert">
                                <?php
                                if ($_GET['error'] == 'empty') {
                                    echo "Please fill in all fields.";
                                } elseif ($_GET['error'] == 'invalid_code') {
                                    echo "Invalid Code.";
                                } elseif ($_GET['error'] === 'expired') {
                                    echo "Your verification code has expired (codes are valid for 30 minutes). Please request a new reset code.";
                                } elseif ($_GET['error'] == 'nomatch') {
                                    echo "Passwords Must Match!";
                                } elseif ($_GET['error'] == 'locked') {
                                    echo "Your Account is Now Locked, a password reset code has been sent to your email.<br>Please reset your password to unlock your account.";
                                } elseif ($_GET['error'] === 'policy') {
                                    echo "Password must be 5-10 characters, contain at least 1 uppercase letter, and at least 1 symbol.";
                                } else {
                                    echo "Unable to reset password. Please check your verification code and try again.";
                                }
                                ?>
                            </div>
                        <?php endif; ?>

                        <form action="reset_password_process.php" method="POST">
                            <!-- Pre-filled email from login_process / forgot_password -->
                            <div class="mb-3">
                                <label for="user_email" class="form-label fw-semibold small text-secondary">University Email</label>
                                <input type="email" id="user_email" name="user_email"
                                    class="form-control form-control-lg fs-6<?= $savedEmail !== '' ? ' bg-light' : '' ?>"
                                    value="<?= htmlspecialchars($savedEmail, ENT_QUOTES, 'UTF-8') ?>"
                                    placeholder="name@lucid.edu"
                                    required <?= $savedEmail !== '' ? 'readonly' : '' ?>>
                                <?php if ($savedEmail === ''): ?>
                                    <div class="form-text text-muted">Enter your registered university email or request a new reset code below.</div>
                                <?php endif; ?>
                            </div>

                            <div class="mb-3">
                                <label for="reset_code" class="form-label fw-semibold small text-secondary">6-Digit Code</label>
                                <input type="text" id="reset_code" name="reset_code" class="form-control form-control-lg fs-6"
                                    maxlength="6" pattern="\d{6}" required placeholder="123456" autofocus>
                            </div>

                            <div class="mb-3">
                                <label for="new_password" class="form-label fw-semibold small text-secondary">New Password</label>
                                <input type="password" id="new_password" name="new_password" class="form-control form-control-lg fs-6"
                                    minlength="5" maxlength="10" required>
                                <div class="form-text">Must be 5–10 characters, include at least 1 uppercase letter and 1 symbol.</div>
                            </div>

                            <div class="mb-4">
                                <label for="confirm_password" class="form-label fw-semibold small text-secondary">Confirm New Password</label>
                                <input type="password" id="confirm_password" name="confirm_password" class="form-control form-control-lg fs-6"
                                    minlength="5" maxlength="10" required>
                            </div>

                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary btn-lg fw-semibold shadow-sm">
                                    Submit New Password
                                </button>
                            </div>
                        </form>

                        <hr class="my-4">
                        <div class="text-center small text-secondary">
                            Need a new code?
                            <a href="forgot_password.php" class="text-decoration-none fw-semibold">Request Reset Code</a>
                            &middot;
                            <a href="login.php" class="text-decoration-none fw-semibold">Back to Login</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <!-- Footer -->
    <footer class="bg-white border-top py-3 mt-auto">
        <div class="container text-center text-muted small">
            &copy; 2026 Lucid University. All rights reserved.
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>

</html>
