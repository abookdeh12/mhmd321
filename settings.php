<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once '../config/database.php';
require_once '../includes/auth_check.php';

class Settings {
    private $conn;
    private $accountId;
    
    public function __construct($accountId) {
        $db = Database::getInstance();
        $this->conn = $db->getConnection();
        $this->accountId = $accountId;
    }
    
    // Get settings
    public function getSettings() {
        try {
            $stmt = $this->conn->prepare("
                SELECT * FROM account_settings WHERE account_id = ?
            ");
            $stmt->execute([$this->accountId]);
            $settings = $stmt->fetch();
            
            if (!$settings) {
                // Create default settings
                $stmt = $this->conn->prepare("
                    INSERT INTO account_settings (account_id, currency, fx_rate) 
                    VALUES (?, 'USD', 90000)
                ");
                $stmt->execute([$this->accountId]);
                
                $settings = [
                    'currency' => 'USD',
                    'fx_rate' => 90000
                ];
            }
            
            return ['success' => true, 'data' => $settings];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Update currency
    public function updateCurrency($currency) {
        try {
            $stmt = $this->conn->prepare("
                UPDATE account_settings SET currency = ? WHERE account_id = ?
            ");
            $stmt->execute([$currency, $this->accountId]);
            
            return ['success' => true, 'message' => 'Currency updated successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Update FX rate
    public function updateFxRate($fxRate) {
        try {
            $stmt = $this->conn->prepare("
                UPDATE account_settings SET fx_rate = ? WHERE account_id = ?
            ");
            $stmt->execute([$fxRate, $this->accountId]);
            
            return ['success' => true, 'message' => 'FX rate updated successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Update settings password
    public function updateSettingsPassword($currentPassword, $newPassword) {
        try {
            $stmt = $this->conn->prepare("
                SELECT settings_password FROM account_settings WHERE account_id = ?
            ");
            $stmt->execute([$this->accountId]);
            $settings = $stmt->fetch();
            
            if ($settings['settings_password'] && !password_verify($currentPassword, $settings['settings_password'])) {
                return ['success' => false, 'message' => 'Current password is incorrect'];
            }
            
            $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
            $stmt = $this->conn->prepare("
                UPDATE account_settings SET settings_password = ? WHERE account_id = ?
            ");
            $stmt->execute([$hashedPassword, $this->accountId]);
            
            return ['success' => true, 'message' => 'Settings password updated successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Unlock settings for staff
    public function unlockSettings($settingsPassword) {
        try {
            $stmt = $this->conn->prepare("
                SELECT settings_password FROM account_settings WHERE account_id = ?
            ");
            $stmt->execute([$this->accountId]);
            $settings = $stmt->fetch();
            
            if (!$settings['settings_password'] || !password_verify($settingsPassword, $settings['settings_password'])) {
                return ['success' => false, 'message' => 'Invalid settings password'];
            }
            
            // Update session
            $token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
            $token = str_replace('Bearer ', '', $token);
            
            $stmt = $this->conn->prepare("
                UPDATE sessions SET settings_unlocked = 1 WHERE token = ?
            ");
            $stmt->execute([$token]);
            
            return ['success' => true, 'message' => 'Settings unlocked'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Refund subscription
    public function refundSubscription($clientId) {
        try {
            $this->conn->beginTransaction();
            
            // Get active subscription
            $stmt = $this->conn->prepare("
                SELECT s.*, p.name as package_name 
                FROM subscriptions s
                JOIN packages p ON s.package_id = p.id
                WHERE s.client_id = ? AND s.account_id = ? 
                AND s.end_date >= CURDATE() AND s.status = 'active'
                ORDER BY s.end_date DESC
                LIMIT 1
            ");
            $stmt->execute([$clientId, $this->accountId]);
            $subscription = $stmt->fetch();
            
            if (!$subscription) {
                return ['success' => false, 'message' => 'No active subscription found'];
            }
            
            // Cancel subscription
            $stmt = $this->conn->prepare("
                UPDATE subscriptions SET status = 'cancelled' 
                WHERE id = ? AND account_id = ?
            ");
            $stmt->execute([$subscription['id'], $this->accountId]);
            
            // Add refund to sales (negative amount)
            $stmt = $this->conn->prepare("
                SELECT CONCAT(first_name, ' ', last_name) as name FROM clients WHERE id = ?
            ");
            $stmt->execute([$clientId]);
            $client = $stmt->fetch();
            
            $stmt = $this->conn->prepare("
                INSERT INTO sales 
                (account_id, date, time, type, name, quantity, amount_usd, client_id, client_name) 
                VALUES (?, ?, ?, 'package', ?, -1, ?, ?, ?)
            ");
            
            $amountUSD = $subscription['currency'] === 'USD' ? 
                -$subscription['price'] : 
                -$subscription['price'] / 90000;
            
            $stmt->execute([
                $this->accountId,
                date('Y-m-d'),
                date('H:i:s'),
                'REFUND: ' . $subscription['package_name'],
                $amountUSD,
                $clientId,
                $client['name']
            ]);
            
            $this->conn->commit();
            
            return ['success' => true, 'message' => 'Subscription refunded successfully'];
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

// Check settings permission for certain actions
$requiresPermission = ['update_currency', 'update_fx_rate', 'update_settings_password', 'refund'];
$action = $_GET['action'] ?? '';

if (in_array($action, $requiresPermission) && !checkSettingsPermission()) {
    echo json_encode(['success' => false, 'message' => 'Settings permission required']);
    exit;
}

// Handle API requests
$settings = new Settings($authCheck['account_id']);

switch ($action) {
    case 'get':
        echo json_encode($settings->getSettings());
        break;
        
    case 'update_currency':
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($settings->updateCurrency($data['currency']));
        break;
        
    case 'update_fx_rate':
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($settings->updateFxRate($data['fx_rate']));
        break;
        
    case 'update_settings_password':
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($settings->updateSettingsPassword(
            $data['current_password'],
            $data['new_password']
        ));
        break;
        
    case 'unlock':
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($settings->unlockSettings($data['settings_password']));
        break;
        
    case 'refund':
        $data = json_decode(file_get_contents('php://input'), true);
        echo json_encode($settings->refundSubscription($data['client_id']));
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}
?>
