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

class Attendance {
    private $conn;
    private $accountId;
    
    public function __construct($accountId) {
        $db = Database::getInstance();
        $this->conn = $db->getConnection();
        $this->accountId = $accountId;
    }
    
    // Mark attendance
    public function markAttendance($clientId, $date = null) {
        try {
            $date = $date ?? date('Y-m-d');
            $time = date('H:i:s');
            
            // Check if already marked today
            $stmt = $this->conn->prepare("
                SELECT id FROM attendance 
                WHERE account_id = ? AND client_id = ? AND date = ?
            ");
            $stmt->execute([$this->accountId, $clientId, $date]);
            
            if ($stmt->fetch()) {
                return ['success' => false, 'message' => 'Attendance already marked for today'];
            }
            
            // Check if client has active subscription
            $stmt = $this->conn->prepare("
                SELECT id FROM subscriptions 
                WHERE client_id = ? AND account_id = ? 
                AND end_date >= ? AND status = 'active'
            ");
            $stmt->execute([$clientId, $this->accountId, $date]);
            
            if (!$stmt->fetch()) {
                return ['success' => false, 'message' => 'Client does not have an active subscription'];
            }
            
            // Mark attendance
            $stmt = $this->conn->prepare("
                INSERT INTO attendance 
                (account_id, client_id, date, check_in_time) 
                VALUES (?, ?, ?, ?)
            ");
            $stmt->execute([$this->accountId, $clientId, $date, $time]);
            
            return ['success' => true, 'message' => 'Attendance marked successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Get attendance for date
    public function getByDate($date = null) {
        try {
            $date = $date ?? date('Y-m-d');
            
            $stmt = $this->conn->prepare("
                SELECT a.*, c.first_name, c.last_name, c.phone 
                FROM attendance a
                JOIN clients c ON a.client_id = c.id
                WHERE a.account_id = ? AND a.date = ?
                ORDER BY a.check_in_time DESC
            ");
            $stmt->execute([$this->accountId, $date]);
            $attendance = $stmt->fetchAll();
            
            return ['success' => true, 'data' => $attendance];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Get client attendance history
    public function getClientHistory($clientId, $startDate = null, $endDate = null) {
        try {
            $startDate = $startDate ?? date('Y-m-01');
            $endDate = $endDate ?? date('Y-m-d');
            
            $stmt = $this->conn->prepare("
                SELECT * FROM attendance 
                WHERE account_id = ? AND client_id = ? 
                AND date BETWEEN ? AND ?
                ORDER BY date DESC
            ");
            $stmt->execute([$this->accountId, $clientId, $startDate, $endDate]);
            $history = $stmt->fetchAll();
            
            // Get total days
            $stmt = $this->conn->prepare("
                SELECT COUNT(*) as total_days 
                FROM attendance 
                WHERE account_id = ? AND client_id = ? 
                AND date BETWEEN ? AND ?
            ");
            $stmt->execute([$this->accountId, $clientId, $startDate, $endDate]);
            $totalDays = $stmt->fetch()['total_days'];
            
            return [
                'success' => true,
                'data' => $history,
                'total_days' => $totalDays
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Get attendance statistics
    public function getStatistics($month = null) {
        try {
            $month = $month ?? date('Y-m');
            $startDate = $month . '-01';
            $endDate = date('Y-m-t', strtotime($startDate));
            
            // Total unique attendees this month
            $stmt = $this->conn->prepare("
                SELECT COUNT(DISTINCT client_id) as unique_attendees 
                FROM attendance 
                WHERE account_id = ? AND date BETWEEN ? AND ?
            ");
            $stmt->execute([$this->accountId, $startDate, $endDate]);
            $uniqueAttendees = $stmt->fetch()['unique_attendees'];
            
            // Average daily attendance
            $stmt = $this->conn->prepare("
                SELECT AVG(daily_count) as avg_daily 
                FROM (
                    SELECT date, COUNT(*) as daily_count 
                    FROM attendance 
                    WHERE account_id = ? AND date BETWEEN ? AND ?
                    GROUP BY date
                ) as daily_stats
            ");
            $stmt->execute([$this->accountId, $startDate, $endDate]);
            $avgDaily = round($stmt->fetch()['avg_daily'] ?? 0, 1);
            
            // Most active clients
            $stmt = $this->conn->prepare("
                SELECT 
                    c.id, c.first_name, c.last_name, 
                    COUNT(a.id) as attendance_count 
                FROM attendance a
                JOIN clients c ON a.client_id = c.id
                WHERE a.account_id = ? AND a.date BETWEEN ? AND ?
                GROUP BY c.id
                ORDER BY attendance_count DESC
                LIMIT 10
            ");
            $stmt->execute([$this->accountId, $startDate, $endDate]);
            $mostActive = $stmt->fetchAll();
            
            return [
                'success' => true,
                'data' => [
                    'unique_attendees' => $uniqueAttendees,
                    'avg_daily' => $avgDaily,
                    'most_active' => $mostActive,
                    'month' => $month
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
$attendance = new Attendance($authCheck['account_id']);
$action = $_GET['action'] ?? '';

switch ($action) {
    case 'mark':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'message' => 'Method not allowed']);
            break;
        }
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($attendance->markAttendance($data['client_id'], $data['date'] ?? null));
        break;
        
    case 'by_date':
        $date = $_GET['date'] ?? date('Y-m-d');
        echo json_encode($attendance->getByDate($date));
        break;
        
    case 'client_history':
        if (!isset($_GET['client_id'])) {
            echo json_encode(['success' => false, 'message' => 'Client ID required']);
            break;
        }
        $startDate = $_GET['start_date'] ?? null;
        $endDate = $_GET['end_date'] ?? null;
        echo json_encode($attendance->getClientHistory($_GET['client_id'], $startDate, $endDate));
        break;
        
    case 'statistics':
        $month = $_GET['month'] ?? null;
        echo json_encode($attendance->getStatistics($month));
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}
?>
