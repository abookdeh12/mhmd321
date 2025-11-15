<?php
// Authentication check helper
function checkAuth() {
    $token = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $token = str_replace('Bearer ', '', $token);
    
    if (empty($token)) {
        return ['success' => false, 'message' => 'No token provided'];
    }
    
    try {
        $db = Database::getInstance();
        $conn = $db->getConnection();
        
        $stmt = $conn->prepare("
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

// Check if user has permission to access settings
function checkSettingsPermission() {
    $auth = checkAuth();
    if (!$auth['success']) {
        return false;
    }
    
    return $auth['role'] === 'owner' || $auth['settings_unlocked'];
}
?>
