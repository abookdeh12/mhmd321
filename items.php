<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once '../config/database.php';
require_once '../includes/auth_check.php';

class Items {
    private $conn;
    private $accountId;
    
    public function __construct($accountId) {
        $db = Database::getInstance();
        $this->conn = $db->getConnection();
        $this->accountId = $accountId;
    }
    
    // Get all items
    public function getAll() {
        try {
            $stmt = $this->conn->prepare("
                SELECT * FROM items 
                WHERE account_id = ? AND is_active = 1
                ORDER BY name ASC
            ");
            $stmt->execute([$this->accountId]);
            $items = $stmt->fetchAll();
            
            return ['success' => true, 'data' => $items];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Create item
    public function create($data) {
        try {
            $stmt = $this->conn->prepare("
                INSERT INTO items 
                (account_id, name, price, currency, stock) 
                VALUES (?, ?, ?, ?, ?)
            ");
            
            $stmt->execute([
                $this->accountId,
                $data['name'],
                $data['price'],
                $data['currency'] ?? 'LBP',
                $data['stock'] ?? 0
            ]);
            
            return [
                'success' => true, 
                'message' => 'Item created successfully',
                'id' => $this->conn->lastInsertId()
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Update item
    public function update($itemId, $data) {
        try {
            $stmt = $this->conn->prepare("
                UPDATE items SET 
                    name = ?, 
                    price = ?, 
                    currency = ?, 
                    stock = ?
                WHERE id = ? AND account_id = ?
            ");
            
            $stmt->execute([
                $data['name'],
                $data['price'],
                $data['currency'] ?? 'LBP',
                $data['stock'] ?? 0,
                $itemId,
                $this->accountId
            ]);
            
            return ['success' => true, 'message' => 'Item updated successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Delete item
    public function delete($itemId) {
        try {
            $stmt = $this->conn->prepare("
                UPDATE items SET is_active = 0 
                WHERE id = ? AND account_id = ?
            ");
            $stmt->execute([$itemId, $this->accountId]);
            
            return ['success' => true, 'message' => 'Item deleted successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Process sale
    public function processSale($data) {
        try {
            $this->conn->beginTransaction();
            
            $totalAmount = 0;
            $items = $data['items'] ?? [];
            $clientId = $data['client_id'] ?? null;
            $isDebt = $data['is_debt'] ?? false;
            
            // Get FX rate
            $stmt = $this->conn->prepare("
                SELECT fx_rate FROM account_settings WHERE account_id = ?
            ");
            $stmt->execute([$this->accountId]);
            $settings = $stmt->fetch();
            $fxRate = $settings['fx_rate'] ?? 90000;
            
            // Process each item
            foreach ($items as $item) {
                $itemId = $item['id'];
                $quantity = $item['quantity'];
                $isRefund = $item['is_refund'] ?? false;
                
                // Get item details
                $stmt = $this->conn->prepare("
                    SELECT * FROM items WHERE id = ? AND account_id = ?
                ");
                $stmt->execute([$itemId, $this->accountId]);
                $itemData = $stmt->fetch();
                
                if (!$itemData) {
                    throw new Exception("Item not found: $itemId");
                }
                
                $itemTotal = $itemData['price'] * $quantity;
                if ($isRefund) {
                    $itemTotal = -$itemTotal;
                    $quantity = -$quantity;
                }
                
                $totalAmount += $itemTotal;
                
                // Update stock
                if (!$isRefund) {
                    $stmt = $this->conn->prepare("
                        UPDATE items SET stock = stock - ? 
                        WHERE id = ? AND account_id = ?
                    ");
                    $stmt->execute([abs($quantity), $itemId, $this->accountId]);
                }
                
                // Add to sales if not debt
                if (!$isDebt) {
                    $amountUSD = $itemData['currency'] === 'USD' ? $itemTotal : $itemTotal / $fxRate;
                    
                    $stmt = $this->conn->prepare("
                        INSERT INTO sales 
                        (account_id, date, time, type, name, quantity, amount_usd, fx_rate, client_id, staff_name) 
                        VALUES (?, ?, ?, 'item', ?, ?, ?, ?, ?, ?)
                    ");
                    
                    $stmt->execute([
                        $this->accountId,
                        date('Y-m-d'),
                        date('H:i:s'),
                        $itemData['name'],
                        $quantity,
                        $amountUSD,
                        $fxRate,
                        $clientId,
                        $data['staff_name'] ?? null
                    ]);
                }
            }
            
            // If debt, create debt record
            if ($isDebt && $clientId) {
                // Get client name
                $stmt = $this->conn->prepare("
                    SELECT CONCAT(first_name, ' ', last_name) as name FROM clients WHERE id = ?
                ");
                $stmt->execute([$clientId]);
                $client = $stmt->fetch();
                
                $stmt = $this->conn->prepare("
                    INSERT INTO debts 
                    (account_id, client_id, client_name, amount, currency, date, items) 
                    VALUES (?, ?, ?, ?, 'LBP', ?, ?)
                ");
                
                $debtItems = [];
                foreach ($items as $item) {
                    $stmt2 = $this->conn->prepare("SELECT name, price FROM items WHERE id = ?");
                    $stmt2->execute([$item['id']]);
                    $itemData = $stmt2->fetch();
                    
                    $debtItems[] = [
                        'name' => $itemData['name'],
                        'qty' => $item['quantity'],
                        'price' => $itemData['price'],
                        'total' => $itemData['price'] * $item['quantity']
                    ];
                }
                
                $stmt->execute([
                    $this->accountId,
                    $clientId,
                    $client['name'],
                    $totalAmount,
                    date('Y-m-d'),
                    json_encode($debtItems)
                ]);
            }
            
            $this->conn->commit();
            
            return [
                'success' => true, 
                'message' => $isDebt ? 'Debt recorded successfully' : 'Sale processed successfully',
                'total' => $totalAmount
            ];
        } catch (Exception $e) {
            $this->conn->rollBack();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
}

// Check authentication
$authCheck = checkAuth();
if (!$authCheck['success']) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// Handle API requests
$items = new Items($authCheck['account_id']);
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

switch ($method) {
    case 'GET':
        echo json_encode($items->getAll());
        break;
        
    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);
        if ($action === 'sale') {
            echo json_encode($items->processSale($data));
        } else {
            echo json_encode($items->create($data));
        }
        break;
        
    case 'PUT':
        if (!isset($_GET['id'])) {
            echo json_encode(['success' => false, 'message' => 'Item ID required']);
            break;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($items->update($_GET['id'], $data));
        break;
        
    case 'DELETE':
        if (!isset($_GET['id'])) {
            echo json_encode(['success' => false, 'message' => 'Item ID required']);
            break;
        }
        echo json_encode($items->delete($_GET['id']));
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Method not allowed']);
}
?>
