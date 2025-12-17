<?php
session_start();
include 'db.php';

header('Content-Type: application/json');

// Check if only count is requested
$countOnly = isset($_GET['count_only']) && $_GET['count_only'] == '1';

// Fetch low stock items
$low_stock_query = "
    SELECT product_id, name, stock_quantity, alert_quantity 
    FROM products 
    WHERE stock_quantity <= alert_quantity 
    AND stock_quantity > 0 
    AND is_active = 1 
    AND is_service_product = 0
    ORDER BY stock_quantity ASC
    LIMIT 10
";
$low_stock_result = $conn->query($low_stock_query);
$low_stock_items = [];
while ($row = $low_stock_result->fetch_assoc()) {
    $low_stock_items[] = $row;
}
$low_stock_count = count($low_stock_items);

// Fetch out of stock items
$out_of_stock_query = "
    SELECT product_id, name, stock_quantity
    FROM products 
    WHERE stock_quantity = 0 
    AND is_active = 1 
    AND is_service_product = 0
    ORDER BY name ASC
    LIMIT 10
";
$out_of_stock_result = $conn->query($out_of_stock_query);
$out_of_stock_items = [];
while ($row = $out_of_stock_result->fetch_assoc()) {
    $out_of_stock_items[] = $row;
}
$out_of_stock_count = count($out_of_stock_items);

if ($countOnly) {
    // Return only counts for badge update
    echo json_encode([
        'success' => true,
        'low_stock_count' => $low_stock_count,
        'out_of_stock_count' => $out_of_stock_count
    ]);
} else {
    // Return full data for dropdown
    echo json_encode([
        'success' => true,
        'low_stock_items' => $low_stock_items,
        'low_stock_count' => $low_stock_count,
        'out_of_stock_items' => $out_of_stock_items,
        'out_of_stock_count' => $out_of_stock_count
    ]);
}

$conn->close();
?>