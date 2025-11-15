<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once '../config/database.php';

class Auth {
    private $conn;
    
    public function __construct() {
        $db = Database::getInstance();
        $this->conn = $db->getConnection();
    }
    
    // Login for multi-tenant accounts
    public function login($username, $password) {
        try {
            $stmt = $this->conn->prepare("
                SELECT a.*, s.currency, s.fx_rate, s.owner_password, s.settings_password 
                FROM accounts a
                LEFT JOIN account_settings s ON a.id = s.account_id
                WHERE a.username = ?
            ");
            $stmt->execute([$username]);
            $account = $stmt->fetch();
            
            if (!$account || !password_verify($password, $account['password'])) {
                return ['success' => false, 'message' => 'Invalid username or password'];
            }
            
            // Generate session token
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', strtotime('+24 hours'));
            
            $stmt = $this->conn->prepare("
                INSERT INTO sessions (account_id, token, role, expires_at) 
                VALUES (?, ?, 'owner', ?)
            ");
            $stmt->execute([$account['id'], $token, $expires]);
            
            return [
                'success' => true,
                'token' => $token,
                'account' => [
                    'id' => $account['id'],
                    'username' => $account['username'],
                    'business_name' => $account['business_name'],
                    'currency' => $account['currency'] ?? 'USD',
                    'fx_rate' => $account['fx_rate'] ?? 90000,
                    'has_owner_password' => !empty($account['owner_password']),
                    'has_settings_password' => !empty($account['settings_password'])
                ]
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Register new account
    public function register($username, $password, $businessName) {
        try {
            // Check if username exists
            $stmt = $this->conn->prepare("SELECT id FROM accounts WHERE username = ?");
            $stmt->execute([$username]);
            if ($stmt->fetch()) {
                return ['success' => false, 'message' => 'Username already exists'];
            }
            
            // Create account
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $this->conn->prepare("
                INSERT INTO accounts (username, password, business_name) 
                VALUES (?, ?, ?)
            ");
            $stmt->execute([$username, $hashedPassword, $businessName]);
            $accountId = $this->conn->lastInsertId();
            
            // Create default settings
            $stmt = $this->conn->prepare("
                INSERT INTO account_settings (account_id, currency, fx_rate) 
                VALUES (?, 'USD', 90000)
            ");
            $stmt->execute([$accountId]);
            
            // Create default package
            $stmt = $this->conn->prepare("
                INSERT INTO packages (account_id, name, price, currency, duration_days) 
                VALUES (?, 'Monthly', 10, 'USD', 30)
            ");
            $stmt->execute([$accountId]);
            
            return ['success' => true, 'message' => 'Account created successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Admin login (master password)
    public function adminLogin($masterPassword) {
        // You should change this master password hash
        $masterHash = '$2y$10$4vP3oREknVwH9IqCxM9WiuF.GQDxkqMRKn.Jt3SBkO5Vow9BnYEhm'; // "mhmd321"
        
        if (!password_verify($masterPassword, $masterHash)) {
            return ['success' => false, 'message' => 'Invalid master password'];
        }
        
        try {
            // Get all accounts
            $stmt = $this->conn->prepare("
                SELECT id, username, business_name, created_at 
                FROM accounts 
                ORDER BY created_at DESC
            ");
            $stmt->execute();
            $accounts = $stmt->fetchAll();
            
            // Generate admin token
            $token = bin2hex(random_bytes(32));
            $_SESSION['admin_token'] = $token;
            
            return [
                'success' => true,
                'token' => $token,
                'accounts' => $accounts
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Staff login (with owner password)
    public function staffLogin($accountId, $ownerPassword) {
        try {
            $stmt = $this->conn->prepare("
                SELECT owner_password FROM account_settings WHERE account_id = ?
            ");
            $stmt->execute([$accountId]);
            $settings = $stmt->fetch();
            
            if (!$settings || !password_verify($ownerPassword, $settings['owner_password'])) {
                return ['success' => false, 'message' => 'Invalid owner password'];
            }
            
            // Generate session token
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', strtotime('+24 hours'));
            
            $stmt = $this->conn->prepare("
                INSERT INTO sessions (account_id, token, role, expires_at) 
                VALUES (?, ?, 'staff', ?)
            ");
            $stmt->execute([$accountId, $token, $expires]);
            
            return ['success' => true, 'token' => $token, 'role' => 'staff'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Verify token
    public function verifyToken($token) {
        try {
            $stmt = $this->conn->prepare("
                SELECT s.*, a.username, a.business_name 
                FROM sessions s
                JOIN accounts a ON s.account_id = a.id
                WHERE s.token = ? AND s.expires_at > NOW()
            ");
            $stmt->execute([$token]);
            $session = $stmt->fetch();
            
            if (!$session) {
                return ['success' => false, 'message' => 'Invalid or expired token'];
            }
            
            return [
                'success' => true,
                'account_id' => $session['account_id'],
                'username' => $session['username'],
                'business_name' => $session['business_name'],
                'role' => $session['role'],
                'settings_unlocked' => $session['settings_unlocked']
            ];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Logout
    public function logout($token) {
        try {
            $stmt = $this->conn->prepare("DELETE FROM sessions WHERE token = ?");
            $stmt->execute([$token]);
            return ['success' => true, 'message' => 'Logged out successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    // Update owner password
    public function updateOwnerPassword($accountId, $currentPassword, $newPassword) {
        try {
            $stmt = $this->conn->prepare("
                SELECT owner_password FROM account_settings WHERE account_id = ?
            ");
            $stmt->execute([$accountId]);
            $settings = $stmt->fetch();
            
            if ($settings['owner_password'] && !password_verify($currentPassword, $settings['owner_password'])) {
                return ['success' => false, 'message' => 'Current password is incorrect'];
            }
            
            $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
            $stmt = $this->conn->prepare("
                UPDATE account_settings SET owner_password = ? WHERE account_id = ?
            ");
            $stmt->execute([$hashedPassword, $accountId]);
            
            return ['success' => true, 'message' => 'Owner password updated successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
}

// Handle API requests
$auth = new Auth();
$data = json_decode(file_get_contents('php://input'), true);
$action = $_GET['action'] ?? '';

switch ($action) {
    case 'login':
        echo json_encode($auth->login($data['username'], $data['password']));
        break;
        
    case 'register':
        echo json_encode($auth->register($data['username'], $data['password'], $data['business_name']));
        break;
        
    case 'admin_login':
        echo json_encode($auth->adminLogin($data['master_password']));
        break;
        
    case 'staff_login':
        echo json_encode($auth->staffLogin($data['account_id'], $data['owner_password']));
        break;
        
    case 'verify_token':
        $token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        $token = str_replace('Bearer ', '', $token);
        echo json_encode($auth->verifyToken($token));
        break;
        
    case 'logout':
        $token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        $token = str_replace('Bearer ', '', $token);
        echo json_encode($auth->logout($token));
        break;
        
    case 'update_owner_password':
        $token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        $token = str_replace('Bearer ', '', $token);
        $session = $auth->verifyToken($token);
        if ($session['success']) {
            echo json_encode($auth->updateOwnerPassword(
                $session['account_id'],
                $data['current_password'],
                $data['new_password']
            ));
        } else {
            echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        }
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}
?>
