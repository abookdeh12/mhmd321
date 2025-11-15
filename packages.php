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

class Packages {
    private $conn;
    private $accountId;
    
    public function __construct($accountId) {
        $db = Database::getInstance();
        $this->conn = $db->getConnection();
        $this->accountId = $accountId;
    }
    
    // Get all packages
    public function getAll() {
        try {
            $stmt = $this->conn->prepare("
                SELECT * FROM packages 
                WHERE account_id = ? AND is_active = 1
                ORDER BY created_at DESC
            ");
            $stmt->execute([$this->accountId]);
            $packages = $stmt->fetchAll();
            
            return ['success' => true, 'data' => $packages];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Create package
    public function create($data) {
        try {
            $stmt = $this->conn->prepare("
                INSERT INTO packages 
                (account_id, name, price, currency, duration_days, start_date, end_date) 
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            
            $stmt->execute([
                $this->accountId,
                $data['name'],
                $data['price'],
                $data['currency'] ?? 'USD',
                $data['duration_days'],
                $data['start_date'] ?? null,
                $data['end_date'] ?? null
            ]);
            
            return [
                'success' => true, 
                'message' => 'Package created successfully',
                'id' => $this->conn->lastInsertId()
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Update package
    public function update($packageId, $data) {
        try {
            $stmt = $this->conn->prepare("
                UPDATE packages SET 
                    name = ?, 
                    price = ?, 
                    currency = ?, 
                    duration_days = ?,
                    start_date = ?,
                    end_date = ?
                WHERE id = ? AND account_id = ?
            ");
            
            $stmt->execute([
                $data['name'],
                $data['price'],
                $data['currency'] ?? 'USD',
                $data['duration_days'],
                $data['start_date'] ?? null,
                $data['end_date'] ?? null,
                $packageId,
                $this->accountId
            ]);
            
            return ['success' => true, 'message' => 'Package updated successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Delete package (soft delete)
    public function delete($packageId) {
        try {
            $stmt = $this->conn->prepare("
                UPDATE packages SET is_active = 0 
                WHERE id = ? AND account_id = ?
            ");
            $stmt->execute([$packageId, $this->accountId]);
            
            return ['success' => true, 'message' => 'Package deleted successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Assign package to client (create subscription)
    public function assignToClient($clientId, $packageId) {
        try {
            // Get package details
            $stmt = $this->conn->prepare("
                SELECT * FROM packages 
                WHERE id = ? AND account_id = ? AND is_active = 1
            ");
            $stmt->execute([$packageId, $this->accountId]);
            $package = $stmt->fetch();
            
            if (!$package) {
                return ['success' => false, 'message' => 'Package not found'];
            }
            
            // Check if client belongs to account
            $stmt = $this->conn->prepare("
                SELECT id FROM clients WHERE id = ? AND account_id = ?
            ");
            $stmt->execute([$clientId, $this->accountId]);
            
            if (!$stmt->fetch()) {
                return ['success' => false, 'message' => 'Client not found'];
            }
            
            // Create subscription
            $startDate = date('Y-m-d');
            $endDate = date('Y-m-d', strtotime("+{$package['duration_days']} days"));
            
            $stmt = $this->conn->prepare("
                INSERT INTO subscriptions 
                (account_id, client_id, package_id, start_date, end_date, price, currency, status) 
                VALUES (?, ?, ?, ?, ?, ?, ?, 'active')
            ");
            
            $stmt->execute([
                $this->accountId,
                $clientId,
                $packageId,
                $startDate,
                $endDate,
                $package['price'],
                $package['currency']
            ]);
            
            // Add to sales
            $stmt = $this->conn->prepare("
                SELECT CONCAT(first_name, ' ', last_name) as name FROM clients WHERE id = ?
            ");
            $stmt->execute([$clientId]);
            $client = $stmt->fetch();
            
            $stmt = $this->conn->prepare("
                INSERT INTO sales 
                (account_id, date, time, type, name, quantity, amount_usd, client_id, client_name) 
                VALUES (?, ?, ?, 'package', ?, 1, ?, ?, ?)
            ");
            
            $amountUSD = $package['currency'] === 'USD' ? $package['price'] : 0;
            
            $stmt->execute([
                $this->accountId,
                date('Y-m-d'),
                date('H:i:s'),
                $package['name'],
                $amountUSD,
                $clientId,
                $client['name']
            ]);
            
            return [
                'success' => true, 
                'message' => 'Package assigned successfully',
                'subscription_id' => $this->conn->lastInsertId()
            ];
        } catch (Exception $e) {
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
$packages = new Packages($authCheck['account_id']);
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

switch ($method) {
    case 'GET':
        echo json_encode($packages->getAll());
        break;
        
    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);
        if ($action === 'assign') {
            echo json_encode($packages->assignToClient($data['client_id'], $data['package_id']));
        } else {
            echo json_encode($packages->create($data));
        }
        break;
        
    case 'PUT':
        if (!isset($_GET['id'])) {
            echo json_encode(['success' => false, 'message' => 'Package ID required']);
            break;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($packages->update($_GET['id'], $data));
        break;
        
    case 'DELETE':
        if (!isset($_GET['id'])) {
            echo json_encode(['success' => false, 'message' => 'Package ID required']);
            break;
        }
        echo json_encode($packages->delete($_GET['id']));
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Method not allowed']);
}
?>
