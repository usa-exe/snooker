<?php
include 'db.php';
date_default_timezone_set('Asia/Karachi');

$session_id = 27; // Your problematic session

// Get session data
$stmt = $conn->prepare("SELECT * FROM snooker_sessions WHERE session_id = ?");
$stmt->bind_param("i", $session_id);
$stmt->execute();
$session = $stmt->get_result()->fetch_assoc();

echo "<h2>SESSION #$session_id TIME ANALYSIS</h2>";
echo "<pre>";
echo "Start Time: " . $session['start_time'] . "\n";
echo "End Time: " . $session['end_time'] . "\n";

// Multiple calculation methods
$start = new DateTime($session['start_time']);
$end = new DateTime($session['end_time']);

echo "\n=== PHP DateTime Calculation ===\n";
echo "Start: " . $start->format('Y-m-d H:i:s') . "\n";
echo "End: " . $end->format('Y-m-d H:i:s') . "\n";

$interval = $start->diff($end);
echo "Interval: " . $interval->format('%R%a days %H hours %I minutes %S seconds') . "\n";

// Direct timestamp calculation
$seconds = $end->getTimestamp() - $start->getTimestamp();
echo "\n=== Timestamp Calculation ===\n";
echo "Start timestamp: " . $start->getTimestamp() . "\n";
echo "End timestamp: " . $end->getTimestamp() . "\n";
echo "Seconds difference: $seconds\n";
echo "Minutes: " . floor($seconds / 60) . "\n";

// MySQL calculation
$time_stmt = $conn->prepare("
    SELECT 
        TIMESTAMPDIFF(SECOND, ?, ?) as seconds_diff,
        TIMESTAMPDIFF(MINUTE, ?, ?) as minutes_diff,
        TIMESTAMPDIFF(HOUR, ?, ?) as hours_diff
");
$time_stmt->bind_param("ssssss", 
    $session['start_time'], $session['end_time'],
    $session['start_time'], $session['end_time'],
    $session['start_time'], $session['end_time']
);
$time_stmt->execute();
$time_result = $time_stmt->get_result();
$time_row = $time_result->fetch_assoc();

echo "\n=== MySQL Calculation ===\n";
echo "Seconds: " . $time_row['seconds_diff'] . "\n";
echo "Minutes: " . $time_row['minutes_diff'] . "\n";
echo "Hours: " . $time_row['hours_diff'] . "\n";

echo "\n=== CURRENT SERVER TIME ===\n";
echo "Now: " . date('Y-m-d H:i:s') . "\n";
echo "Timezone: " . date_default_timezone_get() . "\n";

echo "</pre>";
?>