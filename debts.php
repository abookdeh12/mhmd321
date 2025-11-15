<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, PUT, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once '../config/database.php';
require_once '../includes/auth_check.php';

class Debts {
    private $conn;
    private $accountId;
    
    public function __construct($accountId) {
        $db = Database::getInstance();
        $this->conn = $db->getConnection();
        $this->accountId = $accountId;
    }
    
    // Get all debts
    public function getAll($search = '', $unpaidOnly = true) {
        try {
            $query = "
                SELECT d.*, c.first_name, c.last_name, c.phone 
                FROM debts d
                JOIN clients c ON d.client_id = c.id
                WHERE d.account_id = ?
            ";
            $params = [$this->accountId];
            
            if ($unpaidOnly) {
                $query .= " AND d.is_paid = 0";
            }
            
            if ($search) {
                $query .= " AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.phone LIKE ?)";
                $searchParam = "%$search%";
                $params[] = $searchParam;
                $params[] = $searchParam;
                $params[] = $searchParam;
            }
            
            $query .= " ORDER BY d.date DESC";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            $debts = $stmt->fetchAll();
            
            // Decode JSON items
            foreach ($debts as &$debt) {
                $debt['items'] = json_decode($debt['items'] ?? '[]', true);
            }
            
            // Calculate total unpaid
            $stmt = $this->conn->prepare("
                SELECT SUM(amount) as total 
                FROM debts 
                WHERE account_id = ? AND is_paid = 0
            ");
            $stmt->execute([$this->accountId]);
            $totalUnpaid = $stmt->fetch()['total'] ?? 0;
            
            return [
                'success' => true, 
                'data' => $debts,
                'total_unpaid' => $totalUnpaid
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Get client debts
    public function getClientDebts($clientId) {
        try {
            $stmt = $this->conn->prepare("
                SELECT * FROM debts 
                WHERE account_id = ? AND client_id = ? AND is_paid = 0
                ORDER BY date DESC
            ");
            $stmt->execute([$this->accountId, $clientId]);
            $debts = $stmt->fetchAll();
            
            // Decode JSON items
            foreach ($debts as &$debt) {
                $debt['items'] = json_decode($debt['items'] ?? '[]', true);
            }
            
            $total = array_reduce($debts, function($sum, $debt) {
                return $sum + $debt['amount'];
            }, 0);
            
            return [
                'success' => true, 
                'data' => $debts,
                'total' => $total
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Mark debt as paid
    public function markPaid($debtId) {
        try {
            $this->conn->beginTransaction();
            
            // Get debt details
            $stmt = $this->conn->prepare("
                SELECT * FROM debts 
                WHERE id = ? AND account_id = ?
            ");
            $stmt->execute([$debtId, $this->accountId]);
            $debt = $stmt->fetch();
            
            if (!$debt) {
                throw new Exception('Debt not found');
            }
            
            // Update debt status
            $stmt = $this->conn->prepare("
                UPDATE debts 
                SET is_paid = 1, paid_date = ? 
                WHERE id = ? AND account_id = ?
            ");
            $stmt->execute([date('Y-m-d'), $debtId, $this->accountId]);
            
            // Add to sales
            $stmt = $this->conn->prepare("
                SELECT fx_rate FROM account_settings WHERE account_id = ?
            ");
            $stmt->execute([$this->accountId]);
            $settings = $stmt->fetch();
            $fxRate = $settings['fx_rate'] ?? 90000;
            
            $amountUSD = $debt['currency'] === 'USD' ? 
                $debt['amount'] : 
                $debt['amount'] / $fxRate;
            
            $stmt = $this->conn->prepare("
                INSERT INTO sales 
                (account_id, date, time, type, name, quantity, amount_usd, fx_rate, client_id, client_name) 
                VALUES (?, ?, ?, 'item', ?, 1, ?, ?, ?, ?)
            ");
            
            $stmt->execute([
                $this->accountId,
                date('Y-m-d'),
                date('H:i:s'),
                'Debt Payment',
                $amountUSD,
                $fxRate,
                $debt['client_id'],
                $debt['client_name']
            ]);
            
            $this->conn->commit();
            
            return ['success' => true, 'message' => 'Debt marked as paid'];
        } catch (Exception $e) {
            $this->conn->rollBack();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Mark all client debts as paid
    public function markAllClientDebtsPaid($clientId) {
        try {
            $this->conn->beginTransaction();
            
            // Get all unpaid debts for client
            $stmt = $this->conn->prepare("
                SELECT * FROM debts 
                WHERE account_id = ? AND client_id = ? AND is_paid = 0
            ");
            $stmt->execute([$this->accountId, $clientId]);
            $debts = $stmt->fetchAll();
            
            if (empty($debts)) {
                return ['success' => false, 'message' => 'No unpaid debts found'];
            }
            
            // Mark all as paid
            $stmt = $this->conn->prepare("
                UPDATE debts 
                SET is_paid = 1, paid_date = ? 
                WHERE account_id = ? AND client_id = ? AND is_paid = 0
            ");
            $stmt->execute([date('Y-m-d'), $this->accountId, $clientId]);
            
            // Add combined payment to sales
            $totalAmount = array_reduce($debts, function($sum, $debt) {
                return $sum + $debt['amount'];
            }, 0);
            
            $stmt = $this->conn->prepare("
                SELECT fx_rate FROM account_settings WHERE account_id = ?
            ");
            $stmt->execute([$this->accountId]);
            $settings = $stmt->fetch();
            $fxRate = $settings['fx_rate'] ?? 90000;
            
            $amountUSD = $totalAmount / $fxRate; // Assuming debts are in LBP
            
            $stmt = $this->conn->prepare("
                INSERT INTO sales 
                (account_id, date, time, type, name, quantity, amount_usd, fx_rate, client_id, client_name) 
                VALUES (?, ?, ?, 'item', ?, 1, ?, ?, ?, ?)
            ");
            
            $clientName = $debts[0]['client_name'] ?? '';
            
            $stmt->execute([
                $this->accountId,
                date('Y-m-d'),
                date('H:i:s'),
                'Debt Payment (All)',
                $amountUSD,
                $fxRate,
                $clientId,
                $clientName
            ]);
            
            $this->conn->commit();
            
            return [
                'success' => true, 
                'message' => 'All debts marked as paid',
                'total_paid' => $totalAmount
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
$debts = new Debts($authCheck['account_id']);
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

switch ($action) {
    case 'all':
        $search = $_GET['search'] ?? '';
        $unpaidOnly = ($_GET['unpaid_only'] ?? 'true') === 'true';
        echo json_encode($debts->getAll($search, $unpaidOnly));
        break;
        
    case 'client':
        if (!isset($_GET['client_id'])) {
            echo json_encode(['success' => false, 'message' => 'Client ID required']);
            break;
        }
        echo json_encode($debts->getClientDebts($_GET['client_id']));
        break;
        
    case 'mark_paid':
        if ($method !== 'POST') {
            echo json_encode(['success' => false, 'message' => 'Method not allowed']);
            break;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($debts->markPaid($data['debt_id']));
        break;
        
    case 'mark_all_paid':
        if ($method !== 'POST') {
            echo json_encode(['success' => false, 'message' => 'Method not allowed']);
            break;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($debts->markAllClientDebtsPaid($data['client_id']));
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}
?>
