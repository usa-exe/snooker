<?php
session_start();
if (!isset($_SESSION['admin_name'])) {
    header("Location: index.php");
    exit;
}
include 'db.php';
 
// Get admin name from session
$admin_name = $_SESSION['admin_name'] ?? 'Admin';

// --- 1. Determine Report Scope ---

$report_type = 'monthly'; // Force monthly only
$date_param = $_GET['date'] ?? date('Y-m'); // Default to current month

$report_title = 'Monthly Financial Report';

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

//total profit

$total_profit = $total_income - $total_expenses;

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
    }
}
// --- 1. Get Total Number of Tables ---
$total_tables_query = "SELECT COUNT(id) AS total FROM snooker_tables WHERE is_active = 1";
$total_tables_result = $conn->query($total_tables_query);
$total_tables_data = $total_tables_result->fetch_assoc();
$total_tables = (int)($total_tables_data['total'] ?? 0);

// --- 2. Get Active (Occupied) Tables ---
$active_tables_query = "SELECT COUNT(id) AS active_count FROM snooker_tables WHERE status = 'Occupied' AND is_active = 1";
$active_tables_result = $conn->query($active_tables_query);
$active_tables_data = $active_tables_result->fetch_assoc();
$active_tables = (int)($active_tables_data['active_count'] ?? 0);

$free_tables = $total_tables - $active_tables;
$availability_percent = 0;

if ($total_tables > 0) {
    $availability_percent = round(($free_tables / $total_tables) * 100);
}

// --- 3. Get Today's Revenue - FIXED ---
// IMPORTANT: We use final_amount which should be the total (table + items)
$today = date('Y-m-d');

