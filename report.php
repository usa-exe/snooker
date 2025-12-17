<?php
session_start();
include 'db.php'; 

// Basic session check
if (!isset($_SESSION['admin_name'])) {
    $_SESSION['admin_name'] = "SAEED GUEST"; 
}

// --- 1. Determine Report Scope ---
$report_type = $_GET['type'] ?? 'daily'; // Default to daily
$date_param = $_GET['date'] ?? date('Y-m-d'); // Default to current date

$report_title = ($report_type == 'monthly') ? 'Monthly Financial Report' : 'Daily Financial Report';
$date_display = '';
$sql_date_condition = '';
$sql_bind_type = '';
$sql_bind_param = '';

if ($report_type == 'monthly') {
    // For monthly report (YYYY-MM)
    if (!preg_match('/^\d{4}-\d{2}$/', $date_param)) {
        $date_param = date('Y-m');
    }
    $date_display = date('F Y', strtotime($date_param . '-01'));
    $sql_date_condition = "DATE_FORMAT(end_time, '%Y-%m') = ?";
    $sql_bind_type = 's';
    $sql_bind_param = $date_param;
    $expense_date_condition = "DATE_FORMAT(expanses_date, '%Y-%m') = ?";
    
} elseif($report_type == 'daily') { 
    // For daily report (YYYY-MM-DD)
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_param)) {
        $date_param = date('Y-m-d');
    }
    $date_display = date('D, d F Y', strtotime($date_param));
    $sql_date_condition = "DATE(end_time) = ?";
    $sql_bind_type = 's';
    $sql_bind_param = $date_param;
    $expense_date_condition = "expanses_date = ?";
}
 
// --- 2. Fetch Core Financial Data ---
$total_income = 0.00;
$total_expenses = 0.00;
$total_sessions = 0;
$real_data_exists = false;

