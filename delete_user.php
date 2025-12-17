<?php
session_start();
include 'db.php';

// Must be logged in
if (!isset($_SESSION['admin_name'])) {
    header("Location: index.php");
    exit;
}

if (!isset($_GET['id'])) {
    header("Location: user.php");
    exit;
}

$user_id = intval($_GET['id']);

try {
    $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();

    header("Location: user.php?message=deleted");
    exit;

} catch (mysqli_sql_exception $e) {

    // Foreign key constraint error code
    if ($e->getCode() == 1451) {
        header("Location: user.php?error=has_tournaments");
        exit;
    }

    // Other errors
    header("Location: user.php?error=delete_failed");
    exit;
}
