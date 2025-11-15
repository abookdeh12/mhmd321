<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once '../config/database.php';
require_once '../includes/auth_check.php';

class Reports {
    private $conn;
    private $accountId;
    
    public function __construct($accountId) {
        $db = Database::getInstance();
        $this->conn = $db->getConnection();
        $this->accountId = $accountId;
    }
    
    // Get dashboard statistics
    public function getDashboardStats() {
        try {
            $today = date('Y-m-d');
            
            // Get FX rate
            $stmt = $this->conn->prepare("
                SELECT fx_rate FROM account_settings WHERE account_id = ?
            ");
            $stmt->execute([$this->accountId]);
            $settings = $stmt->fetch();
            $fxRate = $settings['fx_rate'] ?? 90000;
            
            // Today's package sales (USD)
            $stmt = $this->conn->prepare("
                SELECT SUM(amount_usd) as total 
                FROM sales 
                WHERE account_id = ? AND date = ? AND type = 'package'
            ");
            $stmt->execute([$this->accountId, $today]);
            $packageUSD = $stmt->fetch()['total'] ?? 0;
            
            // Today's POS sales (LBP)
            $stmt = $this->conn->prepare("
                SELECT SUM(amount_usd * COALESCE(fx_rate, ?)) as total 
                FROM sales 
                WHERE account_id = ? AND date = ? AND type = 'item'
            ");
            $stmt->execute([$fxRate, $this->accountId, $today]);
            $posLBP = $stmt->fetch()['total'] ?? 0;
            
            // Today's expenses
            $stmt = $this->conn->prepare("
                SELECT 
                    SUM(CASE WHEN type = 'expense-usd' THEN amount_usd ELSE 0 END) as expense_usd,
                    SUM(CASE WHEN type = 'expense-lbp' THEN amount_usd * COALESCE(fx_rate, ?) ELSE 0 END) as expense_lbp
                FROM sales 
                WHERE account_id = ? AND date = ? AND type LIKE 'expense-%'
            ");
            $stmt->execute([$fxRate, $this->accountId, $today]);
            $expenses = $stmt->fetch();
            
            return [
                'success' => true,
                'data' => [
                    'package_usd' => $packageUSD + ($expenses['expense_usd'] ?? 0),
                    'pos_lbp' => $posLBP + ($expenses['expense_lbp'] ?? 0),
                    'fx_rate' => $fxRate,
                    'date' => $today
                ]
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Get clients report
    public function getClientsReport($filter = 'all', $search = '', $startDate = null, $endDate = null) {
        try {
            $today = date('Y-m-d');
            $query = "
                SELECT c.*, 
                    (SELECT MAX(s.end_date) FROM subscriptions s 
                     WHERE s.client_id = c.id AND s.status = 'active') as membership_end
                FROM clients c 
                WHERE c.account_id = ?
            ";
            $params = [$this->accountId];
            
            // Apply filter
            if ($filter === 'active') {
                $query = "
                    SELECT DISTINCT c.*, s.end_date as membership_end
                    FROM clients c
                    JOIN subscriptions s ON c.id = s.client_id
                    WHERE c.account_id = ? 
                    AND s.end_date >= ? 
                    AND s.status = 'active'
                ";
                $params[] = $today;
            } elseif ($filter === 'expired') {
                $query = "
                    SELECT c.*, 
                        (SELECT MAX(s.end_date) FROM subscriptions s 
                         WHERE s.client_id = c.id) as membership_end
                    FROM clients c 
                    WHERE c.account_id = ?
                    AND (
                        c.id NOT IN (
                            SELECT client_id FROM subscriptions 
                            WHERE end_date >= ? AND status = 'active'
                        )
                    )
                ";
                $params[] = $today;
            }
            
            // Add search
            if ($search) {
                $query .= " AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.phone LIKE ? OR c.referrals LIKE ?)";
                $searchParam = "%$search%";
                $params[] = $searchParam;
                $params[] = $searchParam;
                $params[] = $searchParam;
                $params[] = $searchParam;
            }
            
            // Add date filters for subscriptions
            if ($startDate || $endDate) {
                if ($filter === 'active' || $filter === 'expired') {
                    if ($startDate) {
                        $query .= " AND s.start_date >= ?";
                        $params[] = $startDate;
                    }
                    if ($endDate) {
                        $query .= " AND s.end_date <= ?";
                        $params[] = $endDate;
                    }
                }
            }
            
            $query .= " ORDER BY c.created_at DESC";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            $clients = $stmt->fetchAll();
            
            // Decode referrals
            foreach ($clients as &$client) {
                $client['referrals'] = json_decode($client['referrals'] ?? '[]', true);
                $client['status'] = ($client['membership_end'] && $client['membership_end'] >= $today) ? 'Active' : 'Expired';
            }
            
            return ['success' => true, 'data' => $clients];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Get new members report
    public function getNewMembers($startDate = null, $endDate = null, $search = '') {
        try {
            if (!$startDate) {
                $startDate = date('Y-m-d', strtotime('-30 days'));
            }
            if (!$endDate) {
                $endDate = date('Y-m-d');
            }
            
            $query = "
                SELECT * FROM clients 
                WHERE account_id = ? 
                AND joined_date BETWEEN ? AND ?
            ";
            $params = [$this->accountId, $startDate, $endDate];
            
            if ($search) {
                $query .= " AND (first_name LIKE ? OR last_name LIKE ? OR phone LIKE ? OR referrals LIKE ?)";
                $searchParam = "%$search%";
                $params[] = $searchParam;
                $params[] = $searchParam;
                $params[] = $searchParam;
                $params[] = $searchParam;
            }
            
            $query .= " ORDER BY joined_date DESC";
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            $members = $stmt->fetchAll();
            
            // Decode referrals
            foreach ($members as &$member) {
                $member['referrals'] = json_decode($member['referrals'] ?? '[]', true);
            }
            
            // Get statistics
            $currentMonth = date('Y-m');
            $lastMonth = date('Y-m', strtotime('-1 month'));
            
            $stmt = $this->conn->prepare("
                SELECT COUNT(*) as count 
                FROM clients 
                WHERE account_id = ? 
                AND DATE_FORMAT(joined_date, '%Y-%m') = ?
            ");
            
            $stmt->execute([$this->accountId, $currentMonth]);
            $thisMonthCount = $stmt->fetch()['count'];
            
            $stmt->execute([$this->accountId, $lastMonth]);
            $lastMonthCount = $stmt->fetch()['count'];
            
            $percentChange = $lastMonthCount > 0 
                ? round((($thisMonthCount - $lastMonthCount) / $lastMonthCount) * 100)
                : ($thisMonthCount > 0 ? 100 : 0);
            
            return [
                'success' => true,
                'data' => $members,
                'stats' => [
                    'total' => count($members),
                    'this_month' => $thisMonthCount,
                    'last_month' => $lastMonthCount,
                    'percent_change' => $percentChange
                ]
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Get daily report
    public function getDailyReport($startDate = null, $endDate = null, $month = null, $year = null) {
        try {
            // Determine date range
            if ($month) {
                $startDate = "$month-01";
                $endDate = date('Y-m-t', strtotime($startDate));
            } elseif ($year) {
                $startDate = "$year-01-01";
                $endDate = "$year-12-31";
            } else {
                if (!$startDate) $startDate = date('Y-m-01');
                if (!$endDate) $endDate = date('Y-m-d');
            }
            
            $stmt = $this->conn->prepare("
                SELECT 
                    date,
                    SUM(CASE WHEN type IN ('package', 'expense-usd') THEN amount_usd ELSE 0 END) as total_usd,
                    SUM(CASE WHEN type IN ('item', 'expense-lbp') THEN amount_usd * COALESCE(fx_rate, 90000) ELSE 0 END) as total_lbp,
                    COUNT(CASE WHEN type = 'package' THEN 1 END) as package_count,
                    COUNT(CASE WHEN type = 'item' THEN 1 END) as item_count,
                    COUNT(CASE WHEN type LIKE 'expense-%' THEN 1 END) as expense_count
                FROM sales
                WHERE account_id = ? AND date BETWEEN ? AND ?
                GROUP BY date
                ORDER BY date DESC
            ");
            $stmt->execute([$this->accountId, $startDate, $endDate]);
            $dailyData = $stmt->fetchAll();
            
            // Calculate totals
            $totalUSD = 0;
            $totalLBP = 0;
            foreach ($dailyData as $day) {
                $totalUSD += $day['total_usd'];
                $totalLBP += $day['total_lbp'];
            }
            
            return [
                'success' => true,
                'data' => $dailyData,
                'totals' => [
                    'total_usd' => $totalUSD,
                    'total_lbp' => $totalLBP,
                    'days' => count($dailyData)
                ]
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Export to CSV
    public function exportCSV($type, $data) {
        $filename = $type . '_' . date('Y-m-d') . '.csv';
        $output = fopen('php://output', 'w');
        
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        
        // Add BOM for Excel UTF-8 compatibility
        fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
        
        switch ($type) {
            case 'clients':
                fputcsv($output, ['First Name', 'Last Name', 'Phone', 'Gender', 'Referral', 'Note', 'Membership End', 'Status']);
                foreach ($data as $row) {
                    fputcsv($output, [
                        $row['first_name'],
                        $row['last_name'],
                        $row['phone'],
                        $row['gender'],
                        implode('; ', $row['referrals'] ?? []),
                        $row['note'],
                        $row['membership_end'],
                        $row['status']
                    ]);
                }
                break;
                
            case 'sales':
                fputcsv($output, ['Date', 'Time', 'Type', 'Item/Package', 'Client', 'Qty', 'Amount USD', 'Amount LBP', 'Staff']);
                foreach ($data as $row) {
                    $lbp = $row['type'] === 'item' ? $row['amount_usd'] * ($row['fx_rate'] ?? 90000) : 0;
                    fputcsv($output, [
                        $row['date'],
                        $row['time'],
                        $row['type'],
                        $row['name'],
                        $row['client_name'],
                        $row['quantity'],
                        $row['type'] === 'package' ? $row['amount_usd'] : '',
                        $row['type'] === 'item' ? $lbp : '',
                        $row['staff_name']
                    ]);
                }
                break;
                
            case 'daily':
                fputcsv($output, ['Date', 'Total USD', 'Total LBP', 'Packages', 'Items', 'Expenses']);
                foreach ($data as $row) {
                    fputcsv($output, [
                        $row['date'],
                        $row['total_usd'],
                        $row['total_lbp'],
                        $row['package_count'],
                        $row['item_count'],
                        $row['expense_count']
                    ]);
                }
                break;
        }
        
        fclose($output);
        exit;
    }
}

// Check authentication
$authCheck = checkAuth();
if (!$authCheck['success']) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// Handle API requests
$reports = new Reports($authCheck['account_id']);
$action = $_GET['action'] ?? '';

switch ($action) {
    case 'dashboard':
        echo json_encode($reports->getDashboardStats());
        break;
        
    case 'clients':
        $filter = $_GET['filter'] ?? 'all';
        $search = $_GET['search'] ?? '';
        $startDate = $_GET['start_date'] ?? null;
        $endDate = $_GET['end_date'] ?? null;
        echo json_encode($reports->getClientsReport($filter, $search, $startDate, $endDate));
        break;
        
    case 'new_members':
        $startDate = $_GET['start_date'] ?? null;
        $endDate = $_GET['end_date'] ?? null;
        $search = $_GET['search'] ?? '';
        echo json_encode($reports->getNewMembers($startDate, $endDate, $search));
        break;
        
    case 'daily':
        $startDate = $_GET['start_date'] ?? null;
        $endDate = $_GET['end_date'] ?? null;
        $month = $_GET['month'] ?? null;
        $year = $_GET['year'] ?? null;
        echo json_encode($reports->getDailyReport($startDate, $endDate, $month, $year));
        break;
        
    case 'export':
        $type = $_GET['type'] ?? '';
        $data = json_decode($_GET['data'] ?? '[]', true);
        $reports->exportCSV($type, $data);
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}
?>