// A. Fetch Total Income (from completed snooker sessions)
$stmt_income = $conn->prepare("
    SELECT COUNT(*) as total_sessions, SUM(session_cost) AS total_income 
    FROM snooker_sessions 
    WHERE status = 'Completed' AND $sql_date_condition
");
if ($stmt_income) {
    $stmt_income->bind_param($sql_bind_type, $sql_bind_param);
    $stmt_income->execute();
    $income_result = $stmt_income->get_result()->fetch_assoc();
    $total_income = $income_result['total_income'] ?? 0.00;
    $total_sessions = $income_result['total_sessions'] ?? 0;
    $stmt_income->close();
    
    if ($total_sessions > 0) {
        $real_data_exists = true;
    }
}

// B. Fetch Total Expenses with Category Names
$total_expenses = 0.00;
$expense_categories = [];
$total_expenses_overall = 0.00; // NEW: For overall total

// Check if expanses table exists
$check_expanses = $conn->query("SHOW TABLES LIKE 'expanses'");
if ($check_expanses->num_rows > 0) {
    // NEW: First, get OVERALL total expenses (all time)
    $overall_query = "SELECT SUM(amount) as total_overall FROM expanses";
    $overall_result = $conn->query($overall_query);
    if ($overall_result && $row = $overall_result->fetch_assoc()) {
        $total_expenses_overall = $row['total_overall'] ? (float)$row['total_overall'] : 0.00;
    }
    
    // Check if expanses_categories table exists
    $check_cat = $conn->query("SHOW TABLES LIKE 'expanses_categories'");
    
    if ($check_cat->num_rows > 0) {
        // Join with expanses_categories table to get category names
        $stmt_expenses = $conn->prepare("
            SELECT 
                ec.category_name,
                SUM(e.amount) as total_amount
            FROM expanses e
            LEFT JOIN expanses_categories ec ON e.category_id = ec.category_id
            WHERE $expense_date_condition
            GROUP BY e.category_id, ec.category_name
            ORDER BY total_amount DESC
        ");
    } else {
        // Use just the expanses table with category_id
        $stmt_expenses = $conn->prepare("
            SELECT 
                CONCAT('Category ', category_id) as category_name,
                SUM(amount) as total_amount
            FROM expanses 
            WHERE $expense_date_condition
            GROUP BY category_id
            ORDER BY total_amount DESC
        ");
    }
    
    if ($stmt_expenses) {
        $stmt_expenses->bind_param($sql_bind_type, $sql_bind_param);
        $stmt_expenses->execute();
        $expenses_result = $stmt_expenses->get_result();
        
        while ($row = $expenses_result->fetch_assoc()) {
            $expense_categories[] = [
                'category' => $row['category_name'],
                'total' => (float)$row['total_amount']
            ];
            $total_expenses += (float)$row['total_amount'];
        }
        $stmt_expenses->close();
    }
    
}

$total_profit = $total_income - $total_expenses;

// --- 3. Fetch Table Usage Data ---
$table_usage = [];
$chart_labels = [];
$chart_data = [];
$usage_chart_labels = [];
$usage_chart_data = [];

// Check if snooker_tables table exists
$check_tables = $conn->query("SHOW TABLES LIKE 'snooker_tables'");

if ($check_tables->num_rows > 0) {
    // Join with snooker_tables table
    $stmt_usage = $conn->prepare("
        SELECT 
            st.table_name,
            COALESCE(SUM(TIMESTAMPDIFF(MINUTE, ss.start_time, ss.end_time)), 0) AS total_minutes,
            COUNT(ss.session_id) as total_sessions,
            COALESCE(SUM(ss.session_cost), 0) AS table_income
        FROM snooker_sessions ss
        LEFT JOIN snooker_tables st ON ss.table_id = st.id
        WHERE ss.status = 'Completed' 
          AND $sql_date_condition
          AND st.table_name IS NOT NULL
        GROUP BY st.table_name
        ORDER BY table_income DESC
    ");
} else {
    // Get data from sessions only
    $stmt_usage = $conn->prepare("
        SELECT 
            CONCAT('Table ', table_id) as table_name,
            COALESCE(SUM(TIMESTAMPDIFF(MINUTE, start_time, end_time)), 0) AS total_minutes,
            COUNT(session_id) as total_sessions,
            COALESCE(SUM(session_cost), 0) AS table_income
        FROM snooker_sessions 
        WHERE status = 'Completed' 
          AND $sql_date_condition
        GROUP BY table_id
        ORDER BY table_income DESC
    ");
}

if ($stmt_usage) {
    $stmt_usage->bind_param($sql_bind_type, $sql_bind_param);
    $stmt_usage->execute();
    $usage_result = $stmt_usage->get_result();
    
    while ($row = $usage_result->fetch_assoc()) {
        // Skip NULL table names just in case
        if (empty($row['table_name'])) continue;

        $table_usage[] = $row;
        $chart_labels[] = $row['table_name'];
        $chart_data[] = (float)$row['table_income'];
        $usage_chart_labels[] = $row['table_name'];
        $usage_chart_data[] = (float)$row['total_sessions'];
    }
    $stmt_usage->close();
}

// --- 4. Fetch Peak Hours Data ---
date_default_timezone_set('Asia/Karachi');

$labels = [];
$data   = [];

if ($report_type === 'monthly') {
    // 🟢 MONTHLY - Show actual dates with sessions count
    $month = date('m', strtotime($date_param . '-01'));
    $year  = date('Y', strtotime($date_param . '-01'));

    $sql = "
    SELECT 
        DATE(start_time) AS session_date,
        COUNT(*) as session_count
    FROM snooker_sessions
    WHERE status='Completed'
      AND MONTH(start_time) = ?
      AND YEAR(start_time) = ?
    GROUP BY DATE(start_time)
    ORDER BY session_date
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ii", $month, $year);
    $stmt->execute();
    $result = $stmt->get_result();

    // Get all dates in the month
    $days_in_month = cal_days_in_month(CAL_GREGORIAN, $month, $year);
    $temp = [];
    
    // Initialize all dates
    for ($i = 1; $i <= $days_in_month; $i++) {
        $date_str = sprintf('%04d-%02d-%02d', $year, $month, $i);
        $temp[$date_str] = 0;
    }

    // Fill with actual data
    while ($row = $result->fetch_assoc()) {
        $temp[$row['session_date']] = (int)$row['session_count'];
    }

    foreach ($temp as $date => $count) {
        // Format: "21 Nov" instead of "Day 21"
        $labels[] = date('d M', strtotime($date));
        $data[]   = $count;
    }
    $stmt->close();

} else {
    // 🔵 DAILY - Show actual hourly distribution with proper time slots
    $sql = "
    SELECT 
        DATE_FORMAT(start_time, '%H:00') AS hour_slot,
        COUNT(*) as session_count,
        HOUR(start_time) as hour_num
    FROM snooker_sessions
    WHERE status='Completed'
      AND DATE(start_time) = ?
    GROUP BY HOUR(start_time)
    ORDER BY hour_num
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("s", $date_param);
    $stmt->execute();
    $result = $stmt->get_result();

    // Create array for 24 hours
    $hourly_data = [];
    for ($h = 0; $h < 24; $h++) {
        $hourly_data[$h] = [
            '24h' => sprintf('%02d:00', $h),
            '12h' => '',
            'count' => 0
        ];
    }

    // Fill with actual data
    while ($row = $result->fetch_assoc()) {
        $hour = (int)$row['hour_num'];
        $hourly_data[$hour]['count'] = (int)$row['session_count'];
    }

    // Convert to 12-hour format for display
    foreach ($hourly_data as $h => $hour_data) {
        if ($h == 0) {
            $hourly_data[$h]['12h'] = "12 AM";
        } elseif ($h < 12) {
            $hourly_data[$h]['12h'] = $h . " AM";
        } elseif ($h == 12) {
            $hourly_data[$h]['12h'] = "12 PM";
        } else {
            $hourly_data[$h]['12h'] = ($h - 12) . " PM";
        }
        
        $labels[] = $hourly_data[$h]['12h'] . " (" . $hourly_data[$h]['24h'] . ")";
        $data[]   = $hourly_data[$h]['count'];
    }
    $stmt->close();
}

// Clear arrays first for peak hours
$peak_hours = [];
$peak_hour_labels = $labels;
$peak_hour_data = $data;
// Debug output to see what data we're getting
echo "<!-- DEBUG: Report Type: $report_type -->\n";
echo "<!-- DEBUG: Date Param: $date_param -->\n";
echo "<!-- DEBUG: Labels: " . implode(', ', $labels) . " -->\n";
echo "<!-- DEBUG: Data: " . implode(', ', $data) . " -->\n";
echo "<!-- DEBUG: Total Sessions: " . array_sum($data) . " -->\n";
// --- 5. Fetch Top Selling Items (FIXED - NO DUPLICATES) ---
$top_items = [];
$top_item_labels = [];
$top_item_data = [];

// Check if session_items table exists
$check_items = $conn->query("SHOW TABLES LIKE 'session_items'");
if ($check_items->num_rows > 0) {
    // SINGLE CLEAN QUERY - no duplicates
    $stmt_items = $conn->prepare("
        SELECT 
            si.item_name,
            SUM(si.quantity) as total_quantity,
            SUM(si.quantity * si.price_per_unit) as total_revenue
        FROM session_items si
        JOIN snooker_sessions ss ON si.session_id = ss.session_id
        WHERE ss.status = 'Completed' 
          AND $sql_date_condition
        GROUP BY si.item_name
        ORDER BY total_revenue DESC
        LIMIT 5
    ");
    
    if ($stmt_items) {
        $stmt_items->bind_param($sql_bind_type, $sql_bind_param);
        if ($stmt_items->execute()) {
            $items_result = $stmt_items->get_result();
            
            // Track item names to prevent duplicates
            $processed_items = [];
            
            while($row = $items_result->fetch_assoc()) {
                // Only add if not already processed
                if (!in_array($row['item_name'], $processed_items)) {
                    $top_items[] = [
                        'item_name' => $row['item_name'],
                        'total_quantity' => (int)$row['total_quantity'],
                        'total_revenue' => (float)$row['total_revenue']
                    ];
                    $top_item_labels[] = $row['item_name'];
                    $top_item_data[] = (float)$row['total_revenue'];
                    $processed_items[] = $row['item_name'];
                }
            }
            
            // If no items found, leave arrays empty
            if (empty($top_items)) {
                $top_items = [];
                $top_item_labels = [];
                $top_item_data = [];
            }
        }
        $stmt_items->close();
    }
}

// If no items found in database and no real data exists, show sample data
if (empty($top_items) && !$real_data_exists) {
    $sample_items = ['Coke', 'Water', 'Chips', 'Coffee', 'Snickers'];
    $sample_item_sales = [450, 300, 280, 200, 180];
    
    foreach($sample_items as $index => $item) {
        $top_items[] = [
            'item_name' => $item,
            'total_quantity' => ceil($sample_item_sales[$index] / 50),
            'total_revenue' => $sample_item_sales[$index]
        ];
        $top_item_labels[] = $item;
        $top_item_data[] = $sample_item_sales[$index];
    }
}

// --- 6. Fetch Inventory Status Counts ---
$in_stock_count = 0;
$low_stock_count = 0;

// Use products table since it has stock_quantity
$check_products = $conn->query("SHOW TABLES LIKE 'products'");
if ($check_products->num_rows > 0) {
    // Check if products table has the needed columns
    $col_check = $conn->query("SHOW COLUMNS FROM products");
    $has_stock = false;
    $has_alert = false;
    
    while($col = $col_check->fetch_assoc()) {
        if ($col['Field'] == 'stock_quantity') $has_stock = true;
        if ($col['Field'] == 'alert_quantity') $has_alert = true;
    }
    
    if ($has_stock) {
        // Get total count of products
        $total_result = $conn->query("SELECT COUNT(*) as total_count FROM products WHERE is_active = 1");
        $total_data = $total_result->fetch_assoc();
        $total_products = $total_data['total_count'];
        
        // Count in-stock products (stock_quantity > alert_quantity)
        $in_stock_result = $conn->query("
            SELECT COUNT(*) as in_stock_count 
            FROM products 
            WHERE is_active = 1 
            AND stock_quantity > COALESCE(alert_quantity, 10)
        ");
        $in_stock_data = $in_stock_result->fetch_assoc();
        $in_stock_count = $in_stock_data['in_stock_count'];
        
        // Count low-stock products (stock_quantity <= alert_quantity)
        $low_stock_result = $conn->query("
            SELECT COUNT(*) as low_stock_count 
            FROM products 
            WHERE is_active = 1 
            AND stock_quantity <= COALESCE(alert_quantity, 10)
        ");
        $low_stock_data = $low_stock_result->fetch_assoc();
        $low_stock_count = $low_stock_data['low_stock_count'];
    }
}

// --- 7. Fetch Product Performance ---
$product_performance = [];
$check_products = $conn->query("SHOW TABLES LIKE 'products'");
if ($check_products->num_rows > 0) {
    $stmt_products = $conn->prepare("
        SELECT 
            p.name as product_name,
            p.selling_price,
            p.stock_quantity,
            p.category,
            COALESCE(SUM(si.quantity), 0) as total_sold,
            COALESCE(SUM(si.quantity * si.price_per_unit), 0) as total_revenue
        FROM products p
        LEFT JOIN session_items si ON p.name = si.item_name
        LEFT JOIN snooker_sessions ss ON si.session_id = ss.session_id
            AND ss.status = 'Completed' 
            AND $sql_date_condition
        WHERE p.is_active = 1
        GROUP BY p.product_id, p.name, p.selling_price, p.stock_quantity, p.category
        ORDER BY total_revenue DESC, total_sold DESC
        LIMIT 10
    ");
    
    if ($stmt_products) {
        $stmt_products->bind_param($sql_bind_type, $sql_bind_param);
        $stmt_products->execute();
        $products_result = $stmt_products->get_result();
        while($row = $products_result->fetch_assoc()) {
            $product_performance[] = $row;
        }
        $stmt_products->close();
    }
}

// --- 8. Fetch Monthly Booking Statistics ---
$booking_stats = [
    'total_bookings' => 0,
    'confirmed_bookings' => 0,
    'cancelled_bookings' => 0
];

$check_bookings = $conn->query("SHOW TABLES LIKE 'snooker_bookings'");
if ($check_bookings->num_rows > 0) {
    
    if ($report_type == 'monthly') {
        // For monthly report: get stats for the entire month
        $year_month = $date_param; // Format: YYYY-MM
        $start_date = $year_month . '-01';
        $end_date = date('Y-m-t', strtotime($start_date)); // Last day of month
        
        $stmt_bookings = $conn->prepare("
            SELECT 
                COUNT(*) as total_bookings,
                SUM(CASE WHEN status = 'Confirmed' THEN 1 ELSE 0 END) as confirmed_bookings,
                SUM(CASE WHEN status = 'Cancelled' OR status = 'Canceled' THEN 1 ELSE 0 END) as cancelled_bookings
            FROM snooker_bookings 
            WHERE booking_date BETWEEN ? AND ?
        ");
        
        if ($stmt_bookings) {
            $stmt_bookings->bind_param('ss', $start_date, $end_date);
            $stmt_bookings->execute();
            $booking_stats_result = $stmt_bookings->get_result();
            $fetched_stats = $booking_stats_result->fetch_assoc();
            
            if ($fetched_stats) {
                $booking_stats = array_merge($booking_stats, $fetched_stats);
                
                // Convert NULL values to 0
                foreach ($booking_stats as $key => $value) {
                    if ($value === null) {
                        $booking_stats[$key] = 0;
                    }
                }
            }
            
            $stmt_bookings->close();

        }
    } else {
        // For daily report
        $daily_param = $date_param;
        
        $stmt_bookings = $conn->prepare("
            SELECT 
                COUNT(*) as total_bookings,
                SUM(CASE WHEN status = 'Confirmed' THEN 1 ELSE 0 END) as confirmed_bookings,
                SUM(CASE WHEN status = 'Cancelled' OR status = 'Canceled' THEN 1 ELSE 0 END) as cancelled_bookings
            FROM snooker_bookings 
            WHERE booking_date = ?
        ");
        
        if ($stmt_bookings) {
            $stmt_bookings->bind_param('s', $daily_param);
            $stmt_bookings->execute();
            $booking_stats_result = $stmt_bookings->get_result();
            $fetched_stats = $booking_stats_result->fetch_assoc();
            
            if ($fetched_stats) {
                $booking_stats = array_merge($booking_stats, $fetched_stats);
            }
            
            $stmt_bookings->close();
        }
    }
}
    
// --- 9. Fetch POS Sales Data ---
$pos_sales = [
    'total_transactions' => 0,
    'pos_revenue' => 0.00,
    'avg_transaction' => 0.00
];

$check_pos = $conn->query("SHOW TABLES LIKE 'sales_transactions'");
if ($check_pos->num_rows > 0) {
    
    if ($report_type == 'monthly') {
        // For monthly report: get stats for the entire month
        $year_month = $date_param; // Format: YYYY-MM
        $start_date = $year_month . '-01';
        $end_date = date('Y-m-t', strtotime($start_date)); // Last day of month
        
        $stmt_pos = $conn->prepare("
            SELECT 
                COUNT(*) as total_transactions,
                COALESCE(SUM(total_amount), 0) as pos_revenue,
                COALESCE(AVG(total_amount), 0) as avg_transaction
            FROM sales_transactions 
            WHERE DATE(transaction_date) BETWEEN ? AND ?
        ");
        
        if ($stmt_pos) {
            $stmt_pos->bind_param('ss', $start_date, $end_date);
            $stmt_pos->execute();
            $pos_result = $stmt_pos->get_result();
            $fetched_data = $pos_result->fetch_assoc();
            
            if ($fetched_data) {
                $pos_sales = array_merge($pos_sales, $fetched_data);
            }
            
            $stmt_pos->close();
        }
    } else {
        // For daily report
        $daily_param = $date_param;
        
        $stmt_pos = $conn->prepare("
            SELECT 
                COUNT(*) as total_transactions,
                COALESCE(SUM(total_amount), 0) as pos_revenue,
                COALESCE(AVG(total_amount), 0) as avg_transaction
            FROM sales_transactions 
            WHERE DATE(transaction_date) = ?
        ");
        
        if ($stmt_pos) {
            $stmt_pos->bind_param('s', $daily_param);
            $stmt_pos->execute();
            $pos_result = $stmt_pos->get_result();
            $fetched_data = $pos_result->fetch_assoc();
            
            if ($fetched_data) {
                $pos_sales = array_merge($pos_sales, $fetched_data);
            }
            
            $stmt_pos->close();
        }
    }
}

// --- 10. Fetch Purchase Costs ---
$purchase_costs = [];
$check_purchases = $conn->query("SHOW TABLES LIKE 'stock_purchases'");
if ($check_purchases->num_rows > 0) {
    $stmt_purchases = $conn->prepare("
        SELECT 
            COUNT(*) as total_purchases,
            SUM(quantity_bought * price_per_unit) as total_purchase_cost,
            SUM(quantity_bought) as total_items_purchased
        FROM stock_purchases 
        WHERE DATE(purchase_date) = ?
    ");
    
    if ($stmt_purchases) {
        $daily_param = ($report_type == 'monthly') ? $date_param . '-01' : $date_param;
        $stmt_purchases->bind_param('s', $daily_param);
        $stmt_purchases->execute();
        $purchases_result = $stmt_purchases->get_result();
        $purchase_costs = $purchases_result->fetch_assoc() ?? [];
        $stmt_purchases->close();
    }
}

// --- 11. Fetch User/Staff Performance ---
$staff_performance = [];
$check_users = $conn->query("SHOW TABLES LIKE 'users'");
if ($check_users->num_rows > 0) {
    // Try to join with sessions, fall back to just users if join fails
    try {
        $stmt_staff = $conn->prepare("
            SELECT 
                u.username,
                u.name,
                u.role,
                COUNT(ss.session_id) as sessions_handled,
                COALESCE(SUM(ss.session_cost), 0) as revenue_generated
            FROM users u
            LEFT JOIN snooker_sessions ss ON 
                (u.id = ss.staff_id OR 
                 u.id = ss.user_id OR 
                 u.id = ss.created_by OR 
                 u.id = ss.admin_id)
                AND ss.status = 'Completed' 
                AND $sql_date_condition
            WHERE u.role IN ('Admin', 'Cashier', 'Staff')
            GROUP BY u.id, u.username, u.name, u.role
            ORDER BY revenue_generated DESC
            LIMIT 5
        ");
        
        if ($stmt_staff) {
            $stmt_staff->bind_param($sql_bind_type, $sql_bind_param);
            $stmt_staff->execute();
            $staff_result = $stmt_staff->get_result();
            while($row = $staff_result->fetch_assoc()) {
                $staff_performance[] = $row;
            }
            $stmt_staff->close();
        }
    } catch (Exception $e) {
        // If join fails, just get active staff users
        $stmt_users = $conn->prepare("
            SELECT 
                username,
                name,
                role,
                0 as sessions_handled,
                0 as revenue_generated
            FROM users 
            WHERE role IN ('Admin', 'Cashier', 'Staff') 
                AND status = 'Active'
            ORDER BY name ASC
            LIMIT 5
        ");
        
        if ($stmt_users) {
            $stmt_users->execute();
            $users_result = $stmt_users->get_result();
            while($row = $users_result->fetch_assoc()) {
                $staff_performance[] = $row;
            }
            $stmt_users->close();
        }
    }
}

// --- 12. Add Sample Data if No Real Data Exists ---
if (!$real_data_exists) {
    // Check if snooker_tables table has any active tables
    $check_tables = $conn->query("SELECT COUNT(*) as table_count FROM snooker_tables WHERE is_active = 1");
    $table_count_result = $check_tables->fetch_assoc();
    $table_count = $table_count_result['table_count'] ?? 0;
    
    // If no active tables exist, create sample tables first
    if ($table_count == 0) {
        // Create sample tables
        $sample_tables_data = [
            ['Table 1', 200.00, 50.00],
            ['Table 2', 180.00, 45.00],
            ['Table 3', 220.00, 55.00],
            ['Table 4', 190.00, 48.00],
            ['Table 5', 210.00, 52.00]
        ];
        
        $insert_stmt = $conn->prepare("INSERT INTO snooker_tables (table_name, rate_per_hour, century_rate, status) VALUES (?, ?, ?, 'Free')");
        
        foreach ($sample_tables_data as $table_data) {
            $insert_stmt->bind_param("sdd", $table_data[0], $table_data[1], $table_data[2]);
            $insert_stmt->execute();
        }
        $insert_stmt->close();
    }
}
    
// Now check for table usage data again
if (empty($table_usage)) {
    $query = "
    SELECT 
        st.id,
        st.table_name,
        COUNT(ss.session_id) as total_sessions,
        COALESCE(SUM(
            CASE 
                WHEN ss.end_time IS NOT NULL AND ss.start_time IS NOT NULL 
                THEN TIMESTAMPDIFF(MINUTE, ss.start_time, ss.end_time)
                ELSE 0 
            END
        ), 0) as total_minutes,
        COALESCE(SUM(ss.final_amount), 0) as table_income
    FROM snooker_tables st
    LEFT JOIN snooker_sessions ss ON st.id = ss.table_id 
        AND ss.status = 'Completed'
        AND $sql_date_condition
    WHERE st.is_active = 1
    GROUP BY st.id, st.table_name
    ORDER BY st.id
";

$stmt = $conn->prepare($query);
if ($stmt) {
    $stmt->bind_param($sql_bind_type, $sql_bind_param);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $table_usage[] = [
                'table_name' => $row['table_name'],
                'total_minutes' => (int)$row['total_minutes'],
                'total_sessions' => (int)$row['total_sessions'],
                'table_income' => (float)$row['table_income']
            ];
            $chart_labels[] = $row['table_name'];
            $chart_data[] = (float)$row['table_income'];
            $usage_chart_labels[] = $row['table_name'];
            $usage_chart_data[] = (int)$row['total_sessions'];
        }
        $stmt->close();
    } else {
        // If no data found, show empty state or fetch just table names
        $tables_stmt = $conn->query("SELECT table_name FROM snooker_tables
         WHERE is_active = 1 ORDER BY id");
        $db_tables = [];
        while ($row = $tables_stmt->fetch_assoc()) {
            $db_tables[] = $row['table_name'];
        }
        $tables_stmt->close();
        
        // Initialize with zero values for tables without sessions
        foreach($db_tables as $table_name) {
            $table_usage[] = [
                'table_name' => $table_name,
                'total_minutes' => 0,
                'total_sessions' => 0,
                'table_income' => 0.00
            ];
            $chart_labels[] = $table_name;
            $chart_data[] = 0;
            $usage_chart_labels[] = $table_name;
            $usage_chart_data[] = 0;
        }
    }
} else {
    // If statement fails, just get table names
    $tables_stmt = $conn->query("SELECT table_name FROM snooker_tables WHERE is_active = 1 ORDER BY id");
    $db_tables = [];
    while ($row = $tables_stmt->fetch_assoc()) {
        $db_tables[] = $row['table_name'];
    }
    $tables_stmt->close();
    
    foreach($db_tables as $table_name) {
        $table_usage[] = [
            'table_name' => $table_name,
            'total_minutes' => 0,
            'total_sessions' => 0,
            'table_income' => 0.00
        ];
        $chart_labels[] = $table_name;
        $chart_data[] = 0;
        $usage_chart_labels[] = $table_name;
        $usage_chart_data[] = 0;
    }
}
    // Clear arrays first
    $table_usage = [];
    $chart_labels = [];
    $chart_data = [];
    $usage_chart_labels = [];
    $usage_chart_data = [];
    
    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $table_usage[] = [
                'table_name' => $row['table_name'],
                'total_minutes' => (int)$row['total_minutes'],
                'total_sessions' => (int)$row['total_sessions'],
                'table_income' => (float)$row['table_income']
            ];
            $chart_labels[] = $row['table_name'];
            $chart_data[] = (float)$row['table_income'];
            $usage_chart_labels[] = $row['table_name'];
            $usage_chart_data[] = (int)$row['total_sessions'];
        }
        $result->close();
    } else {
        // If no data found, show empty state or fetch just table names
        $tables_stmt = $conn->query("SELECT table_name FROM snooker_tables WHERE is_active = 1 ORDER BY id");
        $db_tables = [];
        while ($row = $tables_stmt->fetch_assoc()) {
            $db_tables[] = $row['table_name'];
        }
        $tables_stmt->close();
        
        // Initialize with zero values for tables without sessions
        foreach($db_tables as $table_name) {
            $table_usage[] = [
                'table_name' => $table_name,
                'total_minutes' => 0,
                'total_sessions' => 0,
                'table_income' => 0.00
            ];
            $chart_labels[] = $table_name;
            $chart_data[] = 0;
            $usage_chart_labels[] = $table_name;
            $usage_chart_data[] = 0;
        }
    }
}
    
// Clear arrays first for peak hours
$peak_hours = [];
$peak_hour_labels = $labels;
$peak_hour_data = $data;

// Helper function to format minutes
function format_minutes($minutes) {
    if ($minutes === null || $minutes <= 0) return '0 hrs';
    $total_hours = floor($minutes / 60);
    $remaining_minutes = $minutes % 60;
    
    $output = '';
    if ($total_hours > 0) {
        $output .= $total_hours . ' hr' . ($total_hours > 1 ? 's' : '');
    }
    if ($remaining_minutes > 0) {
        $output .= ($total_hours > 0 ? ' ' : '') . $remaining_minutes . ' min';
    }
    return trim($output) ?: '0 min';
}


// Convert to JSON for JavaScript
$json_labels = json_encode($chart_labels);
$json_data = json_encode($chart_data);
$json_usage_labels = json_encode($usage_chart_labels);
$json_usage_data = json_encode($usage_chart_data);
$json_peak_labels = json_encode($peak_hour_labels);
$json_peak_data = json_encode($peak_hour_data);
$json_item_labels = json_encode($top_item_labels);
$json_item_data = json_encode($top_item_data);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo $report_title; ?> | Snooker Club Reports</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script src="https://cdn.tailwindcss.com"></script>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        'snooker-green': '#183a34',
                        'snooker-light': '#2a4d45',
                        'snooker-accent': '#ffb703',
                        'snooker-bg': '#f3ffec',
                        'profit-green': '#10b981',
                        'expense-red': '#ef4444',
                        'income-blue': '#3b82f6',
                        'inventory-orange': '#f97316',
                        'booking-purple': '#8b5cf6',
                        'pos-teal': '#0d9488'
                    },
                    fontFamily: {
                        sans: ['Inter', 'sans-serif'],
                    },
                },
            },
        };
    </script>
    <style>
        .stat-card {
            transition: transform 0.3s ease, box-shadow 0.3s ease;
        }
        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
        }
        .chart-container {
            position: relative;
            height: 250px;
            width: 100%;
            background: white;
            border-radius: 0.75rem;
        }
        .progress-bar {
            height: 8px;
            border-radius: 4px;
            background: #e5e7eb;
            overflow: hidden;
        }
        .progress-fill {
            height: 100%;
            border-radius: 4px;
            transition: width 1s ease-in-out;
        }
        .table-row:hover {
            background-color: #f9fafb;
        }
        .scrollable-table {
            max-height: 400px;
            overflow-y: auto;
        }
    </style>
</head>
<body class="bg-blue-50 font-sans">
    
    <!-- Dashboard Container -->
    <div class="flex min-h-screen">
        
        <!-- Sidebar -->
        <?php include 'layout/sidebar.php'; ?>
        
        <!-- Main Content -->
        <main class="flex-1 ml-0 lg:ml-64 pt-20 p-6 main-content">
            
            <!-- Header -->
            <?php include "layout/header.php"; ?>
            
            <!-- Page Content -->
            <div class="space-y-6">
                
                <!-- Page Header -->
                <div class="bg-white rounded-xl shadow-md p-6 border-l-8 border-snooker-green">
                    <div class="flex flex-col md:flex-row md:items-center justify-between">
                        <div>
                            <h1 class="text-3xl font-bold text-gray-800">
                                <i class="fas fa-chart-line text-snooker-accent mr-2"></i>
                                  Comprehensive Reports 
                            </h1>
                           
                        </div>
                        <div class="flex items-center space-x-2 mt-4 md:mt-0">
                            <span class="px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-sm font-medium">
                                <i class="fas fa-user mr-1"></i>
                                <?php echo htmlspecialchars($_SESSION['admin_name']); ?>
                            </span>
                            <span class="px-3 py-1 bg-green-100 text-green-800 rounded-full text-sm font-medium">
                                <i class="far fa-calendar mr-1"></i>
                                <?php echo $report_type == 'monthly' ? 'Monthly' : 'Daily'; ?>
                            </span>
                            <span class="px-3 py-1 bg-purple-100 text-purple-800 rounded-full text-sm font-medium">
                                <i class="fas fa-database mr-1"></i>
                                All Tables
                            </span>
                        </div>
                    </div>
                </div>
                
                <!-- Report Type Selector -->
                <div class="bg-white rounded-xl shadow p-4">
                    <div class="flex flex-wrap justify-center gap-3">
                        <button onclick="navigateReport('daily')" 
                                class="px-6 py-3 rounded-lg font-semibold transition-all duration-300
                                <?php echo $report_type == 'daily' ? 'bg-snooker-green text-white shadow-lg' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'; ?>">
                            <i class="fas fa-sun mr-2"></i>Daily Report
                        </button>
                        <button onclick="navigateReport('monthly')" 
                                class="px-6 py-3 rounded-lg font-semibold transition-all duration-300
                                <?php echo $report_type == 'monthly' ? 'bg-snooker-green text-white shadow-lg' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'; ?>">
                            <i class="fas fa-calendar-alt mr-2"></i>Monthly Report
                        </button>
        <button onclick="showTablesUsage()" class="px-6 py-3 rounded-lg font-semibold bg-snooker-accent text-snooker-green">
    <i class="fas fa-table-tennis mr-2"></i>Tables Usage
</button>


                       <button class="px-6 py-3 rounded-lg font-semibold bg-gray-100 text-gray-700 hover:bg-gray-200" id="historicalDataBtn">
    <i class="fas fa-history mr-2"></i>Historical Data
</button>
                    </div>
                </div>
                
                <!-- Date Selector -->
                <div class="bg-white rounded-xl shadow-md p-6">
                    <form method="GET" class="flex flex-col md:flex-row items-center justify-between space-y-4 md:space-y-0 md:space-x-4">
                        <input type="hidden" name="type" value="<?php echo $report_type; ?>">
                        
                        <div class="w-full md:w-auto">
                            <h3 class="text-lg font-semibold text-gray-800 mb-2">
                                <i class="far fa-calendar-check mr-2 text-snooker-accent"></i>
                                View Report for:
                            </h3>
                            <div class="flex items-center space-x-3">
                                <input type="<?php echo $report_type == 'monthly' ? 'month' : 'date'; ?>" 
                                       name="date" id="date_input" 
                                       value="<?php echo htmlspecialchars($date_param); ?>" required
                                       class="px-4 py-3 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-snooker-accent focus:border-transparent w-full md:w-auto">
                                <button type="submit"
                                        class="px-6 py-3 bg-snooker-green text-white font-bold rounded-lg hover:bg-snooker-light transition shadow-md whitespace-nowrap">
                                    <i class="fas fa-eye mr-2"></i>View Report
                                </button>
                            </div>
                            <p class="text-sm text-gray-500 mt-2">
                                Currently viewing: <span class="font-semibold text-snooker-green"><?php echo $date_display; ?></span>
                            </p>
                        </div>
                        
                        <div class="text-right">
                            <p class="text-sm text-gray-600">Report Generated:</p>
                            <p class="text-lg font-bold text-gray-800">
                                <?php echo date('h:i A'); ?>
                            </p>
                        </div>
                    </form>
                </div>
                


                
                <!-- COMPREHENSIVE FINANCIAL SUMMARY CARDS -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                    
                    <!-- Income Card -->
                    <div class="stat-card bg-white rounded-xl shadow-md p-6 border-t-4 border-income-blue">
                        <div class="flex items-center justify-between mb-4">
                            <div class="p-3 bg-blue-50 rounded-lg">
                                <i class="fas fa-money-bill-wave text-income-blue text-2xl"></i>
                            </div>
                            <span class="px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-sm font-medium">
                                <?php echo $total_sessions; ?> sessions
                            </span>
                        </div>
                        <h3 class="text-lg font-semibold text-gray-600">Total Session Income</h3>
                        <p class="text-3xl font-bold text-income-blue mt-2">
                            PKR <?php echo number_format($total_income, 2); ?>
                        </p>
                        <div class="mt-4">
                            <div class="progress-bar">
                                <div class="progress-fill bg-income-blue" style="width: 100%"></div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- POS Sales Card -->
                    <div class="stat-card bg-white rounded-xl shadow-md p-6 border-t-4 border-pos-teal">
                        <div class="flex items-center justify-between mb-4">
                            <div class="p-3 bg-teal-50 rounded-lg">
                                <i class="fas fa-cash-register text-pos-teal text-2xl"></i>
                            </div>
                            <span class="px-3 py-1 bg-teal-100 text-teal-800 rounded-full text-sm font-medium">
                                <?php echo $pos_sales['total_transactions']  ?? 0; ?> transactions
                            </span>
                        </div>
                        <h3 class="text-lg font-semibold text-gray-600">POS Sales</h3>
                        <p class="text-3xl font-bold text-pos-teal mt-2">
                            PKR <?php echo number_format($pos_sales['pos_revenue'] ??  2); ?>
                        </p>
                        <div class="mt-4">
                            <div class="progress-bar">
                                <div class="progress-fill bg-pos-teal" style="width: 100%"></div>
                            </div>
                        </div>
                    </div>
                    
                   
                    <!-- Profit Card -->
                    <div class="stat-card bg-white rounded-xl shadow-md p-6 border-t-4 border-profit-green">
                        <div class="flex items-center justify-between mb-4">
                            <div class="p-3 bg-green-50 rounded-lg">
                                <i class="fas fa-chart-line text-profit-green text-2xl"></i>
                            </div>
                            <?php if($total_profit >= 0): ?>
                                <span class="px-3 py-1 bg-green-100 text-green-800 rounded-full text-sm font-medium">
                                    <i class="fas fa-arrow-up mr-1"></i>Profit
                                </span>
                            <?php else: ?>
                                <span class="px-3 py-1 bg-yellow-100 text-yellow-800 rounded-full text-sm font-medium">
                                    <i class="fas fa-arrow-down mr-1"></i>Loss
                                </span>
                            <?php endif; ?>
                        </div>
                        <h3 class="text-lg font-semibold text-gray-600">Net Profit</h3>
                        <p class="text-3xl font-bold <?php echo $total_profit >= 0 ? 'text-profit-green' : 'text-yellow-600'; ?> mt-2">
                            PKR <?php echo number_format($total_profit, 2); ?>
                        </p>
                        <div class="mt-4">
                            <div class="progress-bar">
                                <div class="progress-fill <?php echo $total_profit >= 0 ? 'bg-profit-green' : 'bg-yellow-500'; ?>" 
                                     style="width: <?php echo $total_income > 0 ? min(100, (abs($total_profit) / $total_income) * 100) : 0; ?>%"></div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- ADDITIONAL METRICS ROW -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">

                 <!-- Expenses Card -->
                    <div class="stat-card bg-white rounded-xl shadow-md p-6 border-t-4 border-expense-red">
                        <div class="flex items-center justify-between mb-4">
                            <div class="p-3 bg-red-50 rounded-lg">
                                <i class="fas fa-receipt text-expense-red text-2xl"></i>
                            </div>
                            <span class="px-3 py-1 bg-red-100 text-red-800 rounded-full text-sm font-medium">
                                <?php echo COUNT($expense_categories); ?> categories
                            </span>
                        </div>
                        <h3 class="text-lg font-semibold text-gray-600">Total Expenses</h3>
                        <p class="text-3xl font-bold text-expense-red mt-2">
                            PKR <?php echo number_format($total_expenses, 2); ?>
                        </p>
                        <div class="mt-4">
                            <div class="progress-bar">
                                <div class="progress-fill bg-expense-red" 
                                     style="width: <?php echo $total_income > 0 ? min(100, ($total_expenses / $total_income) * 100) : 0; ?>%"></div>
                            </div>
                        </div>
                    </div>
                    
                    
                    <!-- Booking Statistics -->
                    <div class="stat-card bg-white rounded-xl shadow-md p-6 border-t-4 border-booking-purple">
                        <div class="flex items-center justify-between mb-4">
                            <div class="p-3 bg-purple-50 rounded-lg">
                                <i class="fas fa-calendar-check text-booking-purple text-2xl"></i>
                            </div>
                            <span class="px-3 py-1 bg-purple-100 text-purple-800 rounded-full text-sm font-medium">
                                Bookings
                            </span>
                        </div>
                        <h3 class="text-lg font-semibold text-gray-600">Booking Stats</h3>
                        <p class="text-2xl font-bold text-booking-purple mt-2">
                            <?php echo $booking_stats['confirmed_bookings'] ?? 0; ?> Confirmed
                        </p>
                        <p class="text-sm text-gray-600 mt-1">
                            Total: <?php echo  $booking_stats['total_bookings'] ?? 0; ?> | 
                            Cancelled: <?php echo $booking_stats['cancelled_bookings'] ?? 0; ?>
                        </p>
                    </div>
                    
                 <!-- Purchase Costs Card -->

<div class="stat-card bg-white rounded-xl shadow-md p-6 border-t-4 border-inventory-orange">
    <div class="flex items-center justify-between mb-4">
        <div class="p-3 bg-orange-50 rounded-lg">
            <i class="fas fa-boxes text-inventory-orange text-2xl"></i>
        </div>
        <button onclick="openInventoryModal()" class="text-gray-400 hover:text-gray-600 transition-colors">
            <i class="fas fa-eye text-lg"></i>
        </button>
    </div>
    
    <h3 class="text-lg font-semibold text-gray-600 mb-4">Inventory Status</h3>
    
    <div class="grid grid-cols-2 gap-4">
        <!-- In Stock Option -->
        <div class="text-center p-3 border rounded-lg hover:bg-gray-50 transition-colors cursor-pointer" onclick="openInventoryModal()">
            <p class="text-2xl font-bold text-green-600"><?php echo $in_stock_count; ?></p>
            <p class="text-sm text-gray-600 mt-1">In Stock</p>
        </div>
        
        <!-- Low Stock Option -->
        <div class="text-center p-3 border rounded-lg hover:bg-gray-50 transition-colors cursor-pointer" onclick="openInventoryModal()">
            <p class="text-2xl font-bold text-red-600"><?php echo $low_stock_count; ?></p>
            <p class="text-sm text-gray-600 mt-1">Low Stock</p>
        </div>
    </div>
</div>
                    
                  
                </div>
                
                <!-- Charts Row -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <!-- Table Income Chart -->
                    <div class="bg-white rounded-xl shadow-md p-6">
                        <div class="flex items-center justify-between mb-6">
                            <h3 class="text-xl font-bold text-gray-800">
                                <i class="fas fa-chart-bar text-snooker-accent mr-2"></i>
                                Table Income Distribution
                            </h3>
                            <div class="flex space-x-2">
                                <span class="px-3 py-1 bg-red-100 text-green-800 rounded-full text-sm">
                                    Total: PKR <?php echo number_format(array_sum($chart_data), 2); ?>
                                </span>
                            </div>
                        </div>
                        <div class="chart-container">
                            <canvas id="tableIncomeChart"></canvas>
                        </div>
                        <p class="text-sm text-gray-500 mt-4 text-center">
                            Income generated by each table for <?php echo $date_display; ?>
                        </p>
                    </div>
                    
                    <!-- Table Usage Pie Chart -->
                    <div class="bg-white rounded-xl shadow-md p-6">
                        <div class="flex items-center justify-between mb-6">
                            <h3 class="text-xl font-bold text-gray-800">
                                <i class="fas fa-chart-pie text-snooker-accent mr-2"></i>
                                Table Sessions Distribution
                            </h3>
                            <div class="flex space-x-2">
                                <span class="px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-sm">
                                    Total: <?php echo array_sum($usage_chart_data); ?> sessions
                                </span>
                            </div>
                        </div>
                        <div class="chart-container">
                            <canvas id="tableUsageChart"></canvas>
                        </div>
                        <p class="text-sm text-gray-500 mt-4 text-center">
                            Number of sessions per table for <?php echo $date_display; ?>
                        </p>
                    </div>
                </div>
                
                <!-- Additional Charts Row -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
<!-- Peak Hours Chart -->
<div class="bg-white rounded-xl shadow-md p-6">
    <div class="flex items-center justify-between mb-6">
        <h3 class="text-xl font-bold text-gray-800">
            <i class="fas fa-clock text-snooker-accent mr-2"></i>
            <?php echo $report_type == 'monthly' ? 'Daily Sessions Trend' : 'Hourly Sessions Distribution'; ?>
        </h3>
        <div class="flex space-x-2">
            <span class="px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-sm">
                <?php 
                // Calculate total sessions for this period
                $total_sessions_period = array_sum($peak_hour_data);
                
                if ($total_sessions_period > 0) {
                    if ($report_type == 'monthly') {
                        $busiest = max($peak_hour_data);
                        $busiest_index = array_search($busiest, $peak_hour_data);
                        $busiest_date = $peak_hour_labels[$busiest_index];
                        echo "Peak: $busiest_date ($busiest sessions)";
                    } else {
                        $busiest = max($peak_hour_data);
                        $busiest_index = array_search($busiest, $peak_hour_data);
                        echo "Peak: " . $peak_hour_labels[$busiest_index] . " ($busiest sessions)";
                    }
                } else {
                    echo 'No sessions for ' . $date_display;
                }
                ?>
            </span>
        </div>
    </div>
    
    <?php if ($total_sessions_period > 0): ?>
        <div class="chart-container">
            <canvas id="peakHoursChart"></canvas>
        </div>
        <p class="text-sm text-gray-500 mt-4 text-center">
            <?php 
            if ($report_type == 'monthly') {
                echo 'Number of sessions per day for ' . $date_display;
            } else {
                echo 'Number of sessions per hour for ' . $date_display;
            }
            ?>
        </p>
    <?php else: ?>
        <div class="text-center py-12">
            <i class="fas fa-chart-line text-gray-300 text-4xl mb-3"></i>
            <p class="text-lg text-gray-600">No sessions recorded for <?php echo $date_display; ?></p>
            <p class="text-sm text-gray-500 mt-2">Try selecting a different date</p>
        </div>
    <?php endif; ?>
</div>          <div class="bg-white rounded-xl shadow-md p-6">
                        <div class="flex items-center justify-between mb-6">
                            <h3 class="text-xl font-bold text-gray-800">
                                <i class="fas fa-shopping-cart text-snooker-accent mr-2"></i>
                                Top Selling Items
                                <span class="text-sm font-normal text-gray-500 ml-2">
                                    (<?php echo $report_type == 'monthly' ? 'Monthly' : 'Daily'; ?>)
                                </span>
                            </h3>
                            <div class="flex space-x-2">
                                <span class="px-3 py-1 bg-green-100 text-green-800 rounded-full text-sm">
                                    Top: <?php echo $top_items[0]['item_name'] ?? 'No data'; ?>
                                </span>
                            </div>
                        </div>
                        
                        <?php if (!empty($top_items) && isset($top_items[0]['item_name']) && $top_items[0]['item_name'] != 'Coke'): ?>
                        <!-- Show real data chart -->
                        <div class="chart-container">
                            <canvas id="topItemsChart"></canvas>
                        </div>
                        <p class="text-sm text-gray-500 mt-4 text-center">
                            Revenue from items for <?php echo $date_display; ?>
                        </p>
                        <?php else: ?>
                        <!-- Show message when no data -->
                        <div class="text-center py-12">
                            <i class="fas fa-shopping-cart text-gray-300 text-4xl mb-3"></i>
                            <p class="text-lg text-gray-600">No item sales data for <?php echo $date_display; ?></p>
                            <p class="text-sm text-gray-500 mt-2">Try selecting a different date or check POS sales</p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
<!-- STAFF PERFORMANCE SECTION -->
<?php if (!empty($staff_performance)): ?>
<div class="bg-white rounded-xl shadow-md p-6">
    <h3 class="text-xl font-bold text-gray-800 mb-6">
        <i class="fas fa-users mr-2 text-snooker-accent"></i>
        Staff Performance
    </h3>
    
    <div class="overflow-x-auto">
        <table class="w-full">
            <thead>
                <tr class="bg-gray-50">
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Staff Member</th>
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Role</th>
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Sessions Handled</th>
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Revenue Generated</th>
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Performance</th>
                </tr>
            </thead>
            <tbody>
                <?php 
                    $max_revenue = max(array_column($staff_performance, 'revenue_generated'));
                    foreach ($staff_performance as $staff): 
                        $percentage = $max_revenue > 0 ? ($staff['revenue_generated'] / $max_revenue) * 100 : 0;
                        $display_name = !empty($staff['name']) ? $staff['name'] : $staff['username'];
                ?>
                    <tr class="table-row border-b hover:bg-gray-50 transition">
                        <td class="py-3 px-4">
                            <div class="flex items-center">
                                <div class="w-8 h-8 bg-purple-100 rounded-lg flex items-center justify-center mr-3">
                                    <i class="fas fa-user text-purple-600 text-sm"></i>
                                </div>
                                <div>
                                    <span class="font-medium text-gray-800 block"><?php echo htmlspecialchars($display_name); ?></span>
                                    <span class="text-xs text-gray-500">@<?php echo htmlspecialchars($staff['username']); ?></span>
                                </div>
                            </div>
                        </td>
                        <td class="py-3 px-4">
                            <span class="px-2 py-1 
                                <?php echo $staff['role'] == 'Admin' ? 'bg-red-100 text-red-800' : 
                                       ($staff['role'] == 'Cashier' ? 'bg-blue-100 text-blue-800' : 'bg-green-100 text-green-800'); ?>
                                rounded-full text-xs font-medium">
                                <?php echo $staff['role']; ?>
                            </span>
                        </td>
                        <td class="py-3 px-4">
                            <span class="px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-sm font-medium">
                                <?php echo $staff['sessions_handled']; ?> sessions
                            </span>
                        </td>
                        <td class="py-3 px-4">
                            <span class="font-bold text-green-700">PKR <?php echo number_format($staff['revenue_generated'], 2); ?></span>
                        </td>
                        <td class="py-3 px-4">
                            <div class="flex items-center">
                                <div class="w-32 bg-gray-200 rounded-full h-2.5 mr-2">
                                    <div class="bg-purple-600 h-2.5 rounded-full" style="width: <?php echo $percentage; ?>%"></div>
                                </div>
                                <span class="text-sm text-gray-600"><?php echo number_format($percentage, 1); ?>%</span>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
                <!-- Tables Usage Details -->
               <div id="tablesUsageSection" class="bg-white rounded-xl shadow-md p-6 hidden">
    <div class="flex items-center justify-between mb-6">
        <h3 class="text-xl font-bold text-gray-800">
            <i class="fas fa-table mr-2 text-snooker-accent"></i>
            Tables Usage Summary
        </h3>
        <div class="flex space-x-2">
          <button class="px-4 py-2 bg-snooker-green text-white rounded-lg text-sm font-semibold hover:bg-snooker-light transition">
            <i class="fas fa-print mr-1"></i>Print Report
          </button>
        </div>
    </div>
                    
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead>
                                <tr class="bg-gray-50">
                                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Table Name</th>
                                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Sessions</th>
                                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Usage Time</th>
                                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Income</th>
                                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Avg. Session</th>
                                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Performance</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($table_usage)): ?>
                                    <?php 
                                        $max_income = max(array_column($table_usage, 'table_income'));
                                        foreach ($table_usage as $usage): 
                                            $percentage = $max_income > 0 ? ($usage['table_income'] / $max_income) * 100 : 0;
                                            $avg_minutes = $usage['total_sessions'] > 0 ? $usage['total_minutes'] / $usage['total_sessions'] : 0;
                                    ?>
                                        <tr class="table-row border-b hover:bg-gray-50 transition">
                                            <td class="py-3 px-4">
                                                <div class="flex items-center">
                                                    <div class="w-8 h-8 bg-snooker-green rounded-lg flex items-center justify-center mr-3">
                                                        <i class="fas fa-table text-white text-sm"></i>
                                                    </div>
                                                    <span class="font-medium text-gray-800"><?php echo htmlspecialchars($usage['table_name']); ?></span>
                                                </div>
                                            </td>
                                            <td class="py-3 px-4">
                                                <span class="px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-sm font-medium">
                                                    <?php echo $usage['total_sessions']; ?> sessions
                                                </span>
                                            </td>
                                            <td class="py-3 px-4">
                                                <span class="font-medium text-gray-700"><?php echo format_minutes($usage['total_minutes']); ?></span>
                                            </td>
                                            <td class="py-3 px-4">
                                                <span class="font-bold text-green-700">PKR <?php echo number_format($usage['table_income'], 2); ?></span>
                                            </td>
                                            <td class="py-3 px-4">
                                                <span class="text-gray-600"><?php echo format_minutes($avg_minutes); ?></span>
                                            </td>
                                            <td class="py-3 px-4">
                                                <div class="flex items-center">
                                                    <div class="w-32 bg-gray-200 rounded-full h-2.5 mr-2">
                                                        <div class="bg-green-600 h-2.5 rounded-full" style="width: <?php echo $percentage; ?>%"></div>
                                                    </div>
                                                    <span class="text-sm text-gray-600"><?php echo number_format($percentage, 1); ?>%</span>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="py-8 text-center text-gray-500">
                                            <div class="flex flex-col items-center justify-center">
                                                <i class="fas fa-table text-gray-300 text-4xl mb-3"></i>
                                                <p class="text-lg">No table usage data available for this period.</p>
                                                <p class="text-sm mt-1">Try selecting a different date or month.</p>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <?php if (!empty($table_usage)): ?>
                        <div class="mt-6 pt-6 border-t border-gray-200">
                            <div class="flex flex-wrap justify-between items-center">
                                <div class="mb-4 md:mb-0">
                                    <p class="text-sm text-gray-600">Summary Statistics:</p>
                                    <p class="text-sm text-gray-800">
                                        Total Tables: <span class="font-bold"><?php echo count($table_usage); ?></span> | 
                                        Total Sessions: <span class="font-bold"><?php echo array_sum(array_column($table_usage, 'total_sessions')); ?></span> | 
                                        Total Income: <span class="font-bold text-green-700">PKR <?php echo number_format(array_sum(array_column($table_usage, 'table_income')), 2); ?></span>
                                    </p>
                                </div>
                                <div>
                                    <button class="px-4 py-2 bg-gray-100 text-gray-700 rounded-lg text-sm font-semibold hover:bg-gray-200 transition">
                                        <i class="fas fa-download mr-1"></i>Export as CSV
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
                
 <!-- Expense Categories - DEBUG VERSION -->
<div class="bg-white rounded-xl shadow-md p-6">
    <h3 class="text-xl font-bold text-gray-800 mb-6">
        <i class="fas fa-list-alt mr-2 text-snooker-accent"></i>
        Expense Categories Breakdown
    </h3>
    
    <?php 
    // Debug: Check what date we're searching for
    echo "<!-- Debug: date_param = $date_param -->";
    echo "<!-- Debug: report_type = $report_type -->";
    
    // Fetch real expense categories from database
    $real_expense_categories = [];
    $real_total_expenses = 0.00;
    
    // Check if tables exist
    $check_expanses = $conn->query("SHOW TABLES LIKE 'expanses'");
    $check_categories = $conn->query("SHOW TABLES LIKE 'expanses_categories'");
    
    echo "<!-- Debug: expanses table exists = " . $check_expanses->num_rows . " -->";
    echo "<!-- Debug: expanses_categories table exists = " . $check_categories->num_rows . " -->";
    
    if ($check_expanses->num_rows > 0 && $check_categories->num_rows > 0) {
        // First, let's see what dates we have in expanses table
        $check_dates = $conn->query("SELECT expanses_date FROM expanses ORDER BY expanses_date LIMIT 5");
        echo "<!-- Debug: First 5 dates in expanses table: ";
        while($row = $check_dates->fetch_assoc()) {
            echo $row['expanses_date'] . ", ";
        }
        echo " -->";
        
        // Join expanses with expanses_categories
        if ($report_type == 'monthly') {
            // Monthly query
            $expense_query = "
                SELECT 
                    ec.category_name,
                    SUM(e.amount) as total_amount
                FROM expanses e
                INNER JOIN expanses_categories ec ON e.category_id = ec.category_id
                WHERE DATE_FORMAT(e.expanses_date, '%Y-%m') = ?
                GROUP BY e.category_id, ec.category_name
                ORDER BY total_amount DESC
            ";
            $expense_bind_param = $date_param;
            echo "<!-- Debug: Using monthly query for $date_param -->";
        } else {
            // Daily query
            $expense_query = "
                SELECT 
                    ec.category_name,
                    SUM(e.amount) as total_amount
                FROM expanses e
                INNER JOIN expanses_categories ec ON e.category_id = ec.category_id
                WHERE e.expanses_date = ?
                GROUP BY e.category_id, ec.category_name
                ORDER BY total_amount DESC
            ";
            $expense_bind_param = $date_param;
            echo "<!-- Debug: Using daily query for $date_param -->";
        }
        
        echo "<!-- Debug: Query = $expense_query -->";
        echo "<!-- Debug: Bind param = $expense_bind_param -->";
        
        $stmt_expenses = $conn->prepare($expense_query);
        if ($stmt_expenses) {
            $stmt_expenses->bind_param('s', $expense_bind_param);
            $stmt_expenses->execute();
            $expenses_result = $stmt_expenses->get_result();
            
            $row_count = $expenses_result->num_rows;
            echo "<!-- Debug: Found $row_count rows -->";
            
            while ($row = $expenses_result->fetch_assoc()) {
                echo "<!-- Debug: Row = " . print_r($row, true) . " -->";
                $real_expense_categories[] = [
                    'category' => $row['category_name'],
                    'total' => (float)$row['total_amount']
                ];
                $real_total_expenses += (float)$row['total_amount'];
            }
            $stmt_expenses->close();
        } else {
            echo "<!-- Debug: Statement preparation failed -->";
        }
    }
    
    echo "<!-- Debug: real_expense_categories count = " . count($real_expense_categories) . " -->";
    echo "<!-- Debug: real_total_expenses = $real_total_expenses -->";
    echo "<!-- Debug: real_data_exists = " . ($real_data_exists ? 'true' : 'false') . " -->";
    ?>
    
    <?php if (!empty($real_expense_categories)): ?>
        <div class="bg-green-50 border-l-4 border-green-400 p-4 mb-4">
            <div class="flex">
                <div class="flex-shrink-0">
                    <i class="fas fa-check-circle text-green-400"></i>
                </div>
                <div class="ml-3">
                    <p class="text-sm text-green-700">
                        <strong>Real Data Found!</strong> Showing actual expense data from database.
                    </p>
                </div>
            </div>
        </div>
        
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            <?php foreach($real_expense_categories as $expense): 
                $percentage = $real_total_expenses > 0 ? ($expense['total'] / $real_total_expenses) * 100 : 0;
            ?>
                <div class="bg-gray-50 p-4 rounded-lg border-l-4 border-red-500">
                    <div class="flex justify-between items-start mb-2">
                        <h4 class="font-semibold text-gray-800"><?php echo htmlspecialchars($expense['category']); ?></h4>
                        <span class="px-2 py-1 bg-red-100 text-red-800 text-xs rounded-full">
                            <?php echo number_format($expense['total'], 0); ?> PKR
                        </span>
                    </div>
                    <p class="text-2xl font-bold text-red-600">PKR <?php echo number_format($expense['total'], 2); ?></p>
                    <div class="mt-3">
                        <div class="progress-bar">
                            <div class="progress-fill bg-red-500" 
                                 style="width: <?php echo $percentage; ?>%"></div>
                        </div>
                        <p class="text-xs text-gray-500 mt-1">
                            <?php echo number_format($percentage, 1); ?>% of total expenses
                        </p>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        
    <?php else: ?>
        <div class="text-center py-8 text-gray-500">
            <i class="fas fa-receipt text-4xl mb-3 text-gray-300"></i>
            <p class="text-lg">No expense data found for <?php echo $date_display; ?>.</p>
        
            
            <p class="text-sm mt-4">Try adding expenses for this date or select a different date.</p>
        </div>
    <?php endif; ?>
</div>
               <!-- PRODUCT PERFORMANCE -->
<?php if (!empty($product_performance)): ?>
<div class="bg-white rounded-xl shadow-md p-6">
    <h3 class="text-xl font-bold text-gray-800 mb-6">
        <i class="fas fa-chart-line mr-2 text-snooker-accent"></i>
        Product Performance (Real Data)
    </h3>
    
    <div class="overflow-x-auto">
        <table class="w-full">
            <thead>
                <tr class="bg-gray-50">
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Product</th>
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Category</th>
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Price</th>
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Stock</th>
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Sold</th>
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Revenue</th>
                    <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Performance</th>
                </tr>
            </thead>
            <tbody>
                <?php 
                    $max_product_revenue = max(array_column($product_performance, 'total_revenue'));
                    foreach ($product_performance as $product): 
                        $percentage = $max_product_revenue > 0 ? ($product['total_revenue'] / $max_product_revenue) * 100 : 0;
                        $stock_status = $product['stock_quantity'] <= ($product['alert_quantity'] ?? 5) ? 'text-orange-600' : 'text-green-600';
                ?>
                    <tr class="table-row border-b hover:bg-gray-50 transition">
                        <td class="py-3 px-4">
                            <div class="flex items-center">
                                <div class="w-8 h-8 bg-cyan-100 rounded-lg flex items-center justify-center mr-3">
                                    <i class="fas fa-box text-cyan-600 text-sm"></i>
                                </div>
                                <span class="font-medium text-gray-800"><?php echo htmlspecialchars($product['product_name']); ?></span>
                            </div>
                        </td>
                        <td class="py-3 px-4">
                            <span class="px-2 py-1 bg-gray-100 text-gray-800 rounded-full text-xs font-medium">
                                <?php echo htmlspecialchars($product['category'] ?? 'Uncategorized'); ?>
                            </span>
                        </td>
                        <td class="py-3 px-4">
                            <span class="font-medium text-gray-700">PKR <?php echo number_format($product['selling_price'], 2); ?></span>
                        </td>
                        <td class="py-3 px-4">
                            <span class="px-2 py-1 <?php echo $stock_status; ?> rounded-full text-sm font-medium">
                                <?php echo $product['stock_quantity']; ?> units
                            </span>
                        </td>
                        <td class="py-3 px-4">
                            <span class="px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-sm font-medium">
                                <?php echo $product['total_sold']; ?> sold
                            </span>
                        </td>
                        <td class="py-3 px-4">
                            <span class="font-bold text-green-700">PKR <?php echo number_format($product['total_revenue'], 2); ?></span>
                        </td>
                        <td class="py-3 px-4">
                            <div class="flex items-center">
                                <div class="w-32 bg-gray-200 rounded-full h-2.5 mr-2">
                                    <div class="bg-cyan-600 h-2.5 rounded-full" style="width: <?php echo $percentage; ?>%"></div>
                                </div>
                                <span class="text-sm text-gray-600"><?php echo number_format($percentage, 1); ?>%</span>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
                <!-- Footer Note -->
                <div class="bg-white rounded-xl shadow-md p-6">
                    <div class="text-center">
                        <p class="text-gray-600 mb-2">
                            <i class="fas fa-info-circle text-snooker-accent mr-2"></i>
                            Report generated on <?php echo date('F j, Y'); ?> at <?php echo date('h:i A'); ?>
                        </p>
                        <p class="text-sm text-gray-500">
                            Note: This report includes <?php echo $real_data_exists ? 'real data' : 'sample data'; ?> for <?php echo $date_display; ?>.
                            <?php if(!$real_data_exists): ?>
                                <span class="text-yellow-600 font-medium">No real session data found for this period. Showing sample data.</span>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
                
            </div>
            
        </main>
        
    </div>
    <!-- Print Report Functionality -->
<script>
// Print Report Function
function printReport() {
    // Get current date and time
    const now = new Date();
    const dateTime = now.toLocaleString();
    
    // Create a print-friendly version of the page
    const printContent = `

            <style>
                @media print {
                    @page {
                        margin: 20mm;
                        size: A4 portrait;
                    }
                    body {
                        font-family: Arial, sans-serif;
                        margin: 0;
                        padding: 0;
                        color: #333;
                        font-size: 12px;
                    }
                    .print-header {
                        text-align: center;
                        border-bottom: 3px solid #183a34;
                        padding-bottom: 20px;
                        margin-bottom: 30px;
                    }
                    .print-header h1 {
                        color: #183a34;
                        margin: 0 0 10px 0;
                        font-size: 24px;
                    }
                    .print-header h2 {
                        color: #666;
                        margin: 5px 0;
                        font-size: 16px;
                    }
                    .print-info-grid {
                        display: grid;
                        grid-template-columns: repeat(2, 1fr);
                        gap: 15px;
                        margin-bottom: 20px;
                    }
                    .print-info-box {
                        border: 1px solid #ddd;
                        padding: 10px;
                        border-radius: 5px;
                    }
                    .print-info-box h3 {
                        margin: 0 0 5px 0;
                        color: #555;
                        font-size: 12px;
                        text-transform: uppercase;
                    }
                    .print-info-box p {
                        margin: 3px 0;
                        font-size: 11px;
                    }
                    .financial-summary-print {
                        background: #f9f9f9;
                        padding: 15px;
                        border-radius: 8px;
                        margin-bottom: 20px;
                        border-left: 5px solid #183a34;
                    }
                    .financial-numbers-print {
                        display: grid;
                        grid-template-columns: repeat(3, 1fr);
                        gap: 15px;
                        text-align: center;
                    }
                    .financial-item-print {
                        padding: 10px;
                    }
                    .financial-item-print h4 {
                        margin: 0 0 5px 0;
                        font-size: 11px;
                        color: #666;
                    }
                    .financial-item-print .amount {
                        font-size: 18px;
                        font-weight: bold;
                    }
                    .income-print { color: #3b82f6; }
                    .expenses-print { color: #ef4444; }
                    .profit-print { color: <?php echo $total_profit >= 0 ? '#10b981' : '#ef4444'; ?>; }
                    table {
                        width: 100%;
                        border-collapse: collapse;
                        margin: 15px 0;
                        font-size: 11px;
                    }
                    table th {
                        background-color: #183a34;
                        color: white;
                        padding: 8px;
                        text-align: left;
                        font-weight: bold;
                    }
                    table td {
                        padding: 6px 8px;
                        border-bottom: 1px solid #ddd;
                    }
                    table tr:nth-child(even) {
                        background-color: #f9f9f9;
                    }
                    .section-title {
                        margin: 20px 0 10px 0;
                        padding-bottom: 5px;
                        border-bottom: 2px solid #183a34;
                        color: #183a34;
                        font-size: 14px;
                        font-weight: bold;
                    }
                    .print-footer {
                        margin-top: 30px;
                        padding-top: 15px;
                        border-top: 1px solid #ddd;
                        text-align: center;
                        color: #666;
                        font-size: 10px;
                    }
                    .no-print {
                        display: none;
                    }
                }
                body {
                    max-width: 800px;
                    margin: 0 auto;
                    padding: 20px;
                }

                
    #historicalDataModal {
    transition: all 0.3s ease-in-out;
        }

    #historicalDataModal.show {
    opacity: 1;
    visibility: visible;
            }   
            </style>
        </head>
        <body>
            <div class="print-header">
                <h1><?php echo $report_title; ?></h1>
                <h2>Snooker Club Management System</h2>
                <p>Report Period: <?php echo $date_display; ?> (<?php echo $report_type == 'monthly' ? 'Monthly' : 'Daily'; ?>)</p>
                <p>Generated on: ${dateTime} | By: <?php echo htmlspecialchars($_SESSION['admin_name']); ?></p>
            </div>
            
            <div class="financial-summary-print">
                <h3>Financial Summary</h3>
                <div class="financial-numbers-print">
                    <div class="financial-item-print">
                        <h4>Total Income</h4>
                        <div class="amount income-print">PKR <?php echo number_format($total_income, 2); ?></div>
                        <p><?php echo $total_sessions; ?> sessions</p>
                    </div>
                    <div class="financial-item-print">
                        <h4>Total Expenses</h4>
                        <div class="amount expenses-print">PKR <?php echo number_format($total_expenses, 2); ?></div>
                        <p><?php echo count($expense_categories); ?> categories</p>
                    </div>
                    <div class="financial-item-print">
                        <h4>Net <?php echo $total_profit >= 0 ? 'Profit' : 'Loss'; ?></h4>
                        <div class="amount profit-print">PKR <?php echo number_format($total_profit, 2); ?></div>
                        <p><?php echo $total_profit >= 0 ? 'Profit' : 'Loss'; ?></p>
                    </div>
                </div>
            </div>
            
            <div class="print-info-grid">
                <div class="print-info-box">
                    <h3>POS Sales</h3>
                    <p><strong>Transactions:</strong> <?php echo $pos_sales['total_transactions'] ?? 0; ?></p>
                    <p><strong>Revenue:</strong> PKR <?php echo number_format($pos_sales['pos_revenue'] ?? 0, 2); ?></p>
                    <p><strong>Avg. Transaction:</strong> PKR <?php echo number_format($pos_sales['avg_transaction'] ?? 0, 2); ?></p>
                </div>
                
                <div class="print-info-box">
                    <h3>Bookings</h3>
                    <p><strong>Total:</strong> <?php echo $booking_stats['total_bookings'] ?? 0; ?></p>
                    <p><strong>Confirmed:</strong> <?php echo $booking_stats['confirmed_bookings'] ?? 0; ?></p>
                    <p><strong>Cancelled:</strong> <?php echo $booking_stats['cancelled_bookings'] ?? 0; ?></p>
                </div>
                
                <div class="print-info-box">
                    <h3>Stock Purchases</h3>
                    <p><strong>Orders:</strong> <?php echo $purchase_costs['total_purchases'] ?? 0; ?></p>
                    <p><strong>Cost:</strong> PKR <?php echo number_format($purchase_costs['total_purchase_cost'] ?? 0, 2); ?></p>
                    <p><strong>Items:</strong> <?php echo $purchase_costs['total_items_purchased'] ?? 0; ?></p>
                </div>
                
                <div class="print-info-box">
                    <h3>Report Info</h3>
                    <p><strong>Data Type:</strong> <?php echo $real_data_exists ? 'Real Data' : 'Sample Data'; ?></p>
                    <p><strong>Generated:</strong> <?php echo date('F j, Y h:i A'); ?></p>
                    <p><strong>Admin:</strong> <?php echo htmlspecialchars($_SESSION['admin_name']); ?></p>
                </div>
            </div>
            
            <?php if (!empty($table_usage)): ?>
            <div class="section-title">Table Usage Summary</div>
            <table>
                <thead>
                    <tr>
                        <th>Table Name</th>
                        <th>Sessions</th>
                        <th>Usage Time</th>
                        <th>Income</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($table_usage as $usage): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($usage['table_name']); ?></td>
                        <td><?php echo $usage['total_sessions']; ?></td>
                        <td><?php echo format_minutes($usage['total_minutes']); ?></td>
                        <td>PKR <?php echo number_format($usage['table_income'], 2); ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr style="font-weight: bold; background-color: #e8f5e8;">
                        <td>Total</td>
                        <td><?php echo array_sum(array_column($table_usage, 'total_sessions')); ?></td>
                        <td><?php echo format_minutes(array_sum(array_column($table_usage, 'total_minutes'))); ?></td>
                        <td>PKR <?php echo number_format(array_sum(array_column($table_usage, 'table_income')), 2); ?></td>
                    </tr>
                </tbody>
            </table>
            <?php endif; ?>
            
            <?php if (!empty($expense_categories)): ?>
            <div class="section-title">Expense Breakdown</div>
            <table>
                <thead>
                    <tr>
                        <th>Category</th>
                        <th>Amount</th>
                        <th>Percentage</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($expense_categories as $expense): 
                        $percentage = $total_expenses > 0 ? ($expense['total'] / $total_expenses) * 100 : 0;
                    ?>
                    <tr>
                        <td><?php echo htmlspecialchars($expense['category']); ?></td>
                        <td>PKR <?php echo number_format($expense['total'], 2); ?></td>
                        <td><?php echo number_format($percentage, 1); ?>%</td>
                    </tr>
                    <?php endforeach; ?>
                    <tr style="font-weight: bold; background-color: #ffeaea;">
                        <td>Total Expenses</td>
                        <td>PKR <?php echo number_format($total_expenses, 2); ?></td>
                        <td>100%</td>
                    </tr>
                </tbody>
            </table>
            <?php endif; ?>
            
            <?php if (!empty($staff_performance)): ?>
            <div class="section-title">Staff Performance</div>
            <table>
                <thead>
                    <tr>
                        <th>Staff Member</th>
                        <th>Role</th>
                        <th>Sessions Handled</th>
                        <th>Revenue Generated</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($staff_performance as $staff): 
                        $display_name = !empty($staff['name']) ? $staff['name'] : $staff['username'];
                    ?>
                    <tr>
                        <td><?php echo htmlspecialchars($display_name); ?></td>
                        <td><?php echo $staff['role']; ?></td>
                        <td><?php echo $staff['sessions_handled']; ?></td>
                        <td>PKR <?php echo number_format($staff['revenue_generated'], 2); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
            
            <?php if (!empty($product_performance)): ?>
            <div class="section-title">Top Products</div>
            <table>
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Category</th>
                        <th>Price</th>
                        <th>Sold</th>
                        <th>Revenue</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($product_performance as $product): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($product['product_name']); ?></td>
                        <td><?php echo htmlspecialchars($product['category'] ?? 'Uncategorized'); ?></td>
                        <td>PKR <?php echo number_format($product['selling_price'], 2); ?></td>
                        <td><?php echo $product['total_sold']; ?></td>
                        <td>PKR <?php echo number_format($product['total_revenue'], 2); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
            
            <?php if (!empty($low_stock_items)): ?>
            <div class="section-title">Low Stock Alerts</div>
            <table>
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Current Stock</th>
                        <th>Reorder Level</th>
                        <th>Category</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($low_stock_items as $item): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($item['product_name']); ?></td>
                        <td style="color: <?php echo $item['current_stock'] <= $item['reorder_level'] ? '#ef4444' : '#666'; ?>">
                            <?php echo $item['current_stock']; ?>
                        </td>
                        <td><?php echo $item['reorder_level']; ?></td>
                        <td><?php echo htmlspecialchars($item['category']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
            
            <div class="print-footer">
                <p>Report generated by Snooker Club Management System</p>
                <p>This is <?php echo $real_data_exists ? 'a real data report' : 'a sample data report'; ?> for <?php echo $date_display; ?></p>
                <p>Page generated on: <?php echo date('F j, Y h:i A'); ?></p>
            </div>
        </body>
        </html>
    `;
    
    // Open print window
    const printWindow = window.open('', '_blank', 'width=800,height=600');
    printWindow.document.open();
    printWindow.document.write(printContent);
    printWindow.document.close();
    
    // Wait for content to load then print
    printWindow.onload = function() {
        setTimeout(function() {
            printWindow.print();
            // Close window after printing
            printWindow.onafterprint = function() {
                printWindow.close();
            };
        }, 500);
    };
}


// Add click event to the print button
document.addEventListener('DOMContentLoaded', function() {
    const printButton = document.querySelector('button:has(.fa-print)');
    if (printButton) {
        printButton.addEventListener('click', printReport);
    }
});
</script>
    <script>
        // Function to handle the date/type change
        function navigateReport(newType) {
            const url = new URL(window.location.href);
            url.searchParams.set('type', newType);
            
            // Reset date parameter based on new type for clean navigation
            if (newType === 'monthly') {
                url.searchParams.set('date', '<?php echo date('Y-m'); ?>');
            } else {
                url.searchParams.set('date', '<?php echo date('Y-m-d'); ?>');
            }
            window.location.href = url.toString();
        }
        
        // Initialize all charts when page loads
        document.addEventListener('DOMContentLoaded', function() {
            // Chart 1: Table Income Distribution (Bar Chart)
            const ctx1 = document.getElementById('tableIncomeChart').getContext('2d');
            new Chart(ctx1, {
                type: 'bar',
                data: {
                    labels: <?php echo $json_labels; ?>,
                    datasets: [{
                        label: 'Income (PKR)',
                        data: <?php echo $json_data; ?>,
                        backgroundColor: [
                            'rgba(24, 58, 52, 0.8)',   // snooker-green
                            'rgba(42, 77, 69, 0.8)',   // snooker-light
                            'rgba(255, 183, 3, 0.8)',  // snooker-accent
                            'rgba(59, 130, 246, 0.8)', // blue
                            'rgba(16, 185, 129, 0.8)', // green
                            'rgba(239, 68, 68, 0.8)',  // red
                            'rgba(139, 92, 246, 0.8)', // purple
                        ],
                        borderColor: [
                            'rgba(24, 58, 52, 1)',
                            'rgba(42, 77, 69, 1)',
                            'rgba(255, 183, 3, 1)',
                            'rgba(59, 130, 246, 1)',
                            'rgba(16, 185, 129, 1)',
                            'rgba(239, 68, 68, 1)',
                            'rgba(139, 92, 246, 1)',
                        ],
                        borderWidth: 1,
                        borderRadius: 6,
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            display: false
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    return 'PKR ' + context.raw.toLocaleString('en-PK', {minimumFractionDigits: 2});
                                }
                            }
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'Income (PKR)'
                            },
                            ticks: {
                                callback: function(value) {
                                    return 'PKR ' + value.toLocaleString('en-PK');
                                }
                            }
                        },
                        x: {
                            title: {
                                display: true,
                                text: 'Tables'
                            }
                        }
                    }
                }
            });
            
            // Chart 2: Table Usage Pie Chart
            const ctx2 = document.getElementById('tableUsageChart').getContext('2d');
            new Chart(ctx2, {
                type: 'doughnut',
                data: {
                    labels: <?php echo $json_usage_labels; ?>,
                    datasets: [{
                        data: <?php echo $json_usage_data; ?>,
                        backgroundColor: [
                            'rgba(24, 58, 52, 0.8)',
                            'rgba(42, 77, 69, 0.8)',
                            'rgba(255, 183, 3, 0.8)',
                            'rgba(59, 130, 246, 0.8)',
                            'rgba(16, 185, 129, 0.8)',
                            'rgba(239, 68, 68, 0.8)',
                            'rgba(139, 92, 246, 0.8)',
                        ],
                        borderColor: [
                            'rgba(24, 58, 52, 1)',
                            'rgba(42, 77, 69, 1)',
                            'rgba(255, 183, 3, 1)',
                            'rgba(59, 130, 246, 1)',
                            'rgba(16, 185, 129, 1)',
                            'rgba(239, 68, 68, 1)',
                            'rgba(139, 92, 246, 1)',
                        ],
                        borderWidth: 2,
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'right',
                            labels: {
                                padding: 20,
                                usePointStyle: true,
                                pointStyle: 'circle'
                            }
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    const label = context.label || '';
                                    const value = context.raw || 0;
                                    const total = context.dataset.data.reduce((a, b) => a + b, 0);
                                    const percentage = Math.round((value / total) * 100);
                                    return `${label}: ${value} sessions (${percentage}%)`;
                                }
                            }
                        }
                    }
                }
            });
            
// Chart 3: Peak Hours Line Chart
const ctx3 = document.getElementById('peakHoursChart').getContext('2d');
new Chart(ctx3, {
    type: 'line',
    data: {
        labels: <?php echo json_encode($peak_hour_labels); ?>,
        datasets: [{
            label: '<?php echo $report_type == "monthly" ? "Sessions per Day" : "Sessions per Hour"; ?>',
            data: <?php echo json_encode($peak_hour_data); ?>,
            backgroundColor: 'rgba(59, 130, 246, 0.1)',
            borderColor: 'rgba(59, 130, 246, 1)',
            borderWidth: 3,
            fill: true,
            tension: 0.4,
            pointBackgroundColor: 'rgba(59, 130, 246, 1)',
            pointBorderColor: '#fff',
            pointBorderWidth: 2,
            pointRadius: 6,
            pointHoverRadius: 8,
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: {
                display: false
            },
            tooltip: {
                callbacks: {
                    title: function(context) {
                        // Show date/time in tooltip
                        return context[0].label;
                    },
                    label: function(context) {
                        return context.raw + ' session' + (context.raw != 1 ? 's' : '');
                    }
                }
            }
        },
        scales: {
            y: {
                beginAtZero: true,
                title: {
                    display: true,
                    text: 'Number of Sessions',
                    font: {
                        size: 14,
                        weight: 'bold'
                    }
                },
                ticks: {
                    stepSize: 1,
                    callback: function(value) {
                        return Number.isInteger(value) ? value : '';
                    }
                },
                grid: {
                    borderDash: [5, 5]
                }
            },
            x: {
                title: {
                    display: true,
                    text: '<?php echo $report_type == "monthly" ? "Date" : "Time"; ?>',
                    font: {
                        size: 14,
                        weight: 'bold'
                    }
                },
                grid: {
                    display: false
                },
                ticks: {
                    // For monthly reports, rotate labels if there are many days
                    maxRotation: <?php echo $report_type == 'monthly' ? 45 : 0; ?>,
                    minRotation: <?php echo $report_type == 'monthly' ? 45 : 0; ?>
                }
            }
        }
    }
});
            
            // Chart 4: Top Selling Items Horizontal Bar Chart
            const ctx4 = document.getElementById('topItemsChart').getContext('2d');
            new Chart(ctx4, {
                type: 'bar',
                data: {
                    labels: <?php echo $json_item_labels; ?>,
                    datasets: [{
                        label: 'Revenue (PKR)',
                        data: <?php echo $json_item_data; ?>,
                        backgroundColor: 'rgba(16, 185, 129, 0.8)',
                        borderColor: 'rgba(16, 185, 129, 1)',
                        borderWidth: 1,
                        borderRadius: 4,
                    }]
                },
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            display: false
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    return 'PKR ' + context.raw.toLocaleString('en-PK', {minimumFractionDigits: 2});
                                }
                            }
                        }
                    },
                    scales: {
                        x: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'Revenue (PKR)'
                            },
                            ticks: {
                                callback: function(value) {
                                    return 'PKR ' + value.toLocaleString('en-PK');
                                }
                            }
                        }
                    }
                }
            });
            
            // Animate progress bars on scroll
            const progressBars = document.querySelectorAll('.progress-fill');
            const observer = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting) {
                        const width = entry.target.style.width;
                        entry.target.style.width = '0%';
                        setTimeout(() => {
                            entry.target.style.width = width;
                        }, 100);
                    }
                });
            }, { threshold: 0.5 });
            
            progressBars.forEach(bar => observer.observe(bar));
        });
    </script>


