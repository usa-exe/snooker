<?php
include 'db.php';

// Check table structure
echo "<h2>Checking snooker_sessions table structure</h2>";
$result = $conn->query("DESCRIBE snooker_sessions");
while($row = $result->fetch_assoc()) {
    echo $row['Field'] . " - " . $row['Type'] . "<br>";
}

// Check sample session data
echo "<hr><h2>Sample Session Data</h2>";
$sample = $conn->query("
    SELECT 
        session_id,
        table_id,
        start_time,
        end_time,
        total_time_minutes,
        rate_type,
        session_cost,
        final_amount,
        booking_duration,
        century_mode_minutes
    FROM snooker_sessions 
    WHERE status = 'Completed'
    ORDER BY end_time DESC 
    LIMIT 5
");

while($row = $sample->fetch_assoc()) {
    echo "Session ID: " . $row['session_id'] . "<br>";
    echo "Table ID: " . $row['table_id'] . "<br>";
    echo "Duration: " . $row['total_time_minutes'] . " minutes<br>";
    echo "Rate Type: " . $row['rate_type'] . "<br>";
    echo "Booking Duration: " . $row['booking_duration'] . " hours<br>";
    echo "Century Minutes: " . ($row['century_mode_minutes'] ?? 0) . "<br>";
    echo "Session Cost: " . $row['session_cost'] . " PKR<br>";
    echo "Final Amount: " . $row['final_amount'] . " PKR<br>";
    echo "Difference: " . ($row['final_amount'] - $row['session_cost']) . " PKR<br>";
    echo "<hr>";
}
?>