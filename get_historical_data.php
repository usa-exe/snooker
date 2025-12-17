<?php
session_start();
include 'db.php'; 

// Basic session check
if (!isset($_SESSION['admin_name'])) {
    $_SESSION['admin_name'] = "SAEED GUEST"; 
}


// Get POST data
$data = json_decode(file_get_contents('php://input'), true);
$startDate = $data['start_date'] ?? date('Y-m-d', strtotime('-30 days'));
$endDate = $data['end_date'] ?? date('Y-m-d');

try {
    // Initialize response
    $response = [
        'success' => true,
        'summary' => [],
        'tables' => [],
        'expenses' => [],
        'staff' => [],
        'products' => [],
        'charts' => []
    ];
    
    // 1. Get Summary Data
    // Total Income from snooker_sessions
    $sql = "SELECT 
                COUNT(session_id) as total_sessions,
                COALESCE(SUM(session_cost), 0) as total_income
            FROM snooker_sessions 
            WHERE start_time >= ? AND start_time <= ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $startDate, $endDate);
    $stmt->execute();
    $result = $stmt->get_result();
    $incomeData = $result->fetch_assoc();
    
    // Total Expenses
    $sql = "SELECT 
                COUNT(DISTINCT category_id) as expense_categories,
                COALESCE(SUM(amount), 0) as total_expenses
            FROM expanses 
            WHERE expanses_date >= ? AND expanses_date <= ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $startDate, $endDate);
    $stmt->execute();
    $result = $stmt->get_result();
    $expenseData = $result->fetch_assoc();
    
    // POS Revenue
    $sql = "SELECT 
                COUNT(transaction_id) as pos_transactions,
                COALESCE(SUM(total_amount), 0) as pos_revenue
            FROM sales_transactions 
            WHERE transaction_date >= ? AND transaction_date <= ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $startDate, $endDate);
    $stmt->execute();
    $result = $stmt->get_result();
    $posData = $result->fetch_assoc();
    
    // Bookings
    $sql = "SELECT 
                COUNT(booking_id) as booking_count,
                SUM(CASE WHEN status = 'Confirmed' THEN 1 ELSE 0 END) as confirmed_count
            FROM snooker_bookings 
            WHERE booking_date >= ? AND booking_date <= ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $startDate, $endDate);
    $stmt->execute();
    $result = $stmt->get_result();
    $bookingData = $result->fetch_assoc();
    
    // Low stock items
    $sql = "SELECT COUNT(*) as low_stock_items FROM products 
            WHERE stock_quantity <= alert_quantity";
    $stmt = $conn->prepare($sql);
    $stmt->execute();
    $result = $stmt->get_result();
    $inventoryData = $result->fetch_assoc();
    
    // Calculate profit
    $totalIncome = $incomeData['total_income'] + $posData['pos_revenue'];
    $totalProfit = $totalIncome - $expenseData['total_expenses'];
    
    $response['summary'] = [
        'total_income' => $totalIncome,
        'total_expenses' => $expenseData['total_expenses'],
        'total_profit' => $totalProfit,
        'total_sessions' => $incomeData['total_sessions'],
        'expense_categories' => $expenseData['expense_categories'],
        'pos_transactions' => $posData['pos_transactions'],
        'pos_revenue' => $posData['pos_revenue'],
        'booking_count' => $bookingData['booking_count'],
        'booking_confirmed_rate' => $bookingData['booking_count'] > 0 ? 
            round(($bookingData['confirmed_count'] / $bookingData['booking_count']) * 100, 1) : 0,
        'low_stock_items' => $inventoryData['low_stock_items'],
        'inventory_status' => $inventoryData['low_stock_items'] > 5 ? 'Need Restock' : 
                             ($inventoryData['low_stock_items'] > 0 ? 'Low Stock' : 'Good')
    ];
    
    // 2. Get Table Usage Data
    $sql = "SELECT 
                st.table_name,
                COUNT(ss.session_id) as total_sessions,
                COALESCE(SUM(ss.total_time_minutes)/60, 0) as total_hours,
                COALESCE(SUM(ss.final_amount), 0) as total_income
            FROM snooker_tables st
            LEFT JOIN snooker_sessions ss ON st.id = ss.table_id
                AND ss.start_time >= ? AND ss.start_time <= ?
            WHERE st.is_active = 1
            GROUP BY st.id, st.table_name
            ORDER BY total_income DESC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $startDate, $endDate);
    $stmt->execute();
    $result = $stmt->get_result();
    $response['tables'] = $result->fetch_all(MYSQLI_ASSOC);
    
    // 3. Get Expense Categories
    $sql = "SELECT 
                ec.category_name,
                COALESCE(SUM(e.amount), 0) as total_amount
            FROM expanses_categories ec
            LEFT JOIN expanses e ON ec.category_id = e.category_id
                AND e.expanses_date >= ? AND e.expanses_date <= ?
            GROUP BY ec.category_id, ec.category_name
            HAVING total_amount > 0
            ORDER BY total_amount DESC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $startDate, $endDate);
    $stmt->execute();
    $result = $stmt->get_result();
    $response['expenses'] = $result->fetch_all(MYSQLI_ASSOC);
    
    // 4. Get Staff Performance
    $sql = "SELECT 
                u.id,
                u.name,
                u.username,
                u.role,
                COUNT(DISTINCT ss.session_id) as total_sessions,
                COALESCE(SUM(ss.session_cost), 0) as total_revenue,
                COUNT(DISTINCT DATE(ss.start_time)) as days_active
            FROM users u
            LEFT JOIN snooker_sessions ss ON u.id = ss.id
                AND ss.start_time >= ? AND ss.start_time <= ?
                AND ss.status = 'Completed' 
            WHERE u.status = 'Active'
            GROUP BY u.id, u.name, u.username, u.role
            HAVING total_sessions > 0
            ORDER BY total_revenue DESC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $startDate, $endDate);
    $stmt->execute();
    $result = $stmt->get_result();
    $response['staff'] = $result->fetch_all(MYSQLI_ASSOC);
    
    // 5. Get Product Performance
    $sql = "SELECT 
    p.name,
    p.category,
    p.selling_price,
    COALESCE(SUM(si.quantity), 0) as total_sold,
    COALESCE(SUM(si.quantity * si.price_per_unit), 0) as total_revenue
FROM products p
LEFT JOIN session_items si ON p.name = si.item_name
LEFT JOIN snooker_sessions ss ON si.session_id = ss.session_id
    AND ss.status = 'Completed'
    AND ss.start_time >= ? AND ss.start_time <= ?
WHERE p.is_active = 1
GROUP BY p.product_id, p.name, p.category, p.selling_price
HAVING total_sold > 0
ORDER BY total_revenue DESC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $startDate, $endDate);
    $stmt->execute();
    $result = $stmt->get_result();
    $response['products'] = $result->fetch_all(MYSQLI_ASSOC);
    
   
    
    echo json_encode($response);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Error: ' . $e->getMessage()
    ]);
}
?>