<!-- Historical Data Modal -->
<div id="historicalDataModal" class="fixed inset-0 bg-gray-600 bg-opacity-50 overflow-y-auto h-full w-full hidden z-50">
    <div class="relative top-20 mx-auto p-5 border w-11/12 max-w-7xl shadow-lg rounded-2xl bg-white">
        <!-- Modal Header -->
        <div class="flex justify-between items-center pb-3 border-b">
            <div>
                <h3 class="text-2xl font-bold text-gray-800">
                    <i class="fas fa-history text-snooker-accent mr-2"></i>
                    HISTORICAL DATA
                </h3>
                <p class="text-gray-600 mt-1">Complete historical overview of your club's performance</p>
            </div>
            <button onclick="closeHistoricalModal()" class="text-gray-400 hover:text-gray-600 text-2xl">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <!-- Date Range Selector -->
        <div class="bg-blue-50 p-4 rounded-lg mt-4">
            <h4 class="font-semibold text-gray-800 mb-2">
                <i class="fas fa-calendar-alt mr-2 text-snooker-accent"></i>
                Select Date Range
            </h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Start Date</label>
                    <input type="date" id="histStartDate" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-snooker-accent">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">End Date</label>
                    <input type="date" id="histEndDate" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-snooker-accent">
                </div>
                <div class="flex items-end">
                    <button onclick="loadHistoricalData()" class="w-full px-4 py-2 bg-snooker-green text-white rounded-lg hover:bg-snooker-light transition">
                        <i class="fas fa-search mr-2"></i>Load Data
                    </button>
                </div>
            </div>
        </div>

        <!-- Financial Summary Cards -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6 mt-6" id="historicalCards">
            <!-- Cards will be dynamically loaded here -->
            <div class="text-center py-12">
                <i class="fas fa-chart-line text-gray-300 text-4xl mb-3"></i>
                <p class="text-gray-500">Select date range and click "Load Data"</p>
            </div>
        </div>

       

        <!-- Tables Section -->
        <div class="mt-6 space-y-6">
            <!-- Table Usage History -->
            <div class="bg-white rounded-xl shadow p-6">
                <h4 class="text-xl font-bold text-gray-800 mb-4">
                    <i class="fas fa-table mr-2 text-snooker-accent"></i>
                    Table Usage History
                </h4>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr class="bg-gray-50">
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Table</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Total Sessions</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Total Hours</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Total Income</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Avg. Session</th>
                            </tr>
                        </thead>
                        <tbody id="histTableData">
                            <tr>
                                <td colspan="5" class="py-8 text-center text-gray-500">
                                    <i class="fas fa-table text-gray-300 text-3xl mb-2"></i>
                                    <p>No historical data loaded</p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Expense Categories History -->
            <div class="bg-white rounded-xl shadow p-6">
                <h4 class="text-xl font-bold text-gray-800 mb-4">
                    <i class="fas fa-list-alt mr-2 text-snooker-accent"></i>
                    Expense Categories History
                </h4>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr class="bg-gray-50">
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Category</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Total Amount</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Avg. Monthly</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Percentage</th>
                            </tr>
                        </thead>
                        <tbody id="histExpenseData">
                            <tr>
                                <td colspan="4" class="py-8 text-center text-gray-500">
                                    <i class="fas fa-receipt text-gray-300 text-3xl mb-2"></i>
                                    <p>No historical data loaded</p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Staff Performance History -->
            <div class="bg-white rounded-xl shadow p-6">
                <h4 class="text-xl font-bold text-gray-800 mb-4">
                    <i class="fas fa-users mr-2 text-snooker-accent"></i>
                    Staff Performance History
                </h4>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr class="bg-gray-50">
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Staff</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Role</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Total Sessions</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Total Revenue</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Avg. Revenue/Day</th>
                            </tr>
                        </thead>
                        <tbody id="histStaffData">
                            <tr>
                                <td colspan="5" class="py-8 text-center text-gray-500">
                                    <i class="fas fa-user text-gray-300 text-3xl mb-2"></i>
                                    <p>No historical data loaded</p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Product Performance History -->
            <div class="bg-white rounded-xl shadow p-6">
                <h4 class="text-xl font-bold text-gray-800 mb-4">
                    <i class="fas fa-chart-line mr-2 text-snooker-accent"></i>
                    Product Performance History
                </h4>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr class="bg-gray-50">
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Product</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Category</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Total Sold</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Total Revenue</th>
                                <th class="py-3 px-4 text-left text-sm font-semibold text-gray-700 border-b">Avg. Monthly</th>
                            </tr>
                        </thead>
                        <tbody id="histProductData">
                            <tr>
                                <td colspan="5" class="py-8 text-center text-gray-500">
                                    <i class="fas fa-box text-gray-300 text-3xl mb-2"></i>
                                    <p>No historical data loaded</p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Modal Footer -->
        <div class="flex justify-between items-center mt-6 pt-6 border-t">
            <div class="text-sm text-gray-600">
                <i class="fas fa-info-circle mr-1"></i>
                Historical data helps analyze trends and make informed decisions
            </div>
            <div class="space-x-3">
               
                <button onclick="closeHistoricalModal()" class="px-4 py-2 bg-gray-300 text-gray-700 rounded-lg hover:bg-gray-400 transition">
                    Close
                </button>
            </div>
        </div>
    </div>
