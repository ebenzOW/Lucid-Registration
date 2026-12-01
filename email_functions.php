<?php
// reset_helper.php
use PHPMailer\PHPMailer\PHPMailer;

function sendPasswordResetCode(mysqli $conn, string $email): bool {
    // 1. Locate user in LOGIN table
    $stmt = $conn->prepare("SELECT User_ID FROM LOGIN WHERE User_Email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();
    $stmt->close();

    if ($result->num_rows !== 1) {
        return false; // Checking if Email Exists
    }

    $user = $result->fetch_assoc();

    // 2. Generate 6-digit code and upsert into PASSWORD_RESET
    $secureNumber = random_int(100000, 999999);
    $resetStmt = $conn->prepare("INSERT INTO PASSWORD_RESET (User_ID, Reset_Code, Time_Code_Sent)
                                VALUES (?, ?, CURRENT_TIMESTAMP)
                                ON DUPLICATE KEY UPDATE 
                                    Reset_Code = VALUES(Reset_Code), 
                                    Time_Code_Sent = CURRENT_TIMESTAMP");
    $resetStmt->bind_param("is", $user["User_ID"], $secureNumber);
    $resetStmt->execute();
    $resetStmt->close();

    // 3. Dispatch code via PHPMailer
    $configPath = __DIR__ . '/email_config.php';
    if (!file_exists($configPath)) {
        return false;
    }

    $mailConfig = require $configPath;
    if (!is_array($mailConfig) || empty($mailConfig['smtp_user']) || empty($mailConfig['smtp_pass'])) {
        return false;
    }

    $autoloadPath = __DIR__ . '/vendor/autoload.php';
    if (!file_exists($autoloadPath)) {
        return false;
    }
    require_once $autoloadPath;

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = (string)($mailConfig['smtp_host'] ?? '');
        $mail->SMTPAuth   = true;
        $mail->Username   = (string)$mailConfig['smtp_user'];
        $mail->Password   = (string)$mailConfig['smtp_pass'];
        $port = (int)($mailConfig['smtp_port'] ?? 465);
        $mail->Port       = $port;
        $mail->SMTPSecure = ($port === 587) ? PHPMailer::ENCRYPTION_STARTTLS : PHPMailer::ENCRYPTION_SMTPS;
        $mail->Timeout    = 5;
        $mail->SMTPDebug  = 0;

        $fromEmail = (string)($mailConfig['from_email'] ?? $mailConfig['smtp_user']);
        $fromName  = (string)($mailConfig['from_name'] ?? 'Lucid University');
        $mail->setFrom($fromEmail, $fromName);
        $mail->addAddress($email);
        $mail->Subject = 'Lucid University - Password Reset Code';
        $mail->Body    = "Your verification code is: $secureNumber\n\n";
        $mail->send();

        // Stash email in session for reset_password.php
        $_SESSION['reset_email'] = $email;
        return true;
    } catch (\Throwable $e) {
        error_log("Password Reset Mailer Error ({$email}): " . ($mail->ErrorInfo ?: $e->getMessage()));
        return false;
    }
}

/**
 * Dispatch a plain-text cancellation notice email to a student when an upcoming section is cancelled.
 */
function sendSectionCancelledEmail(string $toEmail, string $studentName, array $sectionInfo, string $reason): bool {
    $toEmail = trim($toEmail);
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $configPath = __DIR__ . '/email_config.php';
    if (!file_exists($configPath)) {
        return false;
    }

    $mailConfig = require $configPath;
    if (!is_array($mailConfig) || empty($mailConfig['smtp_user']) || empty($mailConfig['smtp_pass'])) {
        return false;
    }

    $autoloadPath = __DIR__ . '/vendor/autoload.php';
    if (!file_exists($autoloadPath)) {
        return false;
    }
    require_once $autoloadPath;

    $crn = (int)($sectionInfo['CRN'] ?? 0);
    $courseId = trim((string)($sectionInfo['Course_ID'] ?? ''));
    $courseName = trim((string)($sectionInfo['Course_Name'] ?? ''));
    $sectionNum = (string)($sectionInfo['Section_Number'] ?? '');
    $semesterLabel = trim((string)($sectionInfo['Semester_Label'] ?? (($sectionInfo['Semester_Name'] ?? '') . ' ' . ($sectionInfo['Semester_Year'] ?? ''))));

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = (string)($mailConfig['smtp_host'] ?? '');
        $mail->SMTPAuth   = true;
        $mail->Username   = (string)$mailConfig['smtp_user'];
        $mail->Password   = (string)$mailConfig['smtp_pass'];
        $port = (int)($mailConfig['smtp_port'] ?? 465);
        $mail->Port       = $port;
        $mail->SMTPSecure = ($port === 587) ? PHPMailer::ENCRYPTION_STARTTLS : PHPMailer::ENCRYPTION_SMTPS;
        $mail->Timeout    = 5;
        $mail->SMTPDebug  = 0;

        $fromEmail = (string)($mailConfig['from_email'] ?? $mailConfig['smtp_user']);
        $fromName  = (string)($mailConfig['from_name'] ?? 'Lucid University');
        $mail->setFrom($fromEmail, $fromName);
        $mail->addAddress($toEmail, $studentName);

        $mail->isHTML(false);
        $mail->Subject = "Lucid University - Course Section Cancelled (CRN {$crn})";
        $mail->Body =
            "Hello {$studentName},\n\n"
            . "Please be advised that the following upcoming course section has been cancelled:\n\n"
            . "Course: {$courseId} - {$courseName}\n"
            . "Section: {$sectionNum}\n"
            . "CRN: {$crn}\n"
            . "Semester: {$semesterLabel}\n"
            . "Reason: {$reason}\n\n"
            . "Please log in to the Lucid University portal to review your schedule and register for an alternate section.\n\n"
            . "Regards,\n"
            . "Lucid University Office of the Registrar\n";

        $mail->send();
        return true;
    } catch (\Throwable $e) {
        error_log("Section Cancelled Mailer Error (CRN {$crn}, {$toEmail}): " . ($mail->ErrorInfo ?: $e->getMessage()));
        return false;
    }
}
