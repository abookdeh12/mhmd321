<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once '../config/database.php';
require_once '../includes/auth_check.php';

class Sales {
    private $conn;
    private $accountId;
    
    public function __construct($accountId) {
        $db = Database::getInstance();
        $this->conn = $db->getConnection();
        $this->accountId = $accountId;
    }
    
    // Get sales for a specific date
    public function getByDate($date = null) {
        try {
            $date = $date ?? date('Y-m-d');
            
            $stmt = $this->conn->prepare("
                SELECT s.*, c.first_name, c.last_name 
                FROM sales s
                LEFT JOIN clients c ON s.client_id = c.id
                WHERE s.account_id = ? AND s.date = ?
                ORDER BY s.time DESC
            ");
            $stmt->execute([$this->accountId, $date]);
            $sales = $stmt->fetchAll();
            
            // Calculate totals
            $totalUSD = 0;
            $totalLBP = 0;
            $packageUSD = 0;
            $posLBP = 0;
            $expenseUSD = 0;
            $expenseLBP = 0;
            
            foreach ($sales as &$sale) {
                $amount = $sale['amount_usd'];
                $fxRate = $sale['fx_rate'] ?? 90000;
                
                if ($sale['type'] === 'package') {
                    $packageUSD += $amount;
                } elseif ($sale['type'] === 'item') {
                    $posLBP += $amount * $fxRate;
                } elseif ($sale['type'] === 'expense-usd') {
                    $expenseUSD += $amount;
                } elseif ($sale['type'] === 'expense-lbp') {
                    $expenseLBP += $amount * $fxRate;
                }
                
                if ($sale['client_id']) {
                    $sale['client_name'] = $sale['first_name'] . ' ' . $sale['last_name'];
                }
            }
            
            $totalUSD = $packageUSD + $expenseUSD;
            $totalLBP = $posLBP + $expenseLBP;
            
            return [
                'success' => true,
                'data' => $sales,
                'totals' => [
                    'total_usd' => $totalUSD,
                    'total_lbp' => $totalLBP,
                    'package_usd' => $packageUSD,
                    'pos_lbp' => $posLBP,
                    'expense_usd' => $expenseUSD,
                    'expense_lbp' => $expenseLBP
                ]
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Get sales report by date range
    public function getReport($startDate, $endDate) {
        try {
            $stmt = $this->conn->prepare("
                SELECT 
                    date,
                    SUM(CASE WHEN type IN ('package', 'expense-usd') THEN amount_usd ELSE 0 END) as total_usd,
                    SUM(CASE WHEN type IN ('item', 'expense-lbp') THEN amount_usd * COALESCE(fx_rate, 90000) ELSE 0 END) as total_lbp,
                    COUNT(*) as transaction_count
                FROM sales
                WHERE account_id = ? AND date BETWEEN ? AND ?
                GROUP BY date
                ORDER BY date DESC
            ");
            $stmt->execute([$this->accountId, $startDate, $endDate]);
            $report = $stmt->fetchAll();
            
            return ['success' => true, 'data' => $report];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Add expense
    public function addExpense($data) {
        try {
            $this->conn->beginTransaction();
            
            // Add to expenses table
            $stmt = $this->conn->prepare("
                INSERT INTO expenses 
                (account_id, amount, currency, description, date, time) 
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            
            $stmt->execute([
                $this->accountId,
                $data['amount'],
                $data['currency'],
                $data['description'],
                date('Y-m-d'),
                date('H:i:s')
            ]);
            
            // Add to sales as negative
            $stmt = $this->conn->prepare("
                SELECT fx_rate FROM account_settings WHERE account_id = ?
            ");
            $stmt->execute([$this->accountId]);
            $settings = $stmt->fetch();
            $fxRate = $settings['fx_rate'] ?? 90000;
            
            $type = $data['currency'] === 'USD' ? 'expense-usd' : 'expense-lbp';
            $amountUSD = $data['currency'] === 'USD' ? 
                -abs($data['amount']) : 
                -abs($data['amount']) / $fxRate;
            
            $stmt = $this->conn->prepare("
                INSERT INTO sales 
                (account_id, date, time, type, name, quantity, amount_usd, fx_rate, staff_name) 
                VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)
            ");
            
            $stmt->execute([
                $this->accountId,
                date('Y-m-d'),
                date('H:i:s'),
                $type,
                'Expense: ' . $data['description'],
                $amountUSD,
                $fxRate,
                $data['staff_name'] ?? null
            ]);
            
            $this->conn->commit();
            
            return ['success' => true, 'message' => 'Expense added successfully'];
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
$sales = new Sales($authCheck['account_id']);
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

switch ($action) {
    case 'by_date':
        $date = $_GET['date'] ?? date('Y-m-d');
        echo json_encode($sales->getByDate($date));
        break;
        
    case 'report':
        $startDate = $_GET['start_date'] ?? date('Y-m-01');
        $endDate = $_GET['end_date'] ?? date('Y-m-d');
        echo json_encode($sales->getReport($startDate, $endDate));
        break;
        
    case 'add_expense':
        if ($method !== 'POST') {
            echo json_encode(['success' => false, 'message' => 'Method not allowed']);
            break;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($sales->addExpense($data));
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}
?>