</div>


<script>
// Modal Functions
function openHistoricalModal() {
    document.getElementById('historicalDataModal').classList.remove('hidden');
    // Set default dates (last 30 days)
    const endDate = new Date();
    const startDate = new Date();
    startDate.setDate(startDate.getDate() - 30);
    
    document.getElementById('histStartDate').value = startDate.toISOString().split('T')[0];
    document.getElementById('histEndDate').value = endDate.toISOString().split('T')[0];
}

function closeHistoricalModal() {
    document.getElementById('historicalDataModal').classList.add('hidden');
}

// Load Historical Data
async function loadHistoricalData() {
    const startDate = document.getElementById('histStartDate').value;
    const endDate = document.getElementById('histEndDate').value;
    
    if (!startDate || !endDate) {
        alert('Please select both start and end dates');
        return;
    }
    
    // Show loading state
    const cardsContainer = document.getElementById('historicalCards');
    cardsContainer.innerHTML = `
        <div class="col-span-3 text-center py-12">
            <div class="inline-block animate-spin rounded-full h-8 w-8 border-t-2 border-b-2 border-snooker-accent mb-3"></div>
            <p class="text-gray-600">Loading historical data...</p>
        </div>
    `;
    
    try {
        // Fetch data from backend
        const response = await fetch('get_historical_data.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({
                start_date: startDate,
                end_date: endDate
            })
        });
        
        const data = await response.json();
        
        if (data.success) {
            updateHistoricalCards(data.summary);
            updateHistoricalTables(data.tables, data.expenses, data.staff, data.products);
           
        } else {
            throw new Error(data.message || 'Failed to load data');
        }
        
    } catch (error) {
        console.error('Error loading historical data:', error);
        alert('Error loading historical data: ' + error.message);
        cardsContainer.innerHTML = `
            <div class="col-span-3 text-center py-12">
                <i class="fas fa-exclamation-triangle text-red-500 text-4xl mb-3"></i>
                <p class="text-gray-600">Failed to load data. Please try again.</p>
            </div>
        `;
    }
}