// Query to sum up final_amount for completed sessions today
$stmt_revenue = $conn->prepare("
    SELECT 
        COALESCE(SUM(final_amount), 0) AS total_revenue,
        COALESCE(COUNT(*), 0) AS session_count
    FROM snooker_sessions 
    WHERE status = 'Completed' 
    AND DATE(end_time) = ?
");
$stmt_revenue->bind_param("s", $today);
$stmt_revenue->execute();
$revenue_result = $stmt_revenue->get_result();
$revenue_data = $revenue_result->fetch_assoc();
$stmt_revenue->close();

$total_revenue_today = (float)($revenue_data['total_revenue'] ?? 0.00);
$session_count_today = (int)($revenue_data['session_count'] ?? 0);
$daily_target = 6000.00; // Increased from 600 to 6000 for realistic target

// --- 4. Get Upcoming Bookings ---
$upcoming_bookings_count = 0;
$stmt_upcoming = $conn->prepare("
    SELECT COUNT(*) as count
    FROM snooker_bookings
    WHERE status = 'Confirmed'
    AND CONCAT(booking_date, ' ', start_time) > NOW()
");

if ($stmt_upcoming) {
    $stmt_upcoming->execute();
    $result = $stmt_upcoming->get_result();
    $row = $result->fetch_assoc();
    $upcoming_bookings_count = $row['count'] ?? 0;
    $stmt_upcoming->close();
}

// --- 5. Get Total Users ---
$result = $conn->query("SELECT COUNT(*) AS total_users FROM users");
$total_users = 0;
if($result){
    $row = $result->fetch_assoc();
    $total_users = $row['total_users'] ?? 0;
}

// Currency
$currency_symbol = 'PKR';

// Sample peak hours (only if no peak data)
   // Clear arrays first
$peak_hours = [];
$peak_hour_labels = [];
$peak_hour_data = [];


  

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

// --- 5. Fetch Top Selling Items ---
$top_items = [];
$top_item_labels = [];
$top_item_data = [];

// Check if session_items table exists
$check_items = $conn->query("SHOW TABLES LIKE 'session_items'");
if ($check_items->num_rows > 0) {
    // Use multiplication to calculate total revenue
    $stmt_items = $conn->prepare("
        SELECT 
            si.item_name,
            p.category,
            p.selling_price,
            SUM(si.quantity) as total_quantity,
            SUM(si.quantity * si.price_per_unit) as total_revenue
        FROM session_items si
        JOIN snooker_sessions ss ON si.session_id = ss.session_id
        LEFT JOIN products p ON si.item_name = p.name
        WHERE ss.status = 'Completed' AND $sql_date_condition
        GROUP BY si.item_name, p.category, p.selling_price
        ORDER BY total_revenue DESC
        LIMIT 10
    ");
    
    if ($stmt_items) {
        $stmt_items->bind_param($sql_bind_type, $sql_bind_param);
        $stmt_items->execute();
        $items_result = $stmt_items->get_result();
        
        while($row = $items_result->fetch_assoc()) {
            $top_items[] = $row;
            $top_item_labels[] = $row['item_name'];
            $top_item_data[] = (float)$row['total_revenue'];
        }
        $stmt_items->close();
    }
}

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

  
date_default_timezone_set('Asia/Karachi');

$view = $_GET['view'] ?? 'daily';

$labels = [];
$data   = [];

if ($view === 'monthly') {

    // 🟢 MONTHLY
    $month = date('m');
    $year  = date('Y');

    $sql = "
    SELECT 
        DAY(CONVERT_TZ(start_time,'+00:00','+05:00')) AS label,
        SUM(
            TIMESTAMPDIFF(
                MINUTE,
                start_time,
                IFNULL(end_time, NOW())
            )
        ) AS minutes
    FROM snooker_sessions
    WHERE status='Completed'
      AND MONTH(CONVERT_TZ(start_time,'+00:00','+05:00')) = $month
      AND YEAR(CONVERT_TZ(start_time,'+00:00','+05:00')) = $year
    GROUP BY label
    ORDER BY label
    ";

    $result = $conn->query($sql);

    $days = cal_days_in_month(CAL_GREGORIAN, $month, $year);
    $temp = array_fill(1, $days, 0);

    while ($row = $result->fetch_assoc()) {
        $temp[$row['label']] = round($row['minutes'] / 60, 2);
    }

    for ($i=1; $i <= $days; $i++) {
        $labels[] = "Day $i";
        $data[]   = $temp[$i];
    }

} else {

    // 🔵 DAILY
    $sql = "
    SELECT 
        HOUR(CONVERT_TZ(start_time,'+00:00','+05:00')) AS label,
        SUM(
            TIMESTAMPDIFF(
                MINUTE,
                start_time,
                IFNULL(end_time, NOW())
            )
        ) AS minutes
    FROM snooker_sessions
    WHERE status='Completed'
    GROUP BY label
    ORDER BY label
    ";

    $result = $conn->query($sql);

    $temp = array_fill(0, 24, 0);

    while ($row = $result->fetch_assoc()) {
        $temp[$row['label']] = round($row['minutes'] / 60, 2);
    }

    for ($h=0; $h<24; $h++) {
        $hour12 = ($h % 12 == 0) ? 12 : $h % 12;
        $ampm   = ($h < 12) ? 'AM' : 'PM';
        $labels[] = "$hour12 $ampm";
        $data[]   = $temp[$h];
    }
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
<html>
<head>
    <title>DASHBOARD</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
    <style>
        .snooker-shadow {
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        }
        .card-glow:hover {
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
        }
        .text-snooker-green {
            color: #2E8B57;
        }
        .border-snooker-accent {
            border-color: #DC143C;
        }
         .chart-container {
            position: relative;
            height: 250px;
            width: 100%;
            background: white;
            border-radius: 0.75rem;
        }
    </style>
</head>
<body class="bg-blue-100 font-sans">

  <!-- Sidebar -->
  <?php include 'layout/sidebar.php'; ?>

  <!-- Main Content Area -->
   <main class="flex-1 ml-0 lg:ml-64  p-6 main-content">
    
    <!-- Header -->
    <?php include "layout/header.php"; ?>

    <!-- Main Content -->
    <main class="pt-16 p-6">
      
      <!-- Page Content -->
      <div id="content-area" class="space-y-2 bg-blue-100 p-6 rounded-lg">
          <h1 class="text-3xl font-bold mb-1 text-gray-800">
            Welcome, <?php echo htmlspecialchars($admin_name); ?>! 👋
          </h1>
          <p class="text-gray-600">Here's your quick overview dashboard</p>
          
          <!-- 1. Key Metrics Cards -->
          <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-2">
              
              <!-- Card 1: Active Tables -->
              <div class="bg-white p-4 rounded-lg snooker-shadow card-glow border-t-4 border-snooker-accent">
                  <p class="text-xs text-gray-500 font-medium">Active Tables</p>
                  <p class="text-3xl font-extrabold text-snooker-green mt-1">
                      <span id="active-count-display"><?php echo $active_tables; ?></span> 
                      / 
                      <span id="total-count-display"><?php echo $total_tables; ?></span>
                  </p>
                  <p class="text-[10px] text-gray-400 mt-1">
                      <span id="availability-percent-display"><?php echo $availability_percent; ?></span>% availability 
                      (<span id="free-count-display"><?php echo $free_tables; ?></span> free)
                  </p>
              </div>

              <!-- Card 2: Total Revenue Today - FIXED -->
              <div class="bg-white p-4 rounded-lg snooker-shadow card-glow border-t-4 border-green-500">
                  <p class="text-xs text-gray-500 font-medium">Revenue Today</p>
                  <p class="text-3xl font-extrabold text-green-700 mt-1">
                      <?php 
                          $formatted_revenue = number_format($total_revenue_today, 2);
                          $parts = explode('.', $formatted_revenue);
                          echo $currency_symbol . ' ' . $parts[0];
                      ?>
                      <span class="text-xl">.<?php echo $parts[1]; ?></span>
                  </p>
                  <p class="text-[10px] text-gray-400 mt-1">
                      Target: <?php echo $currency_symbol . ' ' . number_format($daily_target, 2); ?><br>
                      Sessions: <?php echo $session_count_today; ?>
                  </p>
              </div>

              <!-- Card 3: Upcoming Bookings -->
              <div class="bg-white p-4 rounded-lg shadow-lg card-glow border-t-4 border-blue-500">
                  <p class="text-xs text-gray-500 font-medium">Upcoming Bookings</p>
                  <p class="text-3xl font-extrabold text-blue-700 mt-1"><?php echo $upcoming_bookings_count; ?></p>
                  <p class="text-[10px] text-gray-400 mt-1">For the next 24 hours</p>
              </div>

              <!-- Card 4: All Users -->
              <div class="bg-white p-3 rounded-lg snooker-shadow card-glow border-t-4 border-purple-500">
                  <p class="text-xs text-gray-500 font-medium">All Users</p>
                  <p class="text-3xl font-extrabold text-purple-700 mt-1"><?php echo $total_users; ?></p>
                  <p class="text-[10px] text-gray-400 mt-1">Active sign-ups</p>
              </div>

               <!-- Card 5: Financial Crad  -->
              <div class="bg-white p-3 rounded-lg snooker-shadow card-glow border-t-4 border-purple-500">
                  <p class="text-xs text-gray-500 font-medium">Total Session Income</p>
                  <p class="text-xl font-extrabold text-purple-500 mt-1"> PKR <?php echo number_format($total_income, 2); ?></p>
                  <p class="text-[10px] text-gray-400 mt-1"> <?php echo $total_sessions; ?> sessions</p>
              </div>
                   <!-- Card 6: Total Expense -->
               <div class="bg-white p-3 rounded-lg snooker-shadow card-glow border-t-4 border-blue-500">
                  <p class="text-xs text-gray-500 font-medium">Total Expense</p>
                  <p class="text-xl font-extrabold text-red-500 mt-1">  PKR <?php echo number_format($total_expenses, 2); ?></p>
                  <p class="text-[10px] text-gray-400 mt-1">   <?php echo COUNT($expense_categories); ?> categories</p>
              </div>

                <!-- Card 6: Net profit-->
               <div class="bg-white p-3 rounded-lg snooker-shadow card-glow border-t-4 border-yellow-500">
                  <p class="text-xs text-gray-500 font-medium">Net Profit</p>
                  <p class="text-xl font-extrabold text-green-500 mt-1">  PKR <?php echo number_format($total_profit, 2); ?></p>
                   <div class="flex items-center justify-between mb-4">
                          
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
              </div>

               <!-- Card 6: POS sale card -->
               <div class="bg-white p-3 rounded-lg snooker-shadow card-glow border-t-4 border-blue-500">
                  <p class="text-xs text-gray-500 font-medium">POS Sale</p>
                  <p class="text-xl font-extrabold text-red-500 mt-1">  PKR <?php echo number_format($pos_sales['pos_revenue'] ??  2); ?></p>
                  <p class="text-[10px] text-gray-400 mt-1">    <?php echo $pos_sales['total_transactions']  ?? 0; ?> transactions</p>
              </div>
          </div>

          <!-- 2. Detailed Table Status Table -->
          <div class="bg-white rounded-xl p-6 snooker-shadow mt-2">
              <!-- Header -->
              <div class="flex justify-between items-center mb-9">
                  <h2 class="text-2xl font-bold text-snooker-green">Tables Management</h2>
                  <button onclick="openAddTableModal()" 
                         class="px-4 py-2 bg-blue-800 text-white rounded-lg font-semibold hover:bg-green-700 transition">
                      + Add Table
                  </button>
              </div>

              <!-- Table -->
              <div class="overflow-x-auto">
                  <table class="min-w-full border border-gray-300 rounded-lg">
                      <!-- Table Head -->
                      <thead class="bg-gray-100">
                          <tr>
                              <th class="px-6 py-3 border-b text-left font-semibold text-gray-600">Table Name</th>
                              <th class="px-6 py-3 border-b text-left font-semibold text-gray-600">Rate / Hour</th>
                              <th class="px-6 py-3 border-b text-left font-semibold text-gray-600">Century Rate</th>
                              <th class="px-6 py-3 border-b text-left font-semibold text-gray-600">Status</th>
                              <th class="px-6 py-3 border-b text-left font-semibold text-gray-600">Edit</th>
                              <th class="px-6 py-3 border-b text-left font-semibold text-gray-600">Action</th>
                          </tr>
                      </thead>

                      <!-- Table Body -->
                      <tbody>
                      <?php
                      $sql = "SELECT * FROM snooker_tables WHERE is_active = 1 ORDER BY id ASC";
                      $result = $conn->query($sql);

                      if ($result->num_rows > 0) {
                          while ($row = $result->fetch_assoc()) {
                              $table_id = $row['id'];
                              $status = $row['status'];

                              // Determine Status Badge
                              $status_badge = '';
                              $action_button = '';
                              
                              if ($status == "Occupied") {
                                  // Check for the active session ID

                                 // Line 155-163: Fix the session_id query
<<<<<<< HEAD
                                $session_stmt = $conn->prepare("
                                    SELECT session_id 
                                    FROM snooker_sessions 
                                    WHERE table_id = ? 
                                    AND status = 'Active'
                                    LIMIT 1
                                ");
=======
$session_stmt = $conn->prepare("
    SELECT session_id 
    FROM snooker_sessions 
    WHERE table_id = ? 
    AND status = 'Active'
    LIMIT 1
");
                 $session_stmt = $conn->prepare("
                                      SELECT session_id 
                                      FROM snooker_sessions 
                                      WHERE table_id = ? 
                                      AND status = 'Active'
                                      LIMIT 1
                                  ");

>>>>>>> 6fc5d4b51f06f7dea2696dd7921aedc0722dd4b0
                                  $session_stmt->bind_param("i", $table_id);
                                  $session_stmt->execute();
                                  $session_result = $session_stmt->get_result();
                                  $session_data = $session_result->fetch_assoc();
                                  $session_id = $session_data['session_id'] ?? null;
                                  $session_stmt->close();
                                  
                                  $status_badge = '<span class="px-2 py-1 bg-red-100 text-red-700 text-xs font-bold rounded">Occupied</span>';
                                  
                                  // Action button for OCCUPIED table
                                  if ($session_id) {
                                      $action_button = '
                                          <a href="table_view.php?table_id=' . $table_id . '&session_id=' . $session_id . '" 
                                             class="bg-blue-500 text-white px-3 py-1 rounded text-sm hover:bg-blue-600 transition">
                                              Manage Session
                                          </a>';
                                  } else {
                                      $action_button = '
                                          <button onclick="startSession(' . $table_id . ')" 
                                                  class="bg-green-600 text-white px-3 py-1 rounded text-sm hover:bg-green-700 transition">
                                              Fix & Start
                                          </button>';
                                  }
                                  
                              } else {
                                  // Status is 'Free'
                                  $status_badge = '<span class="px-2 py-1 bg-green-100 text-green-700 text-xs font-bold rounded">Free</span>';
                                  
                                  // Action button for FREE table
                                  $action_button = '
                                      <button onclick="startSession(' . $table_id . ')" 
                                              class="bg-green-600 text-white px-3 py-1 rounded text-sm hover:bg-green-700 transition">
                                          Start Session
                                      </button>';
                              }
                              
                              ?>
                              <tr>
                                  <td class="px-6 py-4 text-gray-700"><?php echo htmlspecialchars($row['table_name']); ?></td>
                                  <td class="px-6 py-4 text-gray-700"><?php echo htmlspecialchars($row['rate_per_hour']); ?> PKR</td>
                                  <td class="px-6 py-4 text-gray-700"><?php echo htmlspecialchars($row['century_rate']); ?> PKR/min</td>
                                  <td class="px-6 py-4"><?php echo $status_badge; ?></td>
                                  <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                      <a href="view_tables.php?id=<?php echo $row['id']; ?>" class="text-indigo-600 hover:text-indigo-900 transition">
                                          ✏️ Edit
                                      </a>
                                  </td>
                                  <td class="px-6 py-4">
                                      <?php echo $action_button; ?>
                                  </td>
                              </tr>
                              <?php
                          }
                      } else {
                          ?>
                          <tr>
                              <td colspan="6" class="text-center py-4 text-gray-500">
                                  No Tables Added Yet
                              </td>
                          </tr>
                          <?php
                      }
                      ?>
                      </tbody>
                  </table>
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
            Peak Hours Analysis
        </h3>
        <div class="flex space-x-2">
            <span class="px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-sm">
                Busiest: 
                <?php 
                    if (!empty($peak_hour_data) && !empty($peak_hour_labels)) {
                        $busiest = max($peak_hour_data);
                        $busiest_index = array_search($busiest, $peak_hour_data);
                        echo $peak_hour_labels[$busiest_index] ?? 'N/A';
                    } else {
                        echo 'No data';
                    }
                ?>
            </span>
        </div>
    </div>
    <div class="chart-container">
        <canvas id="peakHoursChart"></canvas>
    </div>
    <p class="text-sm text-gray-500 mt-4 text-center">
        Session distribution throughout the day
    </p>
</div>
                    
                    <!-- Top Selling Items -->
                    <div class="bg-white rounded-xl shadow-md p-6">
                        <div class="flex items-center justify-between mb-6">
                            <h3 class="text-xl font-bold text-gray-800">
                                <i class="fas fa-shopping-cart text-snooker-accent mr-2"></i>
                                Top Selling Items
                            </h3>
                            <div class="flex space-x-2">
                                <span class="px-3 py-1 bg-green-100 text-green-800 rounded-full
                                 text-sm">
                                    Top: <?php echo $top_items[0]['item_name'] ?? 'No data'; ?>
                                </span>
                            </div>
                        </div>
                        <div class="chart-container">
                            <canvas id="topItemsChart"></canvas>
                        </div>
                        <p class="text-sm text-gray-500 mt-4 text-center">
                            Revenue from food and beverage items
                        </p>
                    </div>
                </div>

                </div>
      </div>
    </main>
  </div>
 
<!-- Add Table Modal -->
<div id="addTableModal" class="fixed inset-0 bg-black bg-opacity-50 hidden z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-lg shadow-xl w-full max-w-md max-h-[90vh] overflow-y-auto">
        <div class="p-6">
            <div class="flex justify-between items-center mb-2">
                <h3 class="text-2xl font-bold text-gray-800">➕ Add New Snooker Table</h3>
                <button onclick="closeAddTableModal()" class="text-gray-500 hover:text-gray-700">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>
            
            <!-- Message Display -->
            <div id="addTableMessageContainer" class="mb-4 hidden"></div>
            
            <!-- Form -->
            <form id="addTableForm" class="space-y-4">
                <div>
                    <label class="block text-gray-700 font-medium mb-1">Table Name</label>
                    <input type="text" name="table_name" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-2 focus:ring-orange-600">
                </div>
                <div>
                    <label class="block text-gray-700 font-medium mb-1">Rate (per hour)</label>
                    <input type="number" name="rate_hour" step="0.01" required min="0"
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-2 focus:ring-orange-600">
                </div>
                <div>
                    <label class="block text-gray-700 font-medium mb-1">Century Rate (per minute)</label>
                    <input type="number" name="century_rate" step="0.01" required min="0"
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-2 focus:ring-orange-600">
                </div>
                
                <div class="flex justify-between pt-4 border-t">
                    <button type="button" onclick="closeAddTableModal()"
                            class="px-4 py-2 bg-gray-300 text-gray-700 rounded hover:bg-gray-400 transition">
                        Cancel
                    </button>
                    <button type="submit" 
                            class="px-4 py-2 bg-blue-900 text-white rounded hover:bg-blue-700 transition">
                        Save Table
                    </button>
                </div>
            </form>
        </div>
    </div>
                    </div>


  
               

<script>
    // Function to update the clock
    const updateClock = () => {
        const now = new Date();
        const timeOptions = { hour: '2-digit', minute: '2-digit', hour12: true };
        const dateOptions = { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' };

        document.getElementById('current-time').textContent = now.toLocaleTimeString('en-US', timeOptions);
        document.getElementById('current-date').textContent = now.toLocaleDateString('en-US', dateOptions);
    };

    // Initialize clock and set interval
    updateClock();
    setInterval(updateClock, 60000); // Update every minute

    // --- Function to Fetch and Update Data ---
    function updateDashboardData() {
        const xhr = new XMLHttpRequest();
        xhr.open('GET', 'fetch_data_ajax.php', true);
        xhr.onload = function () {
            if (this.status === 200) {
                try {
                    const data = JSON.parse(this.responseText);
                    
                    // Update the Active Tables Card
                    document.getElementById('active-count-display').textContent = data.active_tables;
                    document.getElementById('total-count-display').textContent = data.total_tables;
                    document.getElementById('availability-percent-display').textContent = data.availability_percent;
                    document.getElementById('free-count-display').textContent = data.free_tables;

                    console.log('Dashboard data updated successfully.');

                } catch (e) {
                    console.error('Error parsing JSON response:', e);
                }
            } else {
                console.error('AJAX request failed. Status:', this.status);
            }
        };
        xhr.send();
    }

    // Start the Polling - Update every 5 seconds
    setInterval(updateDashboardData, 5000); 
    updateDashboardData(); // Run once on page load
    
    function createToaster(config) {
        return function(notification) {
            let div = document.createElement("div");
            div.className = `fixed ${config.theme === "dark" ? "bg-gray-800 text-white":"bg-grey-100 text-black"}  px-6 py-3 rounded shadow-lg pointer-events-none 
                ${config.positionX === "right" ? "right-10" : "left-10"} 
                ${config.positionY === "top" ? "top-10" : "bottom-10"}`;
            div.textContent = notification;
            document.body.appendChild(div);
            setTimeout(() => {
                div.remove();
            }, (config.duration || 3) * 1000);
        };
    }

    let toaster = createToaster({
        positionX: "right",
        positionY: "bottom",
        theme:"dark",
        duration: 3
    });

    toaster("Software is under Team development!");
</script>

<script>
    // Add Table Modal Functions
    function openAddTableModal() {
        document.getElementById('addTableModal').classList.remove('hidden');
        document.body.style.overflow = 'hidden';
    }

    function closeAddTableModal() {
        document.getElementById('addTableModal').classList.add('hidden');
        document.body.style.overflow = 'auto';
        resetAddTableForm();
    }

    function resetAddTableForm() {
        document.getElementById('addTableForm').reset();
        const messageContainer = document.getElementById('addTableMessageContainer');
        messageContainer.classList.add('hidden');
        messageContainer.innerHTML = '';
    }

    // Handle form submission with AJAX
    document.addEventListener('DOMContentLoaded', function() {
        const addTableForm = document.getElementById('addTableForm');
        if (addTableForm) {
            addTableForm.addEventListener('submit', function(e) {
                e.preventDefault();
                
                // Show loading state
                const submitBtn = document.querySelector('#addTableForm button[type="submit"]');
                const originalText = submitBtn.innerHTML;
                submitBtn.innerHTML = `
                    <span class="flex items-center">
                        <svg class="animate-spin h-5 w-5 mr-2 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                        </svg>
                        Saving...
                    </span>
                `;
                submitBtn.disabled = true;
                
                // Get form data
                const formData = new FormData(this);
                formData.append('add_table', 'true');
                
                // Send AJAX request
                fetch('add_table.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.text())
                .then(data => {
                    // Restore button
                    submitBtn.innerHTML = originalText;
                    submitBtn.disabled = false;
                    
                    // Show message
                    const messageContainer = document.getElementById('addTableMessageContainer');
                    messageContainer.classList.remove('hidden');
                    
                    if (data.includes('🎉') || data.includes('successfully')) {
                        messageContainer.innerHTML = `<div class="p-3 bg-green-100 text-green-700 border border-green-300 rounded">${data}</div>`;
                        
                        // Reset form and close modal after 2 seconds
                        setTimeout(() => {
                            resetAddTableForm();
                            closeAddTableModal();
                            
                            // Refresh the page to show new table
                            setTimeout(() => {
                                location.reload();
                            }, 500);
                        }, 2000);
                    } else {
                        messageContainer.innerHTML = `<div class="p-3 bg-red-100 text-red-700 border border-red-300 rounded">${data}</div>`;
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    submitBtn.innerHTML = originalText;
                    submitBtn.disabled = false;
                    
                    const messageContainer = document.getElementById('addTableMessageContainer');
                    messageContainer.classList.remove('hidden');
                    messageContainer.innerHTML = `<div class="p-3 bg-red-100 text-red-700 border border-red-300 rounded">Network error. Please try again.</div>`;
                });
            });
        }
        
        // Close modal when clicking outside
        const modal = document.getElementById('addTableModal');
        if (modal) {
            modal.addEventListener('click', function(e) {
                if (e.target.id === 'addTableModal') {
                    closeAddTableModal();
                }
            });
        }
        
        // Close modal with Escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeAddTableModal();
            }
        });
    });

    // Function to start a new session - FIXED VERSION
    async function startSession(tableId) {
        if (!confirm('Start a new session on this table?')) {
            return;
        }

        
        // Show loading
        const button = event.target;
        const originalText = button.innerHTML;
        button.innerHTML = `
            <span class="flex items-center">
                <svg class="animate-spin h-4 w-4 mr-2 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>
                Starting...
            </span>
        `;
        button.disabled = true;
        
        try {
            // Create form data
            const formData = new FormData();
            formData.append('table_id', tableId);
            formData.append('user_id', 1); // Admin user
            formData.append('rate_type', 'Normal');
            formData.append('booking_duration', 1);
            
            // Send AJAX request to start session
            const response = await fetch('api_start_session.php', {
                method: 'POST',
                body: formData
            });
            
            if (!response.ok) {
                throw new Error('Network response was not ok');
            }
            
            const data = await response.json();
            
            if (data.success) {
                // Success - redirect to table view
                window.location.href = `table_view.php?table_id=${tableId}&session_id=${data.session_id}`;
            } else {
                alert('Error: ' + data.message);
                // Restore button
                button.innerHTML = originalText;
                button.disabled = false;
            }
            
        } catch (error) {
            console.error('Error:', error);
            // Restore button first
            button.innerHTML = originalText;
            button.disabled = false;
            // Then show alert
            alert('Network error. Please check console for details. Error: ' + error.message);
        }
    }
  // Function to start a new session - CORRECTED VERSION
async function startSession(tableId) {
    console.log('Starting session for table:', tableId);
    
    if (!confirm('Start a new session on this table?')) {
        return;
    }

    // Show loading
    const button = event.target;
    const originalText = button.innerHTML;
    button.innerHTML = `
        <span class="flex items-center">
            <svg class="animate-spin h-4 w-4 mr-2 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
            </svg>
            Starting...
        </span>
    `;
    button.disabled = true;
    
    try {
        // Create form data
        const formData = new FormData();
        formData.append('table_id', tableId);
        formData.append('user_id', 1);
        formData.append('rate_type', 'Normal');
        formData.append('booking_duration', 1);
        
        console.log('Sending request to api_start_session.php...');
        
        // Send AJAX request to start session
        const response = await fetch('api_start_session.php', {
            method: 'POST',
            body: formData
        });
        
        console.log('Response status:', response.status);
        const data = await response.json();
        console.log('Response data:', data);
        
        if (data.success) {
            // Success - redirect to table view
            alert('Session started successfully!');
            window.location.href = `table_view.php?table_id=${tableId}&session_id=${data.session_id}`;
        } else {
            alert('Error: ' + data.message);
            // Restore button
            button.innerHTML = originalText;
            button.disabled = false;
        }
        
    } catch (error) {
        console.error('Error:', error);
        // Restore button
        button.innerHTML = originalText;
        button.disabled = false;
        alert('Network error. Please check console for details. Error: ' + error.message);
    }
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
                    labels: <?php echo $json_peak_labels; ?>,
                    datasets: [{
                        label: 'Number of Sessions',
                        data: <?php echo $json_peak_data; ?>,
                        backgroundColor: 'rgba(59, 130, 246, 0.1)',
                        borderColor: 'rgba(59, 130, 246, 1)',
                        borderWidth: 3,
                        fill: true,
                        tension: 0.4,
                        pointBackgroundColor: 'rgba(59, 130, 246, 1)',
                        pointBorderColor: '#fff',
                        pointBorderWidth: 2,
                        pointRadius: 6,
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            display: false
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'Number of Sessions'
                            }
                        },
                        x: {
                            title: {
                                display: true,
                                text: 'Time of Day'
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



</script>

</body>
</html>