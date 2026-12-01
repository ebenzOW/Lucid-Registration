<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lucid University - Login</title>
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
                        <a class="btn btn-light btn-sm ms-lg-2 px-3 fw-semibold text-dark"
                            aria-current="page" href="login.php">Login</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <!-- Main Login Card -->
    <main class="container my-auto py-5">
        <div class="row justify-content-center">
            <div class="col-md-7 col-lg-5">
                <div class="card shadow border-0 rounded-3">
                    <div class="card-body p-4 p-md-5">
                        <div class="text-center mb-4">
                            <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill mb-2">
                                Course Registration Portal
                            </span>
                            <h1 class="h3 fw-bold text-dark mb-1">Lucid University Login</h1>
                            <p class="text-secondary small mb-0">Sign in with your university email and password</p>
                        </div>

                        <!-- Error Message -->
                        <?php if (isset($_GET['error'])): ?>
                            <div class="alert alert-danger py-2 px-3 small" role="alert">
                                <?php
                                if ($_GET['error'] === 'empty') {
                                    echo "Please fill in all fields.";
                                } elseif ($_GET['error'] === 'invalid') {
                                    echo "Invalid email or password.";
                                } elseif ($_GET['error'] === 'locked') {
                                    echo "That Account is locked due to too many failed login attempts, password reset email has been sent.";
                                } else {
                                    echo "Unable to sign in. Please check your credentials and try again.";
                                }
                                ?>
                            </div>
                        <?php endif; ?>

                        <!-- Password Reset Confirmation -->
                        <?php if (isset($_GET['reset'])): ?>
                            <div class="alert alert-success py-2 px-3 small" role="alert">
                                Reset Successful. You may now log in with your new password.
                            </div>
                        <?php endif; ?>

                        <form action="login_process.php" method="POST">
                            <div class="mb-3">
                                <label for="user_email" class="form-label fw-semibold small text-secondary">University Email</label>
                                <input type="email" id="user_email" name="user_email" class="form-control form-control-lg fs-6"
                                    placeholder="name@lucid.edu" autocomplete="username" required autofocus>
                            </div>

                            <div class="mb-4">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label for="user_password" class="form-label fw-semibold small text-secondary mb-0">Password</label>
                                    <a href="forgot_password.php" class="small text-decoration-none">Forgot Password?</a>
                                </div>
                                <input type="password" id="user_password" name="user_password" class="form-control form-control-lg fs-6"
                                    placeholder="Enter your password" autocomplete="current-password" required>
                            </div>

                            <div class="d-grid">
                                <button type="submit" class="btn btn-primary btn-lg fw-semibold shadow-sm">
                                    Log In
                                </button>
                            </div>
                        </form>

                        <hr class="my-4">
                        <div class="text-center small text-secondary">
                            Looking for course offerings?
                            <a href="master_schedule.php" class="text-decoration-none fw-semibold">Browse the Master Schedule</a>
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