function updateHistoricalCards(summary) {
    const cardsContainer = document.getElementById('historicalCards');
    const profitMargin = summary.total_income > 0 ? 
        ((summary.total_profit / summary.total_income) * 100).toFixed(1) : 0;
    
    cardsContainer.innerHTML = `
        <!-- Income Card -->
        <div class="stat-card bg-white rounded-xl shadow p-4 border-t-4 border-income-blue">
            <div class="flex items-center justify-between mb-3">
                <div class="p-2 bg-blue-50 rounded-lg">
                    <i class="fas fa-money-bill-wave text-income-blue text-xl"></i>
                </div>
                <span class="px-2 py-1 bg-blue-100 text-blue-800 rounded-full text-xs">
                    ${summary.total_sessions || 0} sessions
                </span>
            </div>
            <h3 class="text-sm font-semibold text-gray-600">Total Income</h3>
            <p class="text-2xl font-bold text-income-blue">PKR ${(summary.total_income || 0).toLocaleString('en-PK', {minimumFractionDigits: 2})}</p>
        </div>
        
        <!-- Expenses Card -->
        <div class="stat-card bg-white rounded-xl shadow p-4 border-t-4 border-expense-red">
            <div class="flex items-center justify-between mb-3">
                <div class="p-2 bg-red-50 rounded-lg">
                    <i class="fas fa-receipt text-expense-red text-xl"></i>
                </div>
                <span class="px-2 py-1 bg-red-100 text-red-800 rounded-full text-xs">
                    ${summary.expense_categories || 0} categories
                </span>
            </div>
            <h3 class="text-sm font-semibold text-gray-600">Total Expenses</h3>
            <p class="text-2xl font-bold text-expense-red">PKR ${(summary.total_expenses || 0).toLocaleString('en-PK', {minimumFractionDigits: 2})}</p>
        </div>
        
        <!-- Profit Card -->
        <div class="stat-card bg-white rounded-xl shadow p-4 border-t-4 border-profit-green">
            <div class="flex items-center justify-between mb-3">
                <div class="p-2 bg-green-50 rounded-lg">
                    <i class="fas fa-chart-line text-profit-green text-xl"></i>
                </div>
                <span class="px-2 py-1 bg-green-100 text-green-800 rounded-full text-xs">
                    ${profitMargin}% margin
                </span>
            </div>
            <h3 class="text-sm font-semibold text-gray-600">Net Profit</h3>
            <p class="text-2xl font-bold text-profit-green">PKR ${(summary.total_profit || 0).toLocaleString('en-PK', {minimumFractionDigits: 2})}</p>
        </div>
        
        <!-- POS Sales Card -->
        <div class="stat-card bg-white rounded-xl shadow p-4 border-t-4 border-pos-teal">
            <div class="flex items-center justify-between mb-3">
                <div class="p-2 bg-teal-50 rounded-lg">
                    <i class="fas fa-cash-register text-pos-teal text-xl"></i>
                </div>
                <span class="px-2 py-1 bg-teal-100 text-teal-800 rounded-full text-xs">
                    ${summary.pos_transactions || 0} transactions
                </span>
            </div>
            <h3 class="text-sm font-semibold text-gray-600">POS Sales</h3>
            <p class="text-2xl font-bold text-pos-teal">PKR ${(summary.pos_revenue || 0).toLocaleString('en-PK', {minimumFractionDigits: 2})}</p>
        </div>
        
        <!-- Booking Card -->
        <div class="stat-card bg-white rounded-xl shadow p-4 border-t-4 border-booking-purple">
            <div class="flex items-center justify-between mb-3">
                <div class="p-2 bg-purple-50 rounded-lg">
                    <i class="fas fa-calendar-check text-booking-purple text-xl"></i>
                </div>
                <span class="px-2 py-1 bg-purple-100 text-purple-800 rounded-full text-xs">
                    ${summary.booking_confirmed_rate || 0}% confirmed
                </span>
            </div>
            <h3 class="text-sm font-semibold text-gray-600">Bookings</h3>
            <p class="text-2xl font-bold text-booking-purple">${summary.booking_count || 0}</p>
        </div>
        
        <!-- Inventory Card -->
        <div class="stat-card bg-white rounded-xl shadow p-4 border-t-4 border-inventory-orange">
            <div class="flex items-center justify-between mb-3">
                <div class="p-2 bg-orange-50 rounded-lg">
                    <i class="fas fa-boxes text-inventory-orange text-xl"></i>
                </div>
                <span class="px-2 py-1 bg-orange-100 text-orange-800 rounded-full text-xs">
                    ${summary.low_stock_items || 0} low stock
                </span>
            </div>
            <h3 class="text-sm font-semibold text-gray-600">Inventory Status</h3>
            <p class="text-2xl font-bold text-inventory-orange">${summary.inventory_status || 'Good'}</p>
        </div>
    `;
}

