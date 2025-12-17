<?php
session_start();
include 'db.php';

$session_id = $_POST['session_id'] ?? 0;
$table_id = $_POST['table_id'] ?? 0;

if (!$session_id || !$table_id) {
    echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
    exit;
}

// Start transaction
$conn->begin_transaction();

try {
    // 1. Get session and table data - UPDATED WITH ALL YOUR COLUMNS
    $stmt = $conn->prepare("
        SELECT 
            s.*, 
            st.table_name, 
            st.rate_per_hour, 
            st.century_rate
        FROM snooker_sessions s
        JOIN snooker_tables st ON s.table_id = st.id
        WHERE s.session_id = ? AND s.status = 'Active'
    ");
    $stmt->bind_param("i", $session_id);
    $stmt->execute();
    $session = $stmt->get_result()->fetch_assoc();
    
    if (!$session) {
        throw new Exception('Active session not found');
    }
    
    // 2. Calculate end time and duration
    $end_time = date('Y-m-d H:i:s');
    $start_time = $session['start_time'];
    
    $start = new DateTime($start_time);
    $end = new DateTime($end_time);
    $interval = $start->diff($end);
    $total_minutes = ($interval->days * 24 * 60) + ($interval->h * 60) + $interval->i;
    $total_hours = $total_minutes / 60;
    
    // 3. Calculate table charge based on rate type
    $rate_type = $session['rate_type'];
    $booking_duration = $session['booking_duration'] ?? 1; // Get from database
    $century_minutes = $session['century_mode_minutes'] ?? 0; // Get from database
    
    if ($rate_type == 'Normal') {
        // Normal rate: charge per hour (based on actual minutes played)
        $table_charge = ($session['rate_per_hour'] / 60) * $total_minutes;
    } else {
        // Century rate: base hours + per-minute charge for century mode
        $base_hours = $booking_duration;
        $base_charge = $base_hours * $session['rate_per_hour'];
        
        // Calculate additional minutes (century mode minutes)
        $century_charge = $century_minutes * $session['century_rate'];
        
        $table_charge = $base_charge + $century_charge;
    }
    
    // Round to 2 decimal places
    $table_charge = round($table_charge, 2);
    
    // 4. Get items total
    $items_stmt = $conn->prepare("
        SELECT 
            item_name, 
            quantity, 
            price_per_unit, 
            (quantity * price_per_unit) AS total_item_price
        FROM session_items 
        WHERE session_id = ?
    ");
    $items_stmt->bind_param("i", $session_id);
    $items_stmt->execute();
    $items_result = $items_stmt->get_result();
    
    $items_list = [];
    $items_total = 0.00;
    while ($item = $items_result->fetch_assoc()) {
        $items_list[] = $item;
        $items_total += (float)$item['total_item_price'];
    }
    $items_stmt->close();
    
    // 5. Calculate final total
    $final_total = $table_charge + $items_total;
    
    // 6. Debug information
    error_log("=== BILL GENERATION DEBUG ===");
    error_log("Session ID: $session_id");
    error_log("Start Time: $start_time");
    error_log("End Time: $end_time");
    error_log("Total Minutes: $total_minutes");
    error_log("Rate Type: $rate_type");
    error_log("Booking Duration: $booking_duration hour(s)");
    error_log("Century Minutes: $century_minutes");
    error_log("Rate Per Hour: " . $session['rate_per_hour']);
    error_log("Century Rate: " . $session['century_rate']);
    error_log("Table Charge: $table_charge");
    error_log("Items Total: $items_total");
    error_log("Final Total: $final_total");
    error_log("Item Count: " . count($items_list));
    
    // 7. Update session as completed
    $update_stmt = $conn->prepare("
        UPDATE snooker_sessions 
        SET 
            end_time = ?, 
            total_time_minutes = ?,
            session_cost = ?,
            final_amount = ?,
            status = 'Completed'
        WHERE session_id = ?
    ");
    $update_stmt->bind_param("siddi", 
        $end_time, 
        $total_minutes, 
        $table_charge,    // session_cost = table charge only
        $final_total,     // final_amount = table charge + items
        $session_id
    );
    
    if (!$update_stmt->execute()) {
        throw new Exception('Failed to update session: ' . $conn->error);
    }
    $update_stmt->close();
    
    // 8. Free up the table
    $table_stmt = $conn->prepare("UPDATE snooker_tables SET status = 'Free' WHERE id = ?");
    $table_stmt->bind_param("i", $table_id);
    
    if (!$table_stmt->execute()) {
        throw new Exception('Failed to free table: ' . $conn->error);
    }
    $table_stmt->close();
    
    // Commit transaction
    $conn->commit();
    
    // 9. Return comprehensive bill data
    echo json_encode([
        'success' => true,
        'message' => 'Bill generated successfully!',
        'bill_data' => [
            'session_id' => $session_id,
            'table_name' => $session['table_name'],
            'start_time' => $start_time,
            'end_time' => $end_time,
            'total_minutes' => $total_minutes,
            'total_hours' => round($total_hours, 2),
            'rate_type' => $rate_type,
            'rate_per_hour' => (float)$session['rate_per_hour'],
            'century_rate' => (float)$session['century_rate'],
            'booking_duration' => (int)$booking_duration,
            'century_minutes' => (int)$century_minutes,
            'table_charge' => (float)$table_charge,
            'items_total' => (float)$items_total,
            'final_total' => (float)$final_total,
            'items_list' => $items_list,
            'item_count' => count($items_list),
            'per_minute_rate' => round($session['rate_per_hour'] / 60, 2)
        ],
        'redirect' => true
    ]);
    
} catch (Exception $e) {
    // Rollback on error
    $conn->rollback();
    error_log("Bill Generation Error: " . $e->getMessage());
    echo json_encode([
        'success' => false, 
        'message' => 'Error: ' . $e->getMessage(),
        'debug' => [
            'session_id' => $session_id,
            'table_id' => $table_id
        ]
    ]);
}

$conn->close();
?>