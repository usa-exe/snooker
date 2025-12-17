<?php
session_start();
include 'db.php';

header('Content-Type: application/json');

$item_id = $_POST['item_id'] ?? 0;
$session_id = $_POST['session_id'] ?? 0;

if (!$item_id || !$session_id) {
    echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
    exit;
}

// Start transaction
$conn->begin_transaction();

try {
    // 1. Get item details (no product restore since there's no product_id link)
    $stmt = $conn->prepare("
        SELECT * 
        FROM session_items 
        WHERE session_item_id = ? AND session_id = ?
    ");
    $stmt->bind_param("ii", $item_id, $session_id);
    $stmt->execute();
    $item = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    if (!$item) {
        throw new Exception('Item not found in this session');
    }
    
    // Note: Since session_items doesn't have product_id, we cannot restore stock
    // If you need stock management, you'll need to add product_id to session_items
    // or maintain stock separately
    
    // 2. Remove the item
    $delete_stmt = $conn->prepare("DELETE FROM session_items WHERE session_item_id = ? AND session_id = ?");
    $delete_stmt->bind_param("ii", $item_id, $session_id);
    $delete_stmt->execute();
    $delete_stmt->close();
    
    // 3. Calculate new items total
    $total_stmt = $conn->prepare("
        SELECT COALESCE(SUM(quantity * price_per_unit), 0) as total 
        FROM session_items 
        WHERE session_id = ?
    ");
    $total_stmt->bind_param("i", $session_id);
    $total_stmt->execute();
    $total_result = $total_stmt->get_result();
    $new_total = $total_result->fetch_assoc()['total'] ?? 0;
    $total_stmt->close();
    
    // 4. Get updated items list
    $items_stmt = $conn->prepare("
        SELECT session_item_id, item_name, quantity, price_per_unit, 
               (quantity * price_per_unit) AS total_item_price
        FROM session_items 
        WHERE session_id = ?
        ORDER BY session_item_id DESC
    ");
    $items_stmt->bind_param("i", $session_id);
    $items_stmt->execute();
    $items_result = $items_stmt->get_result();
    
    $items_list = [];
    while ($row = $items_result->fetch_assoc()) {
        $items_list[] = $row;
    }
    $items_stmt->close();
    
    // Commit transaction
    $conn->commit();
    
    echo json_encode([
        'success' => true,
        'message' => 'Item removed successfully',
        'new_items_total' => (float)$new_total,
        'items_list' => $items_list
    ]);
    
} catch (Exception $e) {
    // Rollback on error
    $conn->rollback();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}

$conn->close();
?>