function updateHistoricalTables(tables, expenses, staff, products) {
    // Update table usage data
    let tableHTML = '';
    if (tables && tables.length > 0) {
        tables.forEach(table => {
            // Safely parse values
            const totalHours = parseFloat(table.total_hours) || 0;
            const totalSessions = parseInt(table.total_sessions) || 0;
            const totalIncome = parseFloat(table.total_income) || 0;
            
            // Calculate average session time safely
            const avgSession = totalSessions > 0 && totalHours > 0 ? 
                (totalHours / totalSessions).toFixed(1) : '0.0';
            
            tableHTML += `
                <tr class="border-b hover:bg-gray-50">
                    <td class="py-3 px-4">
                        <div class="flex items-center">
                            <div class="w-6 h-6 bg-snooker-green rounded mr-2 flex items-center justify-center">
                                <i class="fas fa-table text-white text-xs"></i>
                            </div>
                            ${table.table_name || 'Unknown Table'}
                        </div>
                    </td>
                    <td class="py-3 px-4">${totalSessions} sessions</td>
                    <td class="py-3 px-4">${totalHours.toFixed(1)} hours</td>
                    <td class="py-3 px-4 text-green-700 font-bold">PKR ${totalIncome.toFixed(2)}</td>
                    <td class="py-3 px-4">${avgSession} hours</td>
                </tr>
            `;
        });
    } else {
        tableHTML = `
            <tr>
                <td colspan="5" class="py-8 text-center text-gray-500">
                    <i class="fas fa-table text-gray-300 text-3xl mb-2"></i>
                    <p>No table data available</p>
                </td>
            </tr>
        `;
    }
    document.getElementById('histTableData').innerHTML = tableHTML;
    
    // Update expense data
    let expenseHTML = '';
    if (expenses && expenses.length > 0) {
        // Calculate total expenses safely
        const totalExpenses = expenses.reduce((sum, exp) => {
            return sum + (parseFloat(exp.total_amount) || 0);
        }, 0);
        
        expenses.forEach(exp => {
            const amount = parseFloat(exp.total_amount) || 0;
            const avgMonthly = parseFloat(exp.avg_monthly) || amount;
            const percentage = totalExpenses > 0 ? 
                ((amount / totalExpenses) * 100).toFixed(1) : '0.0';
            
            expenseHTML += `
                <tr class="border-b hover:bg-gray-50">
                    <td class="py-3 px-4">
                        <div class="flex items-center">
                            <div class="w-2 h-2 bg-red-500 rounded-full mr-2"></div>
                            ${exp.category_name || 'Uncategorized'}
                        </div>
                    </td>
                    <td class="py-3 px-4 font-bold text-red-600">PKR ${amount.toFixed(2)}</td>
                    <td class="py-3 px-4">PKR ${avgMonthly.toFixed(2)}</td>
                    <td class="py-3 px-4">
                        <span class="px-2 py-1 bg-red-100 text-red-800 rounded-full text-xs">${percentage}%</span>
                    </td>
                </tr>
            `;
        });
    }
    document.getElementById('histExpenseData').innerHTML = expenseHTML || `
        <tr>
            <td colspan="4" class="py-8 text-center text-gray-500">
                <i class="fas fa-receipt text-gray-300 text-3xl mb-2"></i>
                <p>No expense data available</p>
            </td>
        </tr>
    `;
    
    // Update staff data
    let staffHTML = '';
    if (staff && staff.length > 0) {
        staff.forEach(staffMember => {
            const totalRevenue = parseFloat(staffMember.total_revenue) || 0;
            const daysActive = parseInt(staffMember.days_active) || 30; // Default 30 days
            const avgRevenue = daysActive > 0 ? totalRevenue / daysActive : 0;
            
            staffHTML += `
                <tr class="border-b hover:bg-gray-50">
                    <td class="py-3 px-4">
                        <div class="flex items-center">
                            <div class="w-8 h-8 bg-purple-100 rounded-lg flex items-center justify-center mr-3">
                                <i class="fas fa-user text-purple-600 text-sm"></i>
                            </div>
                            <div>
                                <span class="font-medium block">${staffMember.name || 'Unknown Staff'}</span>
                                <span class="text-xs text-gray-500">${staffMember.username || ''}</span>
                            </div>
                        </div>
                    </td>
                    <td class="py-3 px-4">
                        <span class="px-2 py-1 bg-red-100 text-red-800 rounded-full text-xs">${staffMember.role || 'Staff'}</span>
                    </td>
                    <td class="py-3 px-4">${parseInt(staffMember.total_sessions) || 0} sessions</td>
                    <td class="py-3 px-4 font-bold text-green-700">PKR ${totalRevenue.toFixed(2)}</td>
                    <td class="py-3 px-4">PKR ${avgRevenue.toFixed(2)}</td>
                </tr>
            `;
        });
    }
    document.getElementById('histStaffData').innerHTML = staffHTML || `
        <tr>
            <td colspan="5" class="py-8 text-center text-gray-500">
                <i class="fas fa-user text-gray-300 text-3xl mb-2"></i>
                <p>No staff data available</p>
            </td>
        </tr>
    `;
    
    // Update product data
    let productHTML = '';
    if (products && products.length > 0) {
        products.forEach(product => {
            const totalSold = parseInt(product.total_sold) || 0;
            const totalRevenue = parseFloat(product.total_revenue) || 0;
            const avgMonthly = parseFloat(product.avg_monthly) || 0;
            
            productHTML += `
                <tr class="border-b hover:bg-gray-50">
                    <td class="py-3 px-4">
                        <div class="flex items-center">
                            <div class="w-8 h-8 bg-cyan-100 rounded-lg flex items-center justify-center mr-3">
                                <i class="fas fa-box text-cyan-600 text-sm"></i>
                            </div>
                            ${product.name || 'Unknown Product'}
                        </div>
                    </td>
                    <td class="py-3 px-4">
                        <span class="px-2 py-1 bg-gray-100 text-gray-800 rounded-full text-xs">${product.category || 'N/A'}</span>
                    </td>
                    <td class="py-3 px-4">${totalSold} units</td>
                    <td class="py-3 px-4 font-bold text-green-700">PKR ${totalRevenue.toFixed(2)}</td>
                    <td class="py-3 px-4">PKR ${avgMonthly.toFixed(2)}</td>
                </tr>
            `;
        });
    }
    document.getElementById('histProductData').innerHTML = productHTML || `
        <tr>
            <td colspan="5" class="py-8 text-center text-gray-500">
                <i class="fas fa-box text-gray-300 text-3xl mb-2"></i>
                <p>No product data available</p>
            </td>
        </tr>
    `;
}






