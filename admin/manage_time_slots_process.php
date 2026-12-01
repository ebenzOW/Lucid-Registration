<?php
/**
 * Lucid University Course Registration System
 * Admin Portal - Time Slots & Class Periods Processor
 */

require_once 'admin_guard.php';
require_once '../db_connect.php';
require_once __DIR__ . '/../includes/schedule_helpers.php';

$admin_id = (int)$userID;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: manage_time_slots.php");
    exit;
}

$action = trim((string)($_POST['action'] ?? ''));

try {
    requireAdminWriteAccess();
    requireValidCsrfToken('admin_timeslots_csrf');

    if ($action === 'create_period') {
        $startRaw = (string)($_POST['start_time'] ?? '');
        $endRaw   = (string)($_POST['end_time'] ?? '');
        $newId    = createPeriod($conn, $startRaw, $endRaw, $admin_id);
        $_SESSION['success_message'] = "Class Period #{$newId} created successfully.";
    } elseif ($action === 'update_period') {
        $periodId = filter_var($_POST['period_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $startRaw = (string)($_POST['start_time'] ?? '');
        $endRaw   = (string)($_POST['end_time'] ?? '');
        if (!$periodId) {
            throw new Exception("Invalid Period ID provided.");
        }
        updatePeriod($conn, (int)$periodId, $startRaw, $endRaw, $admin_id);
        $_SESSION['success_message'] = "Class Period #{$periodId} updated successfully.";
    } elseif ($action === 'delete_period') {
        $periodId = filter_var($_POST['period_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$periodId) {
            throw new Exception("Invalid Period ID provided.");
        }
        deletePeriod($conn, (int)$periodId, $admin_id);
        $_SESSION['success_message'] = "Unused Class Period #{$periodId} deleted.";
    } elseif ($action === 'create_slot') {
        $dayIds   = (array)($_POST['day_ids'] ?? []);
        $periodId = filter_var($_POST['period_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$periodId) {
            throw new Exception("Please select a valid Class Period.");
        }
        $res = createTimeSlot($conn, $dayIds, (int)$periodId, $admin_id);
        $_SESSION['success_message'] = "Time Slot #{$res['time_slot_id']} ({$res['time_slot_day']}) created successfully.";
    } elseif ($action === 'update_slot') {
        $slotId   = filter_var($_POST['time_slot_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $dayIds   = (array)($_POST['day_ids'] ?? []);
        $periodId = filter_var($_POST['period_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$slotId || !$periodId) {
            throw new Exception("Valid Time Slot ID and Class Period are required.");
        }
        $res = updateTimeSlot($conn, (int)$slotId, $dayIds, (int)$periodId, $admin_id);
        $_SESSION['success_message'] = "Time Slot #{$res['time_slot_id']} ({$res['time_slot_day']}) updated successfully.";
    } elseif ($action === 'delete_slot') {
        $slotId = filter_var($_POST['time_slot_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$slotId) {
            throw new Exception("Invalid Time Slot ID provided.");
        }
        deleteTimeSlot($conn, (int)$slotId, $admin_id);
        $_SESSION['success_message'] = "Unused Time Slot #{$slotId} deleted.";
    } else {
        throw new Exception("Unknown action requested.");
    }
} catch (Exception $e) {
    $_SESSION['error_message'] = $e->getMessage();
}

header("Location: manage_time_slots.php");
exit;
