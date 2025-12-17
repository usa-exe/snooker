<?php
session_start();
include 'db.php'; 

// Basic session check
if (!isset($_SESSION['admin_name'])) {
    $_SESSION['admin_name'] = "SAEED GUEST"; 
}


header('Content-Type: application/json');

$result = $conn->query("
    SELECT product_id, name, category, stock_quantity, 
           COALESCE(alert_quantity, 10) as alert_quantity
    FROM products 
    WHERE is_active = 1 
    AND stock_quantity <= COALESCE(alert_quantity, 10)
    ORDER BY stock_quantity ASC, name ASC
");

$products = [];
while ($row = $result->fetch_assoc()) {
    $products[] = $row;
}

echo json_encode($products);
$conn->close();
?>