// Add click event to Historical Data button
document.addEventListener('DOMContentLoaded', function() {
    const histButton = document.querySelector('button:has(.fa-history)');
    if (histButton) {
        histButton.addEventListener('click', openHistoricalModal);
    }
});
</script>
<<<<<<< HEAD
=======


<!--low and out stock model-->
<!-- Inventory Details Modal -->
<div id="inventoryModal" class="fixed inset-0 bg-gray-600 bg-opacity-50 overflow-y-auto h-full w-full hidden z-50">
    <div class="relative top-20 mx-auto p-5 border w-11/12 max-w-6xl shadow-lg rounded-md bg-white">
        <div class="flex justify-between items-center mb-6 pb-4 border-b">
            <h3 class="text-2xl font-bold text-gray-700">Inventory Details</h3>
            <button onclick="closeInventoryModal()" class="text-gray-400 hover:text-gray-600">
                <i class="fas fa-times text-2xl"></i>
            </button>
        </div>
        
        <div class="grid grid-cols-2 gap-6">
            <!-- In Stock Products Table -->
            <div>
                <div class="flex justify-between items-center mb-3">
                    <h4 class="text-lg font-semibold text-green-600">
                        <i class="fas fa-check-circle mr-2"></i>In Stock Products
                        <span class="bg-green-100 text-green-800 text-sm font-medium ml-2 px-2.5 py-0.5 rounded">
                            <?php echo $in_stock_count; ?>
                        </span>
                    </h4>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full bg-white border border-gray-200">
                        <thead class="bg-green-50">
                            <tr>
                                <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Product</th>
                                <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Stock</th>
                               
                                <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Status</th>
                                 <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">View Details</th>
                            </tr>
                        </thead>
                        <tbody id="inStockTableBody">
                            <!-- In stock products will be loaded here -->
                        </tbody>
                    </table>
                </div>
            </div>
            
            <!-- Low Stock Products Table -->
            <div>
                <div class="flex justify-between items-center mb-3">
                    <h4 class="text-lg font-semibold text-red-600">
                        <i class="fas fa-exclamation-triangle mr-2"></i>Low Stock Products
                        <span class="bg-red-100 text-red-800 text-sm font-medium ml-2 px-2.5 py-0.5 rounded">
                            <?php echo $low_stock_count; ?>
                        </span>
                    </h4>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full bg-white border border-gray-200">
                        <thead class="bg-red-50">
                            <tr>
                                <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Product</th>
                                <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Stock</th>
                                
                                <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Status</th>
                                <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">View details</th>
                            </tr>
                        </thead>
                        <tbody id="lowStockTableBody">
                            <!-- Low stock products will be loaded here -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <div class="mt-6 pt-4 border-t">
            <div class="flex justify-between items-center">
                <div>
                    <span class="text-sm text-gray-600">
                        <i class="fas fa-info-circle mr-1"></i>
                        Click on a <i class="fas fa-eye" ></i> button to view product details
                    </span>
                </div>
                <div class="flex space-x-3">
                    <button onclick="closeInventoryModal()" class="px-4 py-2 bg-gray-200 text-gray-700 rounded hover:bg-gray-300 transition-colors">
                        Close
                    </button>
                    <a href="list_product.php" class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700 transition-colors">
                        <i class="fas fa-external-link-alt mr-2"></i>Manage Products
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
function openInventoryModal() {
    document.getElementById('inventoryModal').classList.remove('hidden');
    loadInventoryDetails();
}

