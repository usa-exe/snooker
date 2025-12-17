<?php
session_start();
include 'db.php';

$session_id = $_POST['session_id'] ?? 0;
$table_id = $_POST['table_id'] ?? 0;
$rate_type = $_POST['rate_type'] ?? 'Normal';

if (!$session_id || !$table_id) {
    die("Invalid parameters");
}

$stmt = $conn->prepare("UPDATE snooker_sessions SET rate_type = ? WHERE session_id = ? AND table_id = ?");
$stmt->bind_param("sii", $rate_type, $session_id, $table_id);

if ($stmt->execute()) {
    header("Location: table_view.php?table_id=$table_id&session_id=$session_id");
} else {
    die("Failed to update rate type");
}
?>