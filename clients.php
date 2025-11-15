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

class Clients {
    private $conn;
    private $accountId;
    
    public function __construct($accountId) {
        $db = Database::getInstance();
        $this->conn = $db->getConnection();
        $this->accountId = $accountId;
    }
    
    // Get all clients
    public function getAll($search = '') {
        try {
            $query = "
                SELECT c.*, 
                    (SELECT COUNT(*) FROM subscriptions s 
                     WHERE s.client_id = c.id 
                     AND s.end_date >= CURDATE() 
                     AND s.status = 'active') as active_subscription
                FROM clients c 
                WHERE c.account_id = ?
            ";
            $params = [$this->accountId];
            
            if ($search) {
                $query .= " AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.phone LIKE ?)";
                $searchParam = "%$search%";
                $params[] = $searchParam;
                $params[] = $searchParam;
                $params[] = $searchParam;
            }
            
            $query .= " ORDER BY c.created_at DESC";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            
            $clients = $stmt->fetchAll();
            
            // Decode JSON fields
            foreach ($clients as &$client) {
                $client['referrals'] = json_decode($client['referrals'] ?? '[]');
            }
            
            return ['success' => true, 'data' => $clients];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Get single client
    public function getOne($clientId) {
        try {
            $stmt = $this->conn->prepare("
                SELECT * FROM clients 
                WHERE id = ? AND account_id = ?
            ");
            $stmt->execute([$clientId, $this->accountId]);
            $client = $stmt->fetch();
            
            if (!$client) {
                return ['success' => false, 'message' => 'Client not found'];
            }
            
            $client['referrals'] = json_decode($client['referrals'] ?? '[]');
            
            // Get subscriptions
            $stmt = $this->conn->prepare("
                SELECT s.*, p.name as package_name 
                FROM subscriptions s
                JOIN packages p ON s.package_id = p.id
                WHERE s.client_id = ? 
                ORDER BY s.end_date DESC
            ");
            $stmt->execute([$clientId]);
            $client['subscriptions'] = $stmt->fetchAll();
            
            // Get debts
            $stmt = $this->conn->prepare("
                SELECT * FROM debts 
                WHERE client_id = ? AND is_paid = 0
            ");
            $stmt->execute([$clientId]);
            $client['debts'] = $stmt->fetchAll();
            
            return ['success' => true, 'data' => $client];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Add new client
    public function create($data) {
        try {
            $stmt = $this->conn->prepare("
                INSERT INTO clients 
                (account_id, first_name, last_name, phone, gender, referrals, note, joined_date) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            
            $referrals = isset($data['referrals']) ? json_encode($data['referrals']) : '[]';
            $joinedDate = $data['joined_date'] ?? date('Y-m-d');
            
            $stmt->execute([
                $this->accountId,
                $data['first_name'],
                $data['last_name'],
                $data['phone'] ?? null,
                $data['gender'] ?? null,
                $referrals,
                $data['note'] ?? null,
                $joinedDate
            ]);
            
            $clientId = $this->conn->lastInsertId();
            
            return [
                'success' => true, 
                'message' => 'Client added successfully',
                'id' => $clientId
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Update client
    public function update($clientId, $data) {
        try {
            // Check if client belongs to account
            $stmt = $this->conn->prepare("
                SELECT id FROM clients WHERE id = ? AND account_id = ?
            ");
            $stmt->execute([$clientId, $this->accountId]);
            
            if (!$stmt->fetch()) {
                return ['success' => false, 'message' => 'Client not found'];
            }
            
            $stmt = $this->conn->prepare("
                UPDATE clients SET 
                    first_name = ?, 
                    last_name = ?, 
                    phone = ?, 
                    gender = ?, 
                    referrals = ?, 
                    note = ?
                WHERE id = ? AND account_id = ?
            ");
            
            $referrals = isset($data['referrals']) ? json_encode($data['referrals']) : '[]';
            
            $stmt->execute([
                $data['first_name'],
                $data['last_name'],
                $data['phone'] ?? null,
                $data['gender'] ?? null,
                $referrals,
                $data['note'] ?? null,
                $clientId,
                $this->accountId
            ]);
            
            return ['success' => true, 'message' => 'Client updated successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Delete client
    public function delete($clientId) {
        try {
            $stmt = $this->conn->prepare("
                DELETE FROM clients WHERE id = ? AND account_id = ?
            ");
            $stmt->execute([$clientId, $this->accountId]);
            
            if ($stmt->rowCount() === 0) {
                return ['success' => false, 'message' => 'Client not found'];
            }
            
            return ['success' => true, 'message' => 'Client deleted successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Get client statistics
    public function getStatistics() {
        try {
            // Total clients
            $stmt = $this->conn->prepare("
                SELECT COUNT(*) as total FROM clients WHERE account_id = ?
            ");
            $stmt->execute([$this->accountId]);
            $total = $stmt->fetch()['total'];
            
            // Active clients
            $stmt = $this->conn->prepare("
                SELECT COUNT(DISTINCT c.id) as active 
                FROM clients c
                JOIN subscriptions s ON c.id = s.client_id
                WHERE c.account_id = ? 
                AND s.end_date >= CURDATE() 
                AND s.status = 'active'
            ");
            $stmt->execute([$this->accountId]);
            $active = $stmt->fetch()['active'];
            
            // Expired clients
            $expired = $total - $active;
            
            // New members this month
            $stmt = $this->conn->prepare("
                SELECT COUNT(*) as new_members 
                FROM clients 
                WHERE account_id = ? 
                AND MONTH(joined_date) = MONTH(CURDATE())
                AND YEAR(joined_date) = YEAR(CURDATE())
            ");
            $stmt->execute([$this->accountId]);
            $newMembers = $stmt->fetch()['new_members'];
            
            return [
                'success' => true,
                'data' => [
                    'total' => $total,
                    'active' => $active,
                    'expired' => $expired,
                    'new_members_this_month' => $newMembers
                ]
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
$clients = new Clients($authCheck['account_id']);
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

switch ($method) {
    case 'GET':
        if ($action === 'statistics') {
            echo json_encode($clients->getStatistics());
        } elseif (isset($_GET['id'])) {
            echo json_encode($clients->getOne($_GET['id']));
        } else {
            $search = $_GET['search'] ?? '';
            echo json_encode($clients->getAll($search));
        }
        break;
        
    case 'POST':
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($clients->create($data));
        break;
        
    case 'PUT':
        if (!isset($_GET['id'])) {
            echo json_encode(['success' => false, 'message' => 'Client ID required']);
            break;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($clients->update($_GET['id'], $data));
        break;
        
    case 'DELETE':
        if (!isset($_GET['id'])) {
            echo json_encode(['success' => false, 'message' => 'Client ID required']);
            break;
        }
        echo json_encode($clients->delete($_GET['id']));
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Method not allowed']);
}
?>