function closeInventoryModal() {
    document.getElementById('inventoryModal').classList.add('hidden');
}

function loadInventoryDetails() {
    // Fetch in-stock products
    fetch('get_in_stock.php')
        .then(response => response.json())
        .then(data => {
            const tableBody = document.getElementById('inStockTableBody');
            tableBody.innerHTML = '';
            
            data.forEach(product => {
                const row = `
                    <tr class="hover:bg-gray-50 cursor-pointer" >
                        <td class="py-3 px-4 border-b">
                            <div class="font-medium text-gray-900">${product.name}</div>
                            <div class="text-sm text-gray-500">${product.category || 'No category'}</div>
                        </td>
                        <td class="py-3 px-4 border-b">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-sm font-medium bg-green-100 text-green-800">
                                ${product.stock_quantity}
                            </span>
                        </td>
                       
                        <td class="py-3 px-4 border-b">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-sm font-medium bg-green-100 text-green-800">
                                <i class="fas fa-check-circle mr-1"></i>Good
                            </span>
                        </td>
                         <td class="py-3 px-4 border-b">
                            <span class="text-sm text-gray-600"> <i class="fas fa-eye" onclick="viewProduct(${product.product_id})"></i></span>
                        </td>
                    </tr>
                `;
                tableBody.innerHTML += row;
            });
        })
        .catch(error => {
            console.error('Error loading in-stock products:', error);
            document.getElementById('inStockTableBody').innerHTML = `
                <tr>
                    <td colspan="4" class="py-4 px-4 text-center text-gray-500">
                        <i class="fas fa-exclamation-triangle mr-2"></i>
                        Failed to load in-stock products
                    </td>
                </tr>
            `;
        });

    // Fetch low-stock products
    fetch('get_out_stock.php')
        .then(response => response.json())
        .then(data => {
            const tableBody = document.getElementById('lowStockTableBody');
            tableBody.innerHTML = '';
            
            data.forEach(product => {
                const statusClass = product.stock_quantity <= 0 ? 
                    'bg-red-100 text-red-800' : 
                    'bg-yellow-100 text-yellow-800';
                const statusText = product.stock_quantity <= 0 ? 
                    'Out of Stock' : 
                    'Low Stock';
                const statusIcon = product.stock_quantity <= 0 ? 
                    'fa-times-circle' : 
                    'fa-exclamation-triangle';
                
                const row = `
                    <tr class="hover:bg-gray-50 cursor-pointer" >
                        <td class="py-3 px-4 border-b">
                            <div class="font-medium text-gray-900">${product.name}</div>
                            <div class="text-sm text-gray-500">${product.category || 'No category'}</div>
                        </td>
                        <td class="py-3 px-4 border-b">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-sm font-medium ${statusClass}">
                                ${product.stock_quantity}
                            </span>
                        </td>
                       
                        <td class="py-3 px-4 border-b">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-sm font-medium ${statusClass}">
                                <i class="fas ${statusIcon} mr-1"></i>${statusText}
                            </span>
                        </td>
                         <td class="py-3 px-4 border-b">
                             <span class="text-sm text-gray-600"> <i class="fas fa-eye" onclick="viewProduct(${product.product_id})"></i></span>
                        </td>
                    </tr>
                `;
                tableBody.innerHTML += row;
            });
        })
        .catch(error => {
            console.error('Error loading low-stock products:', error);
            document.getElementById('lowStockTableBody').innerHTML = `
                <tr>
                    <td colspan="4" class="py-4 px-4 text-center text-gray-500">
                        <i class="fas fa-exclamation-triangle mr-2"></i>
                        Failed to load low-stock products
                    </td>
                </tr>
            `;
        });
}

function viewProduct(productId) {
    window.location.href = `view_product.php?id=${productId}`;
}

// Close modal when clicking outside
document.getElementById('inventoryModal').addEventListener('click', function(e) {
    if (e.target.id === 'inventoryModal') {
        closeInventoryModal();
    }
});

// Close modal with Escape key
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && !document.getElementById('inventoryModal').classList.contains('hidden')) {
        closeInventoryModal();
    }
});
</script>

>>>>>>> 6fc5d4b51f06f7dea2696dd7921aedc0722dd4b0
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<script>
const labels = <?= json_encode($labels) ?>;
const data   = <?= json_encode($data) ?>;

new Chart(document.getElementById('peakHoursChart'), {
    type: 'line',
    data: {
        labels: labels,
        datasets: [{
            label: 'Usage Time (Hours)',
            data: data,

            // 🔥 LINE STYLE
            tension: 0.4,            // zig-zag smoothness
            borderWidth: 3,
            pointRadius: 4,
            pointHoverRadius: 6,
            fill: false,             // no area fill
        }]
    },
    options: {
        responsive: true,
        plugins: {
            legend: {
                display: true,
                position: 'top'
            }
        },
        scales: {
            x: {
                grid: { display: false }
            },
            y: {
                beginAtZero: true,
                grid: {
                    borderDash: [5, 5] // dashed grid (modern)
                },
                title: {
                    display: true,
                    text: 'Hours Used'
                }
            }
        }
    }
});
var ctx = document.getElementById('topItemsChart').getContext('2d');
var topItemsChart = new Chart(ctx, {
    type: 'bar',
    data: {
        labels: <?php echo json_encode($top_item_labels); ?>,
        datasets: [{
            label: 'Revenue',
            data: <?php echo json_encode($top_item_data); ?>,
            backgroundColor: 'rgba(54, 162, 235, 0.6)'
        }]
    },
    options: {
        responsive: true,
        plugins: {
            legend: { display: false }
        },
        scales: {
            y: { beginAtZero: true }
        }
    }
});

</script><script>
function showTablesUsage() {
    var section = document.getElementById('tablesUsageSection');
    section.classList.remove('hidden'); // remove Tailwind hidden class
    // Optional: scroll to it
    section.scrollIntoView({ behavior: 'smooth' });
}
</script>


<<<<<<< HEAD

=======
>>>>>>> 6fc5d4b51f06f7dea2696dd7921aedc0722dd4b0
</body>
